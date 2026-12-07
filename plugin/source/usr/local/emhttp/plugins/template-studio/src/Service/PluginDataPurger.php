<?php
declare(strict_types=1);
/*
 * Explicit "start from a clean slate" for everything this plugin keeps on
 * flash: backup versions, the operation log and local settings.
 *
 * Uninstall deliberately keeps all of it (AGENTS.md rule 8, SECURITY.md §9):
 * a deleted template is only restorable because its backup survived, and the
 * activity panel is the audit trail of what changed. That also means the two
 * panels under Templates ("Deleted templates" and "Recent activity") come back
 * populated after a reinstall, which reads as leftover state from a plugin the
 * user already removed. This class is the documented way to give that state up
 * from inside the UI, behind the same explicit confirmation the per-template
 * forget action requires.
 *
 * Two scopes, because they mean different things:
 *   orphans  drop backups of templates that no longer exist, plus the log and
 *            the local settings. Templates still in the folder keep their
 *            versions, so rule 8 holds for everything the user can still see.
 *   all      additionally drop the versions of live templates. That removes
 *            every restore point; only an explicit, separate choice may do it.
 *
 * Nothing here accepts a path: every target is a fixed name under the plugin
 * directory or the backup root, and each candidate is checked for symlinks and
 * canonical containment before it is unlinked.
 */

namespace TemplateStudio\Service;

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\PathPolicy;

final class PluginDataPurger
{
    public const SCOPE_ORPHANS = 'orphans';
    public const SCOPE_ALL     = 'all';

    /** Retention policy sits at the backup root, next to the version dirs. */
    private const RETENTION_FILE = 'retention.json';

    public function __construct(
        private readonly BackupManager $backup,
        private readonly AuditLog $log,
        private readonly TemplateCatalog $catalog,
        private readonly string $pluginDir = Config::PLUGIN_DIR,
    ) {}

    /**
     * What a purge would remove, for the panel and the confirmation dialog.
     *
     * Counts are split by scope so the UI can state the consequence exactly:
     * forgetting orphaned backups is not the same as dropping the versions of
     * templates that are still editable.
     *
     * @return array{orphanTemplates:int,orphanVersions:int,orphanBytes:int,liveTemplates:int,liveVersions:int,liveBytes:int,logBytes:int,settings:int}
     */
    public function summary(): array
    {
        $out = [
            'orphanTemplates' => 0, 'orphanVersions' => 0, 'orphanBytes' => 0,
            'liveTemplates'   => 0, 'liveVersions'   => 0, 'liveBytes'   => 0,
            'logBytes'        => 0, 'settings'       => 0,
        ];

        foreach ($this->backup->templateIds() as $id) {
            $entries = $this->backup->list($id, false);
            if ($entries === []) {
                continue;
            }
            $live = $this->catalog->has($id);
            $versions = count($entries);
            $bytes = 0;
            foreach ($entries as $entry) {
                $bytes += (int)$entry['size'];
            }
            if ($live) {
                $out['liveTemplates']++;
                $out['liveVersions'] += $versions;
                $out['liveBytes'] += $bytes;
            } else {
                $out['orphanTemplates']++;
                $out['orphanVersions'] += $versions;
                $out['orphanBytes'] += $bytes;
            }
        }

        foreach ($this->logTargets() as $target) {
            $size = @filesize($target['path']);
            $out['logBytes'] += $size === false ? 0 : (int)$size;
        }
        foreach ($this->settingsTargets() as $target) {
            if ($this->isRemovable($target['path'], $target['root'])) {
                $out['settings']++;
            }
        }

        return $out;
    }

    /**
     * Delete the plugin's flash state in one of the two scopes.
     *
     * The log is deleted and *not* written to afterwards. An earlier version
     * recorded this action as a final line, on the theory that a purge should
     * leave evidence of itself. On a real 7.4.1 box that defeated the whole
     * point: one surviving line is enough for `AuditLog::tail()` to return a
     * row, so the Recent activity panel came back after a reinstall and the
     * plugin still looked like it had left state behind. A purge whose
     * contract is "removes what uninstall keeps" has to leave nothing.
     *
     * The confirmation dialog is what records intent instead: the user reads
     * the consequence and accepts it before the request is sent.
     *
     * @return array{scope:string,templates:int,versions:int,backupBytes:int,files:int,settingsBytes:int,freedBytes:int}
     */
    public function purge(string $scope): array
    {
        if (!in_array($scope, [self::SCOPE_ORPHANS, self::SCOPE_ALL], true)) {
            throw new \TemplateStudio\Error\TemplateStudioException(
                'INVALID_REQUEST',
                'Unknown purge scope.',
                ['reason' => 'scope']
            );
        }

        $templates   = 0;
        $versions    = 0;
        $backupBytes = 0;
        foreach ($this->backup->templateIds() as $id) {
            if ($scope === self::SCOPE_ORPHANS && $this->catalog->has($id)) {
                continue; // a live template keeps every version
            }
            $removed      = $this->backup->purge($id);
            $templates++;
            $versions    += (int)$removed['versions'];
            $backupBytes += (int)$removed['bytes'];
        }

        $files = 0;
        $settingsBytes = 0;
        foreach (array_merge($this->settingsTargets(), $this->logTargets()) as $target) {
            $size = $this->removeFile($target['path'], $target['root']);
            if ($size !== null) {
                $files++;
                $settingsBytes += $size;
            }
        }

        // Empty directories are harmless but make the next install look
        // pre-populated; rmdir only ever succeeds on an empty one, so the
        // backup root survives when a live template still has versions.
        $backupRoot = $this->backup->root();
        if (!is_link($backupRoot) && is_dir($backupRoot) && ($this->backup->templateIds() === [])) {
            @rmdir($backupRoot);
        }
        $logDir = dirname($this->log->path());
        if (!is_link($logDir)) {
            @rmdir($logDir);
        }

        // The repository tree cache is disposable by design (its own class says
        // deleting the directory costs one request), but "clear plugin data"
        // that leaves a snapshot of a repository listing behind is not what the
        // button says — and the snapshot is derived from someone's repository,
        // so it is also the one file a user would not expect to survive.
        $cacheFiles = 0;
        $cacheBytes = 0;
        foreach ($this->cacheTargets() as $target) {
            $size = $this->removeFile($target['path'], $target['root']);
            if ($size !== null) {
                $cacheFiles++;
                $cacheBytes += $size;
            }
        }
        $cacheDir = $this->pluginDir . DIRECTORY_SEPARATOR . Config::CACHE_DIR;
        if (!is_link($cacheDir)) {
            @rmdir($cacheDir); // only succeeds when empty
        }

        return [
            'scope'         => $scope,
            'templates'     => $templates,
            'versions'      => $versions,
            'backupBytes'   => $backupBytes,
            'files'         => $files + $cacheFiles,
            'settingsBytes' => $settingsBytes + $cacheBytes,
            // One number the UI can quote: everything that left flash. On
            // hardware the first version reported freedBytes=0B while removing
            // eight versions, because the backup bytes were tracked separately.
            'freedBytes'    => $backupBytes + $settingsBytes + $cacheBytes,
        ];
    }

    /**
     * Every regular file in the repository cache directory.
     *
     * Walked rather than listed, because the file names are hashes of a key
     * this class cannot recompute. Each candidate still goes through
     * removeFile(), so symlinks and anything resolving outside the directory
     * are refused rather than followed.
     *
     * @return list<array{path:string,root:string}>
     */
    private function cacheTargets(): array
    {
        $root = $this->pluginDir . DIRECTORY_SEPARATOR . Config::CACHE_DIR;
        if (is_link($root) || !is_dir($root)) {
            return [];
        }
        $targets = [];
        foreach (@scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $root . DIRECTORY_SEPARATOR . $entry;
            if (is_file($path)) {
                $targets[] = ['path' => $path, 'root' => $root];
            }
        }
        return $targets;
    }

    /**
     * Log files this plugin writes: the current one and its single rotation,
     * so the list is fixed rather than a directory walk.
     *
     * @return list<array{path:string,root:string}>
     */
    private function logTargets(): array
    {
        $root = dirname($this->log->path());
        return [
            ['path' => $this->log->path(), 'root' => $root],
            ['path' => $this->log->path() . '.1', 'root' => $root],
        ];
    }

    /** @return list<array{path:string,root:string}> */
    private function settingsTargets(): array
    {
        $targets = [
            ['path' => $this->backup->root() . DIRECTORY_SEPARATOR . self::RETENTION_FILE, 'root' => $this->backup->root()],
        ];
        // Config::SETTING_FILES is the single list FilesystemAdapter also
        // checks, so a settings file can never exist that this purge misses.
        foreach (Config::SETTING_FILES as $name) {
            $targets[] = ['path' => $this->pluginDir . DIRECTORY_SEPARATOR . $name, 'root' => $this->pluginDir];
        }
        // A build before this one stored a repository token here. The plugin no
        // longer reads the file, so leaving it behind would leave a credential
        // on flash that the user cannot see and cannot delete from the UI.
        foreach (Config::LEGACY_SETTING_FILES as $name) {
            $targets[] = ['path' => $this->pluginDir . DIRECTORY_SEPARATOR . $name, 'root' => $this->pluginDir];
        }
        return $targets;
    }

    private function isRemovable(string $path, string $root): bool
    {
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        $realRoot = realpath($root);
        $real     = realpath($path);
        return $real !== false && $realRoot !== false && PathPolicy::isContainedIn($real, $realRoot);
    }

    /**
     * Remove one regular file contained in $root.
     *
     * Returns the bytes it held, or null when nothing was removed — a refused
     * symlink, a file outside the root, or a failed unlink.
     */
    private function removeFile(string $path, string $root): ?int
    {
        if (!$this->isRemovable($path, $root)) {
            return null;
        }
        $real = realpath($path);
        if ($real === false) {
            return null;
        }
        $size = @filesize($real);
        if (!@unlink($real)) {
            return null;
        }
        return $size === false ? 0 : (int)$size;
    }
}
