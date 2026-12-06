<?php
declare(strict_types=1);
/*
 * Local, versioned plugin settings (PRD FR-017).
 *
 * Three values, each one deliberately narrow:
 *
 *   defaultAppdataPath  a host path *prefix* used to prefill a new Path
 *                       entry's Default. It is never opened, created or
 *                       probed — it is text placed in a template, so a typo
 *                       costs a wrong default, never a filesystem access.
 *                       Still validated as `/mnt/...` so it cannot be used to
 *                       write a template that points outside the array.
 *   backupLocation      an enum, not a path. The two roots are constants in
 *                       this class, because AGENTS.md rule 3 forbids accepting
 *                       a filesystem path from the browser: a dropdown of
 *                       enumerated roots cannot be turned into an arbitrary
 *                       write target.
 *   validationProfile   compatibility (tolerant, ships as the default) or
 *                       strict (Template Studio policy). This is the
 *                       "validation strictness" FR-017 asks for, applied to
 *                       every validate/save/apply that does not name a
 *                       profile explicitly.
 *
 * The file lives beside validation-settings.json under the fixed plugin
 * directory and is listed in FILES so a data purge removes it with the rest.
 */

namespace TemplateStudio\Service;

use TemplateStudio\Config;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\FilesystemAdapter;

final class SettingsStore
{
    /** Fixed-name settings files this store owns (purge names them too). */
    public const FILES = ['settings.json'];

    private const FILE = self::FILES[0];

    public const LOCATION_FLASH   = 'flash';
    public const LOCATION_APPDATA = 'appdata';

    /**
     * Where backups go for each enumerated location.
     *
     * flash   the plugin directory on /boot: survives a cache-disk failure and
     *         needs no array mount, but is FAT32 with limited write endurance.
     * appdata the usual Unraid appdata share: better endurance and room, but
     *         unavailable while the array is stopped.
     */
    public const LOCATIONS = [
        self::LOCATION_FLASH   => Config::PLUGIN_DIR . '/backups',
        self::LOCATION_APPDATA => '/mnt/user/appdata/template-studio/backups',
    ];

    public const PROFILES = [TemplateValidator::PROFILE_COMPATIBILITY, TemplateValidator::PROFILE_STRICT];

    public const DEFAULT_APPDATA_PATH = '/mnt/user/appdata';

    private const MAX_APPDATA_PATH = 200;

    public function __construct(private readonly FilesystemAdapter $fs) {}

    /** @return array{defaultAppdataPath:string,backupLocation:string,validationProfile:string,warning?:string} */
    public function get(): array
    {
        $defaults = self::defaults();
        try {
            $bytes = $this->fs->readPluginSetting(self::FILE);
        } catch (TemplateStudioException) {
            return $defaults + ['warning' => 'Local settings could not be read; defaults are being used.'];
        }
        if ($bytes === null) {
            return $defaults;
        }
        $data = json_decode($bytes, true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1) {
            return $defaults + ['warning' => 'Local settings are invalid; defaults are being used.'];
        }

        $appdata = is_string($data['defaultAppdataPath'] ?? null) ? $data['defaultAppdataPath'] : '';
        $location = $data['backupLocation'] ?? null;
        $profile = $data['validationProfile'] ?? null;
        if (!self::isSafeAppdataPath($appdata)
            || !is_string($location) || !isset(self::LOCATIONS[$location])
            || !in_array($profile, self::PROFILES, true)) {
            return $defaults + ['warning' => 'Local settings are invalid; defaults are being used.'];
        }

        return [
            'defaultAppdataPath' => $appdata,
            'backupLocation'     => $location,
            'validationProfile'  => $profile,
        ];
    }

    public static function defaults(): array
    {
        return [
            'defaultAppdataPath' => self::DEFAULT_APPDATA_PATH,
            'backupLocation'     => self::LOCATION_FLASH,
            'validationProfile'  => TemplateValidator::PROFILE_COMPATIBILITY,
        ];
    }

    public function save(array $input): array
    {
        $current = $this->get();
        $profile = $input['validationProfile'] ?? $current['validationProfile'];
        $appdata = $input['defaultAppdataPath'] ?? $current['defaultAppdataPath'];
        $location = $input['backupLocation'] ?? $current['backupLocation'];

        if (!is_string($profile) || !in_array($profile, self::PROFILES, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The validation profile must be compatibility or strict.', ['reason' => 'validationProfile']);
        }
        if (!is_string($appdata) || !self::isSafeAppdataPath($appdata)) {
            throw new TemplateStudioException(
                'INVALID_REQUEST',
                'The default appdata path must be an absolute path under /mnt/ without "..".',
                ['reason' => 'defaultAppdataPath']
            );
        }
        if (!is_string($location) || !isset(self::LOCATIONS[$location])) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown backup location.', ['reason' => 'backupLocation']);
        }

        $this->write([
            'defaultAppdataPath' => $appdata,
            'backupLocation'     => $location,
            'validationProfile'  => $profile,
        ]);

        return [
            'defaultAppdataPath' => $appdata,
            'backupLocation'     => $location,
            'validationProfile'  => $profile,
        ];
    }

    /** Persist only the backup location (the versions move separately). */
    public function saveBackupLocation(string $location): void
    {
        if (!isset(self::LOCATIONS[$location])) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown backup location.', ['reason' => 'backupLocation']);
        }
        $current = $this->get();
        $this->write([
            'defaultAppdataPath' => $current['defaultAppdataPath'],
            'backupLocation'     => $location,
            'validationProfile'  => $current['validationProfile'],
        ]);
    }

    /** The validation profile every unnamed request should use. */
    public function validationProfile(): string
    {
        return $this->get()['validationProfile'];
    }

    /** Absolute backup root for an enumerated location. */
    public static function backupRootFor(string $location): string
    {
        if (!isset(self::LOCATIONS[$location])) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown backup location.', ['reason' => 'backupLocation']);
        }
        return self::LOCATIONS[$location];
    }

    /**
     * An appdata prefix that cannot escape /mnt and cannot carry control
     * characters into a template. Deliberately does not check existence: the
     * path is a suggestion written into a new template, not a place this
     * plugin reads or writes.
     */
    public static function isSafeAppdataPath(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_APPDATA_PATH) {
            return false;
        }
        if (!str_starts_with($path, '/mnt/')) {
            return false;
        }
        if (str_contains($path, '..') || str_contains($path, "\0")) {
            return false;
        }
        if (preg_match('#^/mnt/[A-Za-z0-9._/-]+$#', $path) !== 1) {
            return false;
        }
        // No trailing slash and no empty segment ("//").
        return !str_ends_with($path, '/') && !str_contains($path, '//');
    }

    private function write(array $values): void
    {
        $data = ['version' => 1] + $values;
        $bytes = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($bytes)) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'Local settings could not be encoded.');
        }
        $this->fs->writePluginSetting(self::FILE, $bytes . "\n");
    }
}
