<?php
declare(strict_types=1);

namespace TemplateStudio\Service;

use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\FilesystemAdapter;

/** Local, versioned settings for the optional advanced validation layers. */
final class ValidationSettingsStore
{
    /**
     * Fixed-name settings files this store owns. Public so a data purge can
     * name the same files instead of duplicating the literal. Guarded by a
     * test that asserts it is part of Config::SETTING_FILES.
     */
    public const FILES = ['validation-settings.json'];

    private const FILE = self::FILES[0];

    public function __construct(private readonly FilesystemAdapter $fs) {}

    public function get(): array
    {
        $defaults = self::defaults();
        try {
            $bytes = $this->fs->readPluginSetting(self::FILE);
        } catch (TemplateStudioException) {
            return $defaults + ['warning' => 'Advanced validation settings could not be read; defaults are being used.'];
        }
        if ($bytes === null) {
            return $defaults;
        }
        $data = json_decode($bytes, true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['layers'] ?? null)
            || !in_array($data['bestPracticePolicy'] ?? null, ['advisory', 'block'], true)) {
            return $defaults + ['warning' => 'Advanced validation settings are invalid; defaults are being used.'];
        }
        foreach (array_keys($defaults['layers']) as $layer) {
            if (!is_bool($data['layers'][$layer] ?? null)) {
                return $defaults + ['warning' => 'Advanced validation settings are invalid; defaults are being used.'];
            }
        }
        return ['layers' => array_intersect_key($data['layers'], $defaults['layers']), 'bestPracticePolicy' => $data['bestPracticePolicy']];
    }

    public static function defaults(): array
    {
        return [
            'layers' => [
                'xmlSyntax' => true,
                'schema' => true,
                'unraidCompatibility' => true,
                'bestPractices' => true,
            ],
            'bestPracticePolicy' => 'advisory',
        ];
    }

    public function save(array $input): array
    {
        $policy = $input['bestPracticePolicy'] ?? null;
        $layers = $input['layers'] ?? null;
        if (!is_array($layers) || !in_array($policy, ['advisory', 'block'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Advanced validation settings are invalid.', ['reason' => 'validation-settings']);
        }
        $normalized = [];
        foreach (array_keys(self::defaults()['layers']) as $layer) {
            if (!is_bool($layers[$layer] ?? null)) {
                throw new TemplateStudioException('INVALID_REQUEST', 'Each validation layer must be enabled or disabled.', ['reason' => 'validation-settings']);
            }
            $normalized[$layer] = $layers[$layer];
        }
        $data = ['version' => 1, 'layers' => $normalized, 'bestPracticePolicy' => $policy];
        $bytes = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($bytes)) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'Advanced validation settings could not be encoded.');
        }
        $this->fs->writePluginSetting(self::FILE, $bytes . "\n");
        return ['layers' => $normalized, 'bestPracticePolicy' => $policy];
    }
}
