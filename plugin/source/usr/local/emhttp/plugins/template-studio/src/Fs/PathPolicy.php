<?php
declare(strict_types=1);
/*
 * Pure path and filename policy. No filesystem calls, so it is cheap to test
 * and safe to call before touching the disk.
 */

namespace TemplateStudio\Fs;

use TemplateStudio\Error\TemplateStudioException;

final class PathPolicy
{
    /**
     * Template filenames: one path segment, safe ASCII subset, .xml only.
     * No leading dot, no separators, no NUL, no trailing dot/space (FAT32
     * silently strips those on /boot, which would break ID resolution).
     */
    public const FILENAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._ -]{0,63}\.xml$/';

    /** Backup entries produced by BackupManager. */
    public const BACKUP_PATTERN = '/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{8}(-[0-9]{1,4})?\.xml$/';

    /** Catalog IDs: origin prefix + hash, lowercase. */
    public const ID_PATTERN = '/^[us]-[a-f0-9]{12}$/';

    public static function isSafeFilename(string $filename): bool
    {
        if (strlen($filename) > 68 || $filename === '') {
            return false;
        }
        if (strpbrk($filename, "/\\\0") !== false) {
            return false;
        }
        if (str_contains($filename, '..')) {
            return false;
        }
        if ($filename[0] === '.' || str_ends_with($filename, '.') || str_ends_with($filename, ' ')) {
            return false;
        }
        return preg_match(self::FILENAME_PATTERN, $filename) === 1;
    }

    public static function assertSafeFilename(string $filename): void
    {
        if (!self::isSafeFilename($filename)) {
            throw TemplateStudioException::pathNotAllowed('filename');
        }
    }

    public static function isSafeBackupName(string $name): bool
    {
        return preg_match(self::BACKUP_PATTERN, $name) === 1;
    }

    public static function isSafeId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * True when $candidate lives under $root. Both paths are expected to be
     * canonical (realpath); comparison is separator-normalised for Windows.
     */
    public static function isContainedIn(string $candidate, string $root): bool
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
