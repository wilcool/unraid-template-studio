<?php
declare(strict_types=1);
/*
 * Move the backup history to another enumerated root (PRD FR-017).
 *
 * The move is copy -> verify -> switch -> delete, not a rename: the source is
 * never removed until every byte has been copied and re-hashed at the
 * destination, so an interrupted move (flash unplugged, array stopped, power
 * lost) leaves the old, complete history in place. Only after the caller has
 * persisted the new location does the old tree get dropped.
 *
 * Both roots are constants from SettingsStore::LOCATIONS. Nothing here accepts
 * a path, and the per-file containment/symlink rules are the same ones
 * BackupManager uses, re-checked at both ends because the two trees are on
 * different mounts with different link semantics.
 */

namespace TemplateStudio\Service;

use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;

final class BackupRelocator
{
    /**
     * @param array<string,string>|null $roots location => absolute root.
     *        Defaults to SettingsStore::LOCATIONS; tests pass a temporary pair
     *        so a move never touches the real /boot or array.
     */
    public function __construct(
        private readonly FilesystemAdapter $fs,
        private readonly ?array $roots = null,
    ) {}

    private function rootFor(string $location): string
    {
        $roots = $this->roots ?? SettingsStore::LOCATIONS;
        if (!isset($roots[$location])) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown backup location.', ['reason' => 'backupLocation']);
        }
        return $roots[$location];
    }

    private function currentLocation(): string
    {
        return (new SettingsStore($this->fs))->get()['backupLocation'];
    }

    /**
     * Dry-run summary for the settings page: what a move would copy.
     *
     * @return array{from:string,to:string,files:int,bytes:int,toExists:bool,toWritable:bool}
     */
    public function preview(string $destination): array
    {
        $target  = $this->rootFor($destination);
        $current = $this->currentLocation();
        $source  = $this->rootFor($current);

        $files = 0;
        $bytes = 0;
        foreach ($this->filesUnder($source) as $file) {
            $size = @filesize($file['path']);
            $files++;
            $bytes += $size === false ? 0 : (int)$size;
        }

        return [
            'from'       => $current,
            'to'         => $destination,
            'files'      => $files,
            'bytes'      => $bytes,
            'toExists'   => is_dir($target),
            'toWritable' => $this->directoryIsWritable($target),
        ];
    }

    /**
     * Copy the whole history to $destination and verify every file.
     *
     * Returns the counts the UI can report. Throws before anything is deleted,
     * so a failed move is a no-op as far as the user's restore points go.
     *
     * @return array{from:string,to:string,files:int,bytes:int}
     */
    public function copy(string $destination): array
    {
        $current = $this->currentLocation();
        if ($current === $destination) {
            return ['from' => $current, 'to' => $destination, 'files' => 0, 'bytes' => 0];
        }
        $source = $this->rootFor($current);
        $target = $this->rootFor($destination);

        if (is_link($source)) {
            throw TemplateStudioException::pathNotAllowed('backup-root-symlink');
        }
        if (is_link($target)) {
            throw TemplateStudioException::pathNotAllowed('backup-root-symlink');
        }
        if (!is_dir($target) && !@mkdir($target, 0755, true) && !is_dir($target)) {
            throw new TemplateStudioException('WRITE_FAILED', 'The destination backup directory could not be created.');
        }
        $realTarget = realpath($target);
        if ($realTarget === false) {
            throw new TemplateStudioException('WRITE_FAILED', 'The destination backup directory could not be resolved.');
        }

        $files = 0;
        $bytes = 0;
        foreach ($this->filesUnder($source) as $file) {
            $relative = $file['relative'];
            // Relative paths come from a directory walk inside the source, but
            // they are still checked: a name that is not a plain segment chain
            // must never become a destination path.
            if (!$this->isSafeRelative($relative)) {
                throw TemplateStudioException::pathNotAllowed('backup-relative-path');
            }
            $destinationPath = $realTarget . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $destinationDir  = dirname($destinationPath);
            if (!is_dir($destinationDir) && !@mkdir($destinationDir, 0755, true) && !is_dir($destinationDir)) {
                throw new TemplateStudioException('WRITE_FAILED', 'A destination backup directory could not be created.');
            }
            if (is_link($destinationPath) || is_dir($destinationPath)) {
                throw TemplateStudioException::pathNotAllowed('backup-destination-target');
            }

            $payload = @file_get_contents($file['path']);
            if ($payload === false) {
                throw new TemplateStudioException('INTERNAL_ERROR', 'A backup file could not be read while moving.');
            }
            FilesystemAdapter::writeFileAtomic($destinationPath, $payload);

            // Re-read and compare: a FAT32/exFAT write that silently truncated
            // would otherwise be discovered only when a restore fails.
            $written = @file_get_contents($destinationPath);
            if ($written === false || !hash_equals(hash('sha256', $payload), hash('sha256', $written))) {
                throw new TemplateStudioException('BACKUP_INTEGRITY_FAILED', 'A backup file did not survive the move intact.');
            }

            $files++;
            $bytes += strlen($payload);
        }

        return ['from' => $current, 'to' => $destination, 'files' => $files, 'bytes' => $bytes];
    }

    /**
     * Drop the history at $location once the caller has switched to another.
     *
     * Only used after a verified copy and a persisted setting, so the files
     * being removed are provably duplicates. Nothing outside the enumerated
     * root is touched.
     *
     * @return array{files:int,bytes:int}
     */
    public function purgeLocation(string $location): array
    {
        $root = $this->rootFor($location);
        if (is_link($root) || !is_dir($root)) {
            return ['files' => 0, 'bytes' => 0];
        }
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;
        // Deepest first, so a directory is empty by the time it is removed.
        foreach (array_reverse($this->filesUnder($root)) as $file) {
            $size = @filesize($file['path']);
            $real = realpath($file['path']);
            if ($real === false || !PathPolicy::isContainedIn($real, $realRoot)) {
                continue;
            }
            if (@unlink($real)) {
                $files++;
                $bytes += $size === false ? 0 : (int)$size;
            }
        }
        $this->removeEmptyDirs($realRoot, $realRoot);
        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Every regular file under $root, with its path relative to it.
     *
     * Symlinks are skipped rather than followed, and the walk never descends
     * into one: a link inside the backup tree would otherwise let a move read
     * from, or a purge delete, something outside the root.
     *
     * @return list<array{path:string,relative:string}>
     */
    private function filesUnder(string $root): array
    {
        if (is_link($root) || !is_dir($root)) {
            return [];
        }
        $out = [];
        $walk = function (string $dir, string $prefix) use (&$walk, &$out): void {
            foreach (@scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $dir . DIRECTORY_SEPARATOR . $name;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    $walk($path, $prefix . $name . '/');
                    continue;
                }
                if (is_file($path)) {
                    $out[] = ['path' => $path, 'relative' => $prefix . $name];
                }
            }
        };
        $walk($root, '');
        // Deterministic order keeps the reported counts and any partial failure
        // reproducible from one run to the next.
        usort($out, static fn(array $a, array $b): int => strcmp($a['relative'], $b['relative']));
        return $out;
    }

    private function isSafeRelative(string $relative): bool
    {
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '..')) {
            return false;
        }
        if (str_starts_with($relative, '/') || str_contains($relative, '\\')) {
            return false;
        }
        return preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#', $relative) === 1;
    }

    /**
     * Can the destination be created and written?
     *
     * Walks up to the first existing ancestor instead of checking only the
     * immediate parent: the appdata root is
     * /mnt/user/appdata/template-studio/backups, and neither
     * `template-studio` nor `backups` exists before the first move. Checking
     * dirname() once reported "not writable" on a box where the share was
     * plainly writable, which would have blocked a valid move.
     */
    private function directoryIsWritable(string $dir): bool
    {
        $candidate = $dir;
        // Bounded: the roots are a few segments deep, and a pathological path
        // must not walk to "/" in a loop.
        for ($i = 0; $i < 12; $i++) {
            if (is_dir($candidate)) {
                return is_writable($candidate);
            }
            $parent = dirname($candidate);
            if ($parent === $candidate || $parent === '' || $parent === '.') {
                return false;
            }
            $candidate = $parent;
        }
        return false;
    }

    private function removeEmptyDirs(string $dir, string $root): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_dir($path) && !is_link($path)) {
                $this->removeEmptyDirs($path, $root);
            }
        }
        if ($dir !== $root && (realpath($dir) !== false) && PathPolicy::isContainedIn((string)realpath($dir), $root)) {
            @rmdir($dir);
        }
    }
}
