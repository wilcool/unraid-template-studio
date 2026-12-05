<?php
declare(strict_types=1);
/*
 * Backups live on the flash device, which is FAT32: small files, limited
 * space, limited write endurance. Therefore retention caps both the number of
 * versions per template and the total bytes under the backup root, and every
 * backup is written with the same temp-file + atomic rename used for templates.
 *
 * Layout: <root>/<template-id>/<UTC timestamp>-<hash8>.xml
 */

namespace TemplateStudio\Fs;

use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;

final class BackupManager
{
    public function __construct(
        private readonly string $root = Config::PLUGIN_DIR . '/backups',
        private readonly int $maxVersions = Config::BACKUP_VERSIONS_PER_TEMPLATE,
        private readonly int $maxTotalBytes = Config::BACKUP_BYTES_TOTAL,
    ) {}

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Snapshot one template version.
     *
     * The filename is part of the backup name so a deleted template can be
     * restored later: once the file is gone the catalog has no row left, and
     * the name is the only surviving record of where it used to live.
     *
     * @return array{name:string,size:int,sha256:string}
     */
    public function create(string $templateId, string $filename, string $bytes): array
    {
        if (!PathPolicy::isSafeFilename($filename)) {
            throw TemplateStudioException::pathNotAllowed('backup-filename');
        }
        $dir = $this->ensureDir($templateId);
        $stamp = gmdate('Ymd\THis\Z');
        $seq   = $this->nextSeq($dir, $stamp);
        $hash  = substr(hash('sha256', $bytes), 0, 8);

        // <stamp>-<seq>-<hash>-<filename>. The sequence keeps same-second
        // backups in creation order: a content hash alone does not sort
        // chronologically (two different versions in one second would tie).
        $name = sprintf('%s-%04d-%s-%s', $stamp, $seq, $hash, $filename);
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        while (file_exists($path)) {
            $seq++;
            if ($seq > 9999) {
                throw new TemplateStudioException('BACKUP_FAILED', 'A backup file name could not be allocated.');
            }
            $name = sprintf('%s-%04d-%s-%s', $stamp, $seq, $hash, $filename);
            $path = $dir . DIRECTORY_SEPARATOR . $name;
        }

        FilesystemAdapter::writeFileAtomic($path, $bytes);
        $this->pruneTemplate($templateId);
        $this->pruneTotalBytes();

        return ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    /**
     * The template filename recorded inside a backup name, if any.
     * Legacy names (no filename) return null.
     */
    public function filenameFor(string $backupName): ?string
    {
        $parsed = PathPolicy::parseBackupName($backupName);
        return $parsed['filename'] ?? null;
    }

    /** Next free sequence number for this second, so ordering stays stable. */
    private function nextSeq(string $dir, string $stamp): int
    {
        $max = 0;
        foreach (@scandir($dir) ?: [] as $name) {
            $parsed = PathPolicy::parseBackupName($name);
            if ($parsed !== null && $parsed['stamp'] === $stamp && $parsed['seq'] > $max) {
                $max = $parsed['seq'];
            }
        }
        return $max + 1;
    }

    /** Newest backup name for an ID, or null when there is none. */
    public function latest(string $templateId): ?string
    {
        $entries = $this->list($templateId);
        return $entries === [] ? null : $entries[0]['name'];
    }

    /** IDs that still have backup directories on flash. */
    public function templateIds(): array
    {
        $ids = [];
        foreach (@scandir($this->root) ?: [] as $name) {
            if ($name === '.' || $name === '..' || !PathPolicy::isSafeId($name)) {
                continue;
            }
            if (is_dir($this->root . DIRECTORY_SEPARATOR . $name) && !is_link($this->root . DIRECTORY_SEPARATOR . $name)) {
                $ids[] = $name;
            }
        }
        return $ids;
    }

    /**
     * @return list<array{name:string,size:int,mtime:int,sha256?:string}>
     */
    public function list(string $templateId, bool $includeHashes = true): array
    {
        $dir = $this->dirFor($templateId);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (@scandir($dir) ?: [] as $name) {
            if (!PathPolicy::isSafeBackupName($name)) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $size  = @filesize($path);
            $mtime = @filemtime($path);
            $row = [
                'name'   => $name,
                'size'   => $size === false ? 0 : $size,
                'mtime'  => $mtime === false ? 0 : $mtime,
            ];
            if ($includeHashes) {
                $hash = @hash_file('sha256', $path);
                $row['sha256'] = $hash === false ? '' : $hash;
            }
            $out[] = $row;
        }
        // Newest first: compare the parsed (timestamp, sequence) pair, not the
        // raw name — with mixed legacy names, strcmp would misorder versions
        // created within the same second.
        usort($out, static function (array $a, array $b): int {
            $pa = PathPolicy::parseBackupName($a['name']);
            $pb = PathPolicy::parseBackupName($b['name']);
            $ka = [$pa['stamp'] ?? '', $pa['seq'] ?? 0];
            $kb = [$pb['stamp'] ?? '', $pb['seq'] ?? 0];
            return $kb <=> $ka ?: strcmp($b['name'], $a['name']);
        });
        return $out;
    }

    /** @return array{bytes:string,sha256:string,mtime:int} */
    public function read(string $templateId, string $backupName): array
    {
        if (!PathPolicy::isSafeBackupName($backupName)) {
            throw TemplateStudioException::pathNotAllowed('backup-name');
        }
        $dir  = $this->dirFor($templateId);
        $path = $dir . DIRECTORY_SEPARATOR . $backupName;
        if (is_link($path) || !is_file($path)) {
            throw TemplateStudioException::notFound('The backup file');
        }
        $real     = realpath($path);
        $realRoot = realpath($this->root);
        if ($real === false || $realRoot === false || !PathPolicy::isContainedIn($real, $realRoot)) {
            throw TemplateStudioException::pathNotAllowed('containment');
        }
        $size = @filesize($real);
        if ($size === false || $size > Config::MAX_TEMPLATE_BYTES) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The backup file is not readable.', ['reason' => 'too-large']);
        }
        $bytes = @file_get_contents($real);
        if ($bytes === false) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The backup file could not be read.');
        }
        $mtime = @filemtime($real);
        return ['bytes' => $bytes, 'sha256' => hash('sha256', $bytes), 'mtime' => $mtime === false ? 0 : $mtime];
    }

    /**
     * Remove one backup version.
     *
     * Same containment rules as read(): a resolved path outside the backup
     * root, a symlink, or a name the policy rejects is refused rather than
     * unlinked. Retention normally prunes old versions on its own; this exists
     * so a user can drop a snapshot deliberately (flash space, a bad edit that
     * should not be restorable).
     *
     * Only callers that still hold the template may delete a version — a
     * deleted template's newest backup is what makes it recoverable, and
     * Router keeps that invariant.
     *
     * @return array{name:string,size:int}
     */
    public function delete(string $templateId, string $backupName): array
    {
        if (!PathPolicy::isSafeBackupName($backupName)) {
            throw TemplateStudioException::pathNotAllowed('backup-name');
        }
        $dir  = $this->dirFor($templateId);
        $path = $dir . DIRECTORY_SEPARATOR . $backupName;
        if (is_link($path) || !is_file($path)) {
            throw TemplateStudioException::notFound('The backup file');
        }
        $real     = realpath($path);
        $realRoot = realpath($this->root);
        if ($real === false || $realRoot === false || !PathPolicy::isContainedIn($real, $realRoot)) {
            throw TemplateStudioException::pathNotAllowed('containment');
        }
        $size = @filesize($real);
        if (!@unlink($real)) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The backup file could not be removed.');
        }
        return ['name' => $backupName, 'size' => $size === false ? 0 : $size];
    }

    /**
     * Remove every backup version of a template and the now-empty directory.
     *
     * This is the explicit "forget a deleted template" path from the
     * Deleted-templates panel: once a template is gone from the catalog, the
     * user may choose to drop its backups too rather than keep them on flash
     * forever. It only ever touches the backup directory for one ID, never a
     * template file (there is none — that is the point).
     *
     * @return array{id:string,versions:int,bytes:int}
     */
    public function purge(string $templateId): array
    {
        $dir = $this->dirFor($templateId);
        if (!is_dir($dir)) {
            return ['id' => $templateId, 'versions' => 0, 'bytes' => 0];
        }

        $entries = $this->list($templateId);
        $bytes   = 0;
        foreach ($entries as $entry) {
            $path = $dir . DIRECTORY_SEPARATOR . $entry['name'];
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $real     = realpath($path);
            $realRoot = realpath($this->root);
            if ($real === false || $realRoot === false || !PathPolicy::isContainedIn($real, $realRoot)) {
                continue;
            }
            if (@unlink($real)) {
                $bytes += (int)$entry['size'];
            }
        }
        // Drop the directory when it is empty; ignore failures — a leftover
        // empty dir is harmless.
        @rmdir($dir);

        return ['id' => $templateId, 'versions' => count($entries), 'bytes' => $bytes];
    }

    private function dirFor(string $templateId): string
    {
        if (!PathPolicy::isSafeId($templateId)) {
            throw TemplateStudioException::pathNotAllowed('template-id');
        }        return $this->root . DIRECTORY_SEPARATOR . $templateId;
    }

    private function ensureDir(string $templateId): string
    {
        $dir = $this->dirFor($templateId);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new TemplateStudioException('BACKUP_FAILED', 'The backup directory could not be created.');
            }
        }
        return $dir;
    }

    /** Keep at most N versions of one template, oldest first. */
    private function pruneTemplate(string $templateId): void
    {
        $entries = $this->list($templateId);
        $dir     = $this->dirFor($templateId);
        for ($i = $this->maxVersions; $i < count($entries); $i++) {
            @unlink($dir . DIRECTORY_SEPARATOR . $entries[$i]['name']);
        }
    }

    /**
     * Enforce the global byte cap. The newest backup of each template is
     * always kept so a template never becomes unrestorable.
     */
    private function pruneTotalBytes(): void
    {
        $all = [];
        $newestPerTemplate = [];

        foreach (@scandir($this->root) ?: [] as $templateId) {
            if (!PathPolicy::isSafeId($templateId)) {
                continue;
            }
            $entries = $this->list($templateId, false);
            if ($entries === []) {
                continue;
            }
            $newestPerTemplate[$templateId] = $entries[0]['name'];
            foreach ($entries as $entry) {
                $all[] = ['template' => $templateId, 'name' => $entry['name'], 'size' => $entry['size']];
            }
        }

        $total = array_sum(array_column($all, 'size'));
        if ($total <= $this->maxTotalBytes) {
            return;
        }

        usort($all, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
        foreach ($all as $entry) {
            if ($total <= $this->maxTotalBytes) {
                break;
            }
            if ($newestPerTemplate[$entry['template']] === $entry['name']) {
                continue;
            }
            $path = $this->root . DIRECTORY_SEPARATOR . $entry['template'] . DIRECTORY_SEPARATOR . $entry['name'];
            if (@unlink($path)) {
                $total -= $entry['size'];
            }
        }
    }
}
