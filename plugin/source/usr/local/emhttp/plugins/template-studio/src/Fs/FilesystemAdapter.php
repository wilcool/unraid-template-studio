<?php
declare(strict_types=1);
/*
 * The only module allowed to read or write template / backup files.
 *
 * Enforcement, in order, for every operation:
 *   1. origin must be a known allowlisted root (user = read/write,
 *      system = read-only, by policy not by filesystem permission)
 *   2. filename must pass PathPolicy (single segment, .xml)
 *   3. the root is canonicalised with realpath()
 *   4. symlinked entries are rejected, never followed
 *   5. the resolved target must stay contained under that canonical root
 *   6. writes go to a temp file in the same directory, are re-read for
 *      verification, then atomically renamed over the destination
 *
 * No browser-supplied absolute path ever reaches this class.
 */

namespace TemplateStudio\Fs;

use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;

final class FilesystemAdapter
{
    /** @var array<string,string> origin => root */
    private array $roots;

    /**
     * @param array<string,string>|null $roots     origin => root, for tests
     * @param string|null              $pluginDir  settings root; defaults to
     *        Config::PLUGIN_DIR. Injectable so a test can exercise the settings
     *        stores without writing to the real plugin directory.
     */
    public function __construct(?array $roots = null, private ?string $pluginDir = null)
    {
        $this->roots = $roots ?? [
            Config::ORIGIN_USER   => Config::USER_DIR,
            Config::ORIGIN_SYSTEM => Config::SYSTEM_DIR,
        ];
    }

    /** The settings root this adapter is bound to. */
    public function pluginDir(): string
    {
        return $this->pluginDir ?? Config::PLUGIN_DIR;
    }

    public function root(string $origin): string
    {
        if (!isset($this->roots[$origin])) {
            throw TemplateStudioException::pathNotAllowed('unknown-origin');
        }
        return $this->roots[$origin];
    }

    /** Write policy. The read-only root is never written even if mount is rw. */
    public function isWritableOrigin(string $origin): bool
    {
        return $origin === Config::ORIGIN_USER;
    }

    /**
     * Create the user root if missing. Only ever called for the writable
     * origin; a missing system root is not an error (dockerMan may not have
     * downloaded templates yet).
     */
    public function ensureRoot(string $origin): string
    {
        if (!$this->isWritableOrigin($origin)) {
            throw TemplateStudioException::pathNotAllowed('read-only-root');
        }
        $root = $this->root($origin);
        if (!is_dir($root)) {
            if (!@mkdir($root, 0755, true) && !is_dir($root)) {
                throw new TemplateStudioException('WRITE_FAILED', 'The template directory could not be created.');
            }
        }
        $real = realpath($root);
        if ($real === false) {
            throw new TemplateStudioException('WRITE_FAILED', 'The template directory could not be resolved.');
        }
        return $real;
    }

    /**
     * List *.xml entries of one root. Symlinks and non-files are skipped.
     *
     * @return list<array{filename:string,size:int,mtime:int,revision:string}>
     */
    public function scan(string $origin): array
    {
        $root = $this->root($origin);
        if (!is_dir($root) || !is_readable($root)) {
            return [];
        }
        $entries = @scandir($root);
        if ($entries === false) {
            return [];
        }

        $out   = [];
        $count = 0;
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (strtolower(substr($name, -4)) !== '.xml') {
                continue;
            }
            if (++$count > Config::MAX_CATALOG_FILES) {
                break;
            }
            $full = $root . DIRECTORY_SEPARATOR . $name;
            if (is_link($full) || !is_file($full)) {
                continue; // never follow links out of the root
            }
            if (!PathPolicy::isSafeFilename($name)) {
                continue;
            }
            $size  = @filesize($full);
            $mtime = @filemtime($full);
            $hash  = @hash_file('sha256', $full);
            $out[] = [
                'filename' => $name,
                'size'     => $size === false ? 0 : $size,
                'mtime'    => $mtime === false ? 0 : $mtime,
                'revision' => $hash === false ? '' : $hash,
            ];
        }

        usort($out, static fn(array $a, array $b): int => strcasecmp($a['filename'], $b['filename']));
        return $out;
    }

    public function exists(string $origin, string $filename): bool
    {
        PathPolicy::assertSafeFilename($filename);
        $root = $this->root($origin);
        if (!is_dir($root)) {
            return false;
        }
        $full = $root . DIRECTORY_SEPARATOR . $filename;
        return !is_link($full) && is_file($full);
    }

    /**
     * Read one template. Size is checked before reading so an oversized or
     * hostile file is never loaded into memory.
     *
     * @return array{bytes:string,size:int,mtime:int,revision:string}
     */
    public function read(string $origin, string $filename, ?int $maxBytes = null): array
    {
        $path = $this->resolveExisting($origin, $filename);
        $size = @filesize($path);
        if ($size === false) {
            throw TemplateStudioException::notFound('The template file');
        }
        if ($size > ($maxBytes ?? Config::MAX_TEMPLATE_BYTES)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The template file is too large to open.', ['reason' => 'too-large']);
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The template file could not be read.');
        }
        $mtime = @filemtime($path);
        return [
            'bytes'    => $bytes,
            'size'     => strlen($bytes),
            'mtime'    => $mtime === false ? 0 : $mtime,
            'revision' => hash('sha256', $bytes),
        ];
    }

    /**
     * Write bytes to a managed template.
     *
     * $verify receives the temp file path and must return true; anything else
     * aborts before the destination is touched. Returns the new revision.
     */
    public function writeAtomic(string $origin, string $filename, string $bytes, ?callable $verify = null): string
    {
        if (!$this->isWritableOrigin($origin)) {
            throw TemplateStudioException::pathNotAllowed('read-only-root');
        }
        PathPolicy::assertSafeFilename($filename);
        $root = $this->ensureRoot($origin);
        $target = $root . DIRECTORY_SEPARATOR . $filename;
        if (is_link($target)) {
            throw TemplateStudioException::pathNotAllowed('symlink');
        }
        if (is_dir($target)) {
            throw TemplateStudioException::pathNotAllowed('not-a-file');
        }
        return self::writeFileAtomic($target, $bytes, $verify);
    }

    public function delete(string $origin, string $filename): void
    {
        if (!$this->isWritableOrigin($origin)) {
            throw TemplateStudioException::pathNotAllowed('read-only-root');
        }
        $path = $this->resolveExisting($origin, $filename);
        if (!@unlink($path)) {
            throw new TemplateStudioException('WRITE_FAILED', 'The template file could not be deleted.');
        }
    }

    /** Read a fixed-name plugin setting without exposing a browser path. */
    public function readPluginSetting(string $filename, int $maxBytes = 8192): ?string
    {
        $path = $this->pluginSettingPath($filename);
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        if (is_link($this->pluginDir()) || is_link($path) || !is_file($path)) {            throw TemplateStudioException::pathNotAllowed('plugin-setting-path');
        }
        $root = realpath($this->pluginDir());
        $real = realpath($path);
        $size = @filesize($path);
        if ($root === false || $real === false || !PathPolicy::isContainedIn($real, $root) || $size === false || $size > $maxBytes) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The local settings file cannot be read safely.', ['reason' => 'settings']);
        }
        $bytes = @file_get_contents($real);
        if ($bytes === false) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The local settings file could not be read.');
        }
        return $bytes;
    }

    /** Atomically replace a fixed-name local plugin setting. */
    public function writePluginSetting(string $filename, string $bytes): void
    {
        $path = $this->pluginSettingPath($filename);
        if (is_link($this->pluginDir())) {
            throw TemplateStudioException::pathNotAllowed('plugin-setting-root-symlink');
        }
        if (!is_dir($this->pluginDir()) && !@mkdir($this->pluginDir(), 0755, true) && !is_dir($this->pluginDir())) {
            throw new TemplateStudioException('WRITE_FAILED', 'The plugin settings directory could not be created.');
        }
        if (is_link($path) || is_dir($path)) {
            throw TemplateStudioException::pathNotAllowed('plugin-setting-target');
        }
        $root = realpath($this->pluginDir());
        if ($root === false || dirname($path) !== $this->pluginDir()) {
            throw TemplateStudioException::pathNotAllowed('plugin-setting-containment');
        }
        self::writeFileAtomic($path, $bytes);
    }

    private function pluginSettingPath(string $filename): string
    {
        // Fixed names only, and one list in Config so a settings file cannot be
        // added to a store without also being readable here and purgeable.
        if (!in_array($filename, Config::SETTING_FILES, true)) {
            throw TemplateStudioException::pathNotAllowed('plugin-setting-name');
        }
        return $this->pluginDir() . DIRECTORY_SEPARATOR . $filename;
    }

    /**
     * Canonicalise an existing file and prove containment. Refuses symlinks
     * even when they point inside the root: a template file is never a link.
     */
    public function resolveExisting(string $origin, string $filename): string
    {
        PathPolicy::assertSafeFilename($filename);
        $root = $this->root($origin);
        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw TemplateStudioException::notFound('The template directory');
        }
        $candidate = $realRoot . DIRECTORY_SEPARATOR . $filename;
        if (is_link($candidate)) {
            throw TemplateStudioException::pathNotAllowed('symlink');
        }
        if (!is_file($candidate)) {
            throw TemplateStudioException::notFound('The template file');
        }
        $real = realpath($candidate);
        if ($real === false || !PathPolicy::isContainedIn($real, $realRoot)) {
            throw TemplateStudioException::pathNotAllowed('containment');
        }
        return $real;
    }

    /**
     * Temp-file + verify + atomic rename, for an already-validated absolute
     * path. Shared by template writes and backup writes so there is exactly
     * one implementation of "replace a file safely".
     */
    public static function writeFileAtomic(string $target, string $bytes, ?callable $verify = null): string
    {
        $dir = dirname($target);
        $tmp = $dir . DIRECTORY_SEPARATOR . '.' . basename($target) . '.ts-' . bin2hex(random_bytes(8));

        $handle = @fopen($tmp, 'xb');
        if ($handle === false) {
            throw new TemplateStudioException('WRITE_FAILED', 'A temporary file could not be created.');
        }
        try {
            $written = 0;
            $length  = strlen($bytes);
            while ($written < $length) {
                $chunk = @fwrite($handle, substr($bytes, $written, 65536));
                if ($chunk === false || $chunk === 0) {
                    throw new TemplateStudioException('WRITE_FAILED', 'The template could not be written.');
                }
                $written += $chunk;
            }
            if (!@fflush($handle)) {
                throw new TemplateStudioException('WRITE_FAILED', 'The template could not be flushed to disk.');
            }
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($tmp);
            throw $e;
        }
        fclose($handle);

        // FAT32 has no POSIX permissions; chmod failure is not fatal.
        @chmod($tmp, 0644);

        try {
            if ($verify !== null) {
                $ok = $verify($tmp);
                if ($ok !== true) {
                    throw new TemplateStudioException('WRITE_FAILED', 'The written template failed verification.');
                }
            }
            if (!@rename($tmp, $target)) {
                throw new TemplateStudioException('WRITE_FAILED', 'The template could not be replaced.');
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }

        return hash('sha256', $bytes);
    }
}
