<?php
declare(strict_types=1);
/*
 * Short-lived, private scratch space for imports that need files on disk.
 *
 * Only the Git import needs one: a clone is a directory tree, and the whole
 * point of the design is that it exists for the length of one import and never
 * becomes a cache. Everything this class does is in service of three promises:
 *
 *   1. Two imports cannot collide. Each workspace is a fresh 16-byte random
 *      directory created with 0700 below one fixed root, so neither the path
 *      nor the name is derived from a browser value.
 *   2. A workspace never outlives its import. `remove()` is called from a
 *      `finally` by every path that creates one.
 *   3. A workspace never outlives a crash either. `sweep()` removes anything
 *      whose marker is older than the TTL; it runs on page load, so a reboot
 *      (which empties /tmp anyway) and a hard kill are both covered without a
 *      daemon, a cron entry or a database.
 *
 * The root is under the system temp dir rather than /boot: a clone is bulk
 * data, it must not wear the flash drive, and losing it costs one re-clone.
 */

namespace TemplateStudio\Import;

use TemplateStudio\Error\TemplateStudioException;

final class ImportWorkspace
{
    /** Directory name prefix, so a stray entry is attributable. */
    public const PREFIX = 'ts-import-';

    /** Marker written inside every workspace; its mtime is the age. */
    private const MARKER = '.ts-workspace';

    /**
     * How long an abandoned workspace may live.
     *
     * Longer than any clone timeout (GitCli::CLONE_TIMEOUT is 120 s) plus the
     * time a user might spend choosing templates, and short enough that a
     * forgotten directory is not still there tomorrow.
     */
    public const TTL_SECONDS = 7200; // 2 hours

    public function __construct(
        private readonly string $root,
    ) {}

    /** Default root: `<system temp>/template-studio-import`. */
    public static function defaultRoot(): string
    {
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'template-studio-import';
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Create a workspace and return its absolute path.
     *
     * The directory is created with 0700 and a marker carrying the creation
     * time, both before the caller can put anything in it.
     */
    public function create(): string
    {
        $this->ensureRoot();

        // random_bytes rather than uniqid/rand: the name is the only thing
        // separating two concurrent imports, and a guessable name in a shared
        // /tmp is a symlink race.
        $name = self::PREFIX . bin2hex(random_bytes(8));
        $path = $this->root . DIRECTORY_SEPARATOR . $name;

        if (!@mkdir($path, 0700)) {
            throw new TemplateStudioException('WRITE_FAILED', 'A temporary workspace could not be created.');
        }
        if (@file_put_contents($path . DIRECTORY_SEPARATOR . self::MARKER, (string)time()) === false) {
            @rmdir($path);
            throw new TemplateStudioException('WRITE_FAILED', 'A temporary workspace could not be prepared.');
        }

        return $path;
    }

    /**
     * The absolute path of an existing workspace, or null.
     *
     * Callers hold an opaque id, but nothing stops a client from sending
     * something else, so the id is matched against the exact shape this class
     * generates and the resolved directory is proven to sit under the root
     * before anything is read or removed.
     */
    public function resolve(string $id): ?string
    {
        $id = trim($id);
        if (preg_match('/^' . preg_quote(self::PREFIX, '/') . '[a-f0-9]{16}$/', $id) !== 1) {
            return null;
        }
        $path = $this->root . DIRECTORY_SEPARATOR . $id;
        if (is_link($path) || !is_dir($path)) {
            return null;
        }
        $real = realpath($path);
        $rootReal = realpath($this->root);
        if ($real === false || $rootReal === false || !self::isContainedIn($real, $rootReal)) {
            return null;
        }
        return $real;
    }

    /**
     * Delete one workspace and everything in it.
     *
     * Refuses a symlinked root entry and never follows a link inside the tree:
     * a hostile repository can contain a symlink, and `rm -rf` semantics would
     * happily delete its target.
     */
    public function remove(string $path): bool
    {
        $real = realpath($path);
        $rootReal = realpath($this->root);
        if ($real === false || $rootReal === false || !self::isContainedIn($real, $rootReal) || $real === $rootReal) {
            return false;
        }
        $this->deleteTree($real);
        return !is_dir($real);
    }

    /**
     * Remove workspaces abandoned by a crash or a hard reboot.
     *
     * Called on page load. Cheap when there is nothing to do (one scandir of an
     * absent directory), and it never removes the workspace of a live request:
     * a clone that is still running keeps touching its marker.
     *
     * @return array{removed:int}
     */
    public function sweep(int $ttl = self::TTL_SECONDS): array
    {
        if (!is_dir($this->root) || is_link($this->root)) {
            return ['removed' => 0];
        }
        $entries = @scandir($this->root);
        if ($entries === false) {
            return ['removed' => 0];
        }

        $cutoff = time() - $ttl;
        $removed = 0;
        foreach ($entries as $name) {
            if (!str_starts_with($name, self::PREFIX)) {
                continue;
            }
            $path = $this->root . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || !is_dir($path)) {
                continue;
            }
            $marker = $path . DIRECTORY_SEPARATOR . self::MARKER;
            $age = @filemtime($marker);
            if ($age === false) {
                // No marker: created by an older version, or interrupted between
                // mkdir and the marker write. Judge it by the directory itself.
                $age = @filemtime($path);
            }
            if ($age === false || $age > $cutoff) {
                continue;
            }
            $this->deleteTree($path);
            if (!is_dir($path)) {
                $removed++;
            }
        }
        return ['removed' => $removed];
    }

    /** Keep a live workspace from being swept while a clone is still running. */
    public function touch(string $path): void
    {
        @touch($path . DIRECTORY_SEPARATOR . self::MARKER);
    }

    /* ---------- internals ---------- */

    private function ensureRoot(): void
    {
        if (is_dir($this->root)) {
            return;
        }
        if (!@mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new TemplateStudioException('WRITE_FAILED', 'The import workspace directory could not be created.');
        }
    }

    /** Depth-first delete that refuses to follow links. */
    private function deleteTree(string $path): void
    {
        $entries = @scandir($path);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $path . DIRECTORY_SEPARATOR . $name;
            if (is_link($child)) {
                @unlink($child);       // remove the link, never its target
                continue;
            }
            if (is_dir($child)) {
                $this->deleteTree($child);
                continue;
            }
            @unlink($child);
        }
        @rmdir($path);
    }

    private static function isContainedIn(string $candidate, string $root): bool
    {
        $c = rtrim(str_replace('\\', '/', $candidate), '/');
        $r = rtrim(str_replace('\\', '/', $root), '/');
        if ($c === '' || $r === '') {
            return false;
        }
        if ($c === $r) {
            return true;
        }
        return str_starts_with($c . '/', $r . '/');
    }
}
