<?php
declare(strict_types=1);
/*
 * Backups live on the flash device, which is FAT32: small files, limited
 * space, limited write endurance. Therefore retention caps both the number of
 * versions per template and the total bytes under the backup root, and every
 * backup is written with the same temp-file + atomic rename used for templates.
 *
 * Layout: <root>/<template-id>/<UTC timestamp>-<hash8>-<template>.xml plus a
 * small adjacent .meta.json sidecar (full checksum and manual keep lock).
 */

namespace TemplateStudio\Fs;

use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Service\SettingsStore;

final class BackupManager
{
    private readonly string $root;
    private readonly int $maxVersions;
    private readonly int $maxTotalBytes;
    private bool $settingsReadable = true;

    /**
     * The backup root the settings currently name (PRD FR-017).
     *
     * Read from the local settings file rather than a constant so switching
     * the location actually moves where new versions are written. The value is
     * an enumerated location resolved through SettingsStore::LOCATIONS — never
     * a path from the browser. A settings file that cannot be read falls back
     * to flash, which is the location that works without the array mounted.
     */
    public static function configuredRoot(?FilesystemAdapter $fs = null): string
    {
        try {
            $location = (new SettingsStore($fs ?? new FilesystemAdapter()))->get()['backupLocation'];
            return SettingsStore::backupRootFor($location);
        } catch (\Throwable) {
            return SettingsStore::LOCATIONS[SettingsStore::LOCATION_FLASH];
        }
    }

    public function __construct(
        string $root = '',
        ?int $maxVersions = null,
        ?int $maxTotalBytes = null,
    ) {
        // Not a promoted property: an empty argument means "whatever the
        // settings say", which can only be resolved after construction starts.
        $this->root = $root !== '' ? $root : self::configuredRoot();
        $this->maxVersions = max(1, $maxVersions ?? Config::BACKUP_VERSIONS_PER_TEMPLATE);
        $this->maxTotalBytes = max(1, $maxTotalBytes ?? Config::BACKUP_BYTES_TOTAL);
    }

    /** @return array{mode:string,count:int,days:int,bytesLimit:int,warning?:string} */
    public function retentionSettings(): array
    {
        $settings = $this->loadSettings();
        return $settings;
    }

    /** @return array{versions:int,bytes:int,locked:int,bytesLimit:int,overLimit:bool} */
    public function retentionStats(): array
    {
        $versions = 0;
        $bytes = 0;
        $locked = 0;
        foreach ($this->templateIds() as $id) {
            foreach ($this->list($id, false) as $entry) {
                $versions++;
                $bytes += $entry['size'];
                $locked += $entry['locked'] ? 1 : 0;
            }
        }
        return ['versions' => $versions, 'bytes' => $bytes, 'locked' => $locked, 'bytesLimit' => $this->maxTotalBytes, 'overLimit' => $bytes > $this->maxTotalBytes];
    }

    /** Persist validated retention settings and apply them to existing history. */
    public function saveRetentionSettings(string $mode, int $count, int $days): array
    {
        if (!in_array($mode, ['count', 'age', 'mixed', 'forever'], true)
            || $count < 1 || $count > 500 || $days < 1 || $days > 3650) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Backup retention settings are outside the supported range.', ['reason' => 'retention']);
        }
        $this->ensureRoot();
        $settings = ['version' => 1, 'mode' => $mode, 'count' => $count, 'days' => $days];
        FilesystemAdapter::writeFileAtomic($this->settingsPath(), json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->settingsReadable = true;
        $pruned = $this->pruneAll();
        return ['settings' => $this->retentionSettings(), 'pruned' => $pruned];
    }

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
        try {
            $this->writeMetadata($templateId, $name, hash('sha256', $bytes), false);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        $pruned = $this->pruneAll();

        return ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'pruned' => $pruned];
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
        if (is_link($this->root) || !is_dir($this->root)) {
            return [];
        }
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
     * @return list<array{name:string,size:int,mtime:int,sha256?:string,locked:bool,integrity:string}>
     */
    public function list(string $templateId, bool $includeHashes = true): array
    {
        $dir = $this->dirFor($templateId);
        if (is_link($this->root) || is_link($dir) || !is_dir($dir)) {
            return [];
        }
        $realDir = realpath($dir);
        $realRoot = realpath($this->root);
        if ($realDir === false || $realRoot === false || !PathPolicy::isContainedIn($realDir, $realRoot)) {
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
            $metadata = $this->readMetadata($templateId, $name);
            $row['locked'] = (bool)($metadata['locked'] ?? false);
            $row['integrity'] = 'unknown';
            if ($includeHashes) {
                $hash = @hash_file('sha256', $path);
                $row['sha256'] = $hash === false ? '' : $hash;
                $row['integrity'] = $hash === false ? 'unknown' : $this->integrityStatus($name, $hash, $metadata);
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

    /** @return array{bytes:string,sha256:string,mtime:int,integrity:string} */
    public function read(string $templateId, string $backupName): array
    {
        if (!PathPolicy::isSafeBackupName($backupName)) {
            throw TemplateStudioException::pathNotAllowed('backup-name');
        }
        $dir  = $this->checkedTemplateDir($templateId);
        $path = $dir . DIRECTORY_SEPARATOR . $backupName;
        if (is_link($path) || !is_file($path)) {
            throw TemplateStudioException::notFound('The backup file');
        }
        $real     = realpath($path);
        if ($real === false || !PathPolicy::isContainedIn($real, $dir)) {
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
        $sha256 = hash('sha256', $bytes);
        $integrity = $this->integrityStatus($backupName, $sha256, $this->readMetadata($templateId, $backupName));
        if ($integrity !== 'ok') {
            throw new TemplateStudioException('BACKUP_INTEGRITY_FAILED', 'This backup failed its integrity check and cannot be restored.', ['reason' => $integrity]);
        }
        $mtime = @filemtime($real);
        return ['bytes' => $bytes, 'sha256' => $sha256, 'mtime' => $mtime === false ? 0 : $mtime, 'integrity' => $integrity];
    }

    /** Protect or unprotect a verified snapshot from automatic cleanup. */
    public function setLocked(string $templateId, string $backupName, bool $locked): array
    {
        $snapshot = $this->read($templateId, $backupName);
        $this->writeMetadata($templateId, $backupName, $snapshot['sha256'], $locked);
        return ['name' => $backupName, 'locked' => $locked, 'integrity' => 'ok'];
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
        $dir  = $this->checkedTemplateDir($templateId);
        $path = $dir . DIRECTORY_SEPARATOR . $backupName;
        if (is_link($path) || !is_file($path)) {
            throw TemplateStudioException::notFound('The backup file');
        }
        $real     = realpath($path);
        if ($real === false || !PathPolicy::isContainedIn($real, $dir)) {
            throw TemplateStudioException::pathNotAllowed('containment');
        }
        $size = @filesize($real);
        if (!@unlink($real)) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The backup file could not be removed.');
        }
        $this->removeMetadata($templateId, $backupName);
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
        if (is_link($this->root) || is_link($dir)) {
            throw TemplateStudioException::pathNotAllowed('backup-symlink');
        }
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
                $this->removeMetadata($templateId, $entry['name']);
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
        $this->ensureRoot();
        $dir = $this->dirFor($templateId);
        if (is_link($dir)) {
            throw TemplateStudioException::pathNotAllowed('backup-template-symlink');
        }
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new TemplateStudioException('BACKUP_FAILED', 'The backup directory could not be created.');
            }
        }
        return $dir;
    }

    /** Apply the count/age/mixed policy and then the flash byte safety cap. */
    public function pruneAll(): array
    {
        $settings = $this->loadSettings();
        if (!$this->settingsReadable || $settings['mode'] === 'forever') {
            $total = $this->totalBytes();
            return ['removedCount' => 0, 'removedBytes' => 0, 'retainedCount' => $this->totalCount(), 'retainedBytes' => $total, 'overLimit' => $total > $this->maxTotalBytes];
        }
        $removed = ['count' => 0, 'bytes' => 0];
        foreach ($this->templateIds() as $templateId) {
            $entries = $this->list($templateId, false);
            foreach ($entries as $index => $entry) {
                $newest = $index === 0; // also protects the only recovery version of a deleted template
                if ($newest || $entry['locked'] || $this->withinPolicy($entry, $index, $settings)) {
                    continue;
                }
                if ($this->removeAutomatically($templateId, $entry['name'])) {
                    $removed['count']++;
                    $removed['bytes'] += $entry['size'];
                }
            }
        }

        // The independent 16 MiB flash safety cap still applies to finite
        // policies. It follows the same lock and newest-version protections.
        $all = [];
        foreach ($this->templateIds() as $templateId) {
            foreach ($this->list($templateId, false) as $entry) {
                $all[] = ['template' => $templateId] + $entry;
            }
        }
        $total = array_sum(array_column($all, 'size'));
        usort($all, static fn(array $a, array $b): int => [$a['mtime'], $a['name']] <=> [$b['mtime'], $b['name']]);
        foreach ($all as $entry) {
            if ($total <= $this->maxTotalBytes) {
                break;
            }
            $entries = $this->list($entry['template'], false);
            if (($entries[0]['name'] ?? '') === $entry['name'] || $entry['locked']) {
                continue;
            }
            if ($this->removeAutomatically($entry['template'], $entry['name'])) {
                $total -= $entry['size'];
                $removed['count']++;
                $removed['bytes'] += $entry['size'];
            }
        }
        $remainingCount = $this->totalCount();
        $remainingBytes = $this->totalBytes();
        return ['removedCount' => $removed['count'], 'removedBytes' => $removed['bytes'], 'retainedCount' => $remainingCount, 'retainedBytes' => $remainingBytes, 'overLimit' => $remainingBytes > $this->maxTotalBytes];
    }

    private function withinPolicy(array $entry, int $index, array $settings): bool
    {
        $withinCount = $index < $settings['count'];
        $cutoff = time() - ($settings['days'] * 86400);
        $withinAge = (int)$entry['mtime'] >= $cutoff;
        return match ($settings['mode']) {
            'count' => $withinCount,
            'age' => $withinAge,
            'mixed' => $withinCount || $withinAge,
            default => true,
        };
    }

    private function removeAutomatically(string $templateId, string $backupName): bool
    {
        $metadata = $this->readMetadata($templateId, $backupName);
        if (($metadata['locked'] ?? false) === true) {
            return false;
        }
        try {
            $dir = $this->checkedTemplateDir($templateId);
        } catch (TemplateStudioException) {
            return false;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $backupName;
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        $real = realpath($path);
        if ($real === false || !PathPolicy::isContainedIn($real, $dir) || !@unlink($real)) {
            return false;
        }
        $this->removeMetadata($templateId, $backupName);
        return true;
    }

    private function totalCount(): int
    {
        return array_sum(array_map(fn(string $id): int => count($this->list($id, false)), $this->templateIds()));
    }

    private function totalBytes(): int
    {
        $total = 0;
        foreach ($this->templateIds() as $id) {
            foreach ($this->list($id, false) as $entry) {
                $total += $entry['size'];
            }
        }
        return $total;
    }

    private function loadSettings(): array
    {
        $defaults = [
            'mode' => $this->maxVersions === Config::BACKUP_VERSIONS_PER_TEMPLATE ? 'mixed' : 'count',
            'count' => $this->maxVersions,
            'days' => Config::BACKUP_DAYS,
            'bytesLimit' => $this->maxTotalBytes,
        ];
        if (is_link($this->root)) {
            $this->settingsReadable = false;
            return $defaults + ['warning' => 'Backup settings could not be read; automatic cleanup is paused.'];
        }
        $path = $this->settingsPath();
        if (!file_exists($path) && !is_link($path)) {
            $this->settingsReadable = true;
            return $defaults;
        }
        if (is_link($path) || (@filesize($path) ?: 0) > 4096) {
            $this->settingsReadable = false;
            return $defaults + ['warning' => 'Backup settings could not be read; automatic cleanup is paused.'];
        }
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['version'] ?? null) !== 1
            || !in_array($data['mode'] ?? null, ['count', 'age', 'mixed', 'forever'], true)
            || !is_int($data['count'] ?? null) || $data['count'] < 1 || $data['count'] > 500
            || !is_int($data['days'] ?? null) || $data['days'] < 1 || $data['days'] > 3650) {
            $this->settingsReadable = false;
            return $defaults + ['warning' => 'Backup settings are invalid; automatic cleanup is paused.'];
        }
        $this->settingsReadable = true;
        return ['mode' => $data['mode'], 'count' => $data['count'], 'days' => $data['days'], 'bytesLimit' => $this->maxTotalBytes];
    }

    private function settingsPath(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . 'retention.json';
    }

    private function checkedTemplateDir(string $templateId): string
    {
        $dir = $this->dirFor($templateId);
        if (is_link($this->root) || is_link($dir)) {
            throw TemplateStudioException::pathNotAllowed('backup-symlink');
        }
        $root = realpath($this->root);
        $real = realpath($dir);
        if ($root === false || $real === false || !PathPolicy::isContainedIn($real, $root)) {
            throw TemplateStudioException::notFound('The backup directory');
        }
        return $real;
    }

    private function ensureRoot(): void
    {
        if (is_link($this->root)) {
            throw TemplateStudioException::pathNotAllowed('backup-root-symlink');
        }
        if (!is_dir($this->root) && !@mkdir($this->root, 0755, true) && !is_dir($this->root)) {
            throw new TemplateStudioException('WRITE_FAILED', 'The backup directory could not be created.');
        }
        if (realpath($this->root) === false) {
            throw new TemplateStudioException('WRITE_FAILED', 'The backup directory could not be resolved.');
        }
    }

    private function metadataPath(string $templateId, string $backupName): string
    {
        return $this->dirFor($templateId) . DIRECTORY_SEPARATOR . $backupName . '.meta.json';
    }

    private function readMetadata(string $templateId, string $backupName): ?array
    {
        $path = $this->metadataPath($templateId, $backupName);
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        if (is_link($path) || !is_file($path) || (@filesize($path) ?: 0) > 2048) {
            return ['invalid' => true, 'locked' => true];
        }
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_string($data['sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/', $data['sha256']) !== 1 || !is_bool($data['locked'] ?? null)) {
            return ['invalid' => true, 'locked' => true];
        }
        return $data;
    }

    private function writeMetadata(string $templateId, string $backupName, string $sha256, bool $locked): void
    {
        $data = ['version' => 1, 'sha256' => $sha256, 'locked' => $locked];
        FilesystemAdapter::writeFileAtomic($this->metadataPath($templateId, $backupName), json_encode($data, JSON_UNESCAPED_SLASHES) . "\n");
    }

    private function removeMetadata(string $templateId, string $backupName): void
    {
        $path = $this->metadataPath($templateId, $backupName);
        if (is_link($path)) {
            return;
        }
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function integrityStatus(string $backupName, string $sha256, ?array $metadata): string
    {
        if (($metadata['invalid'] ?? false) === true) {
            return 'unknown';
        }
        if (is_string($metadata['sha256'] ?? null)) {
            return hash_equals($metadata['sha256'], $sha256) ? 'ok' : 'corrupt';
        }
        $parsed = PathPolicy::parseBackupName($backupName);
        return $parsed !== null && hash_equals($parsed['hash'], substr($sha256, 0, 8)) ? 'ok' : 'corrupt';
    }
}
