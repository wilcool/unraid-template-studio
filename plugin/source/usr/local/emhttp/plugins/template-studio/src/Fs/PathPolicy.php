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

    /**
     * Backup entries produced by BackupManager:
     *   <UTC stamp>-<content hash8>[~<seq>]-<original filename>
     *
     * The original filename is encoded in the name on purpose. A deleted
     * template has no catalog row left, so the filename is the only way to
     * put it back (AGENTS.md rule 8: deletion must be recoverable). The
     * legacy form without a filename is still accepted so an older backup
     * stays listed and readable; it simply cannot be auto-recovered.
     */
    public const BACKUP_PATTERN = '/^[0-9]{8}T[0-9]{6}Z-(?:[0-9]{4}-)?[a-f0-9]{8}(?:~[0-9]{1,4})?(?:\.xml|-[A-Za-z0-9][A-Za-z0-9._ -]{0,63}\.xml)?$/';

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

    /**
     * Split a backup name into its parts.
     *
     * @return array{stamp:string,hash:string,seq:int,filename:?string}|null
     *         null when the name is not a backup name at all.
     */
    public static function parseBackupName(string $name): ?array
    {
        $pattern = '/^(?<stamp>[0-9]{8}T[0-9]{6}Z)-(?:(?<order>[0-9]{4})-)?(?<hash>[a-f0-9]{8})(?:~(?<seq>[0-9]{1,4}))?(?:-(?<filename>[A-Za-z0-9][A-Za-z0-9._ -]{0,63}\.xml))?$/';
        if (preg_match($pattern, $name, $m) !== 1) {
            return null;
        }
        $seq = 0;
        if (isset($m['order']) && $m['order'] !== '') {
            $seq = (int)$m['order'];
        } elseif (isset($m['seq']) && $m['seq'] !== '') {
            $seq = (int)$m['seq'];
        }
        return [
            'stamp'    => $m['stamp'],
            'hash'     => $m['hash'],
            'seq'      => $seq,
            'filename' => isset($m['filename']) && $m['filename'] !== '' ? $m['filename'] : null,
        ];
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
