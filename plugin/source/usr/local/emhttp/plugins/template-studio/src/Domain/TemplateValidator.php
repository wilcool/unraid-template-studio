<?php
declare(strict_types=1);
/*
 * Validation profiles (docs/XML_SPEC.md §8).
 *
 * basic         — well-formed, <Container> root (already guaranteed by parser)
 * compatibility — known fields have plausible values; tolerant, warns by default
 * strict        — project policy, not official Unraid requirements; labelled
 *
 * Every result carries a `policy` label so the UI never presents a Template
 * Studio rule as an Unraid guarantee.
 */

namespace TemplateStudio\Domain;

final class TemplateValidator
{
    public const PROFILE_BASIC         = 'basic';
    public const PROFILE_COMPATIBILITY = 'compatibility';
    public const PROFILE_STRICT        = 'strict';

    public const PROFILES = [self::PROFILE_BASIC, self::PROFILE_COMPATIBILITY, self::PROFILE_STRICT];

    public function validate(TemplateDocument $doc, string $profile = self::PROFILE_COMPATIBILITY): array
    {
        if (!in_array($profile, self::PROFILES, true)) {
            $profile = self::PROFILE_COMPATIBILITY;
        }

        $errors   = [];
        $warnings = $doc->warnings();

        if ($doc->isSourceOnly()) {
            $warnings[] = [
                'code'    => 'source-only-mode',
                'message' => 'This template is limited to source-only mode; structural edits are disabled.',
            ];
        }

        $container = $doc->container();
        $name      = trim((string)($container['name'] ?? ''));
        $repo      = trim((string)($container['repository'] ?? ''));

        if ($profile !== self::PROFILE_BASIC) {
            if ($name === '') {
                $errors[] = ['code' => 'name-required', 'message' => 'The template needs a <Name>.', 'field' => 'name'];
            }
            if ($repo === '') {
                $errors[] = ['code' => 'repository-required', 'message' => 'The template needs a <Repository>.', 'field' => 'repository'];
            }
        }

        $seenNames   = [];
        $seenPorts   = [];

        foreach ($doc->configs() as $entry) {
            $type = $entry->type;

            if ($profile === self::PROFILE_COMPATIBILITY) {
                if ($entry->display !== '' && !in_array($entry->display, TemplateParser::DISPLAY_VALUES, true)) {
                    $warnings[] = [
                        'code'    => 'unexpected-display-value',
                        'message' => 'Config "' . $entry->name . '" has Display="' . $entry->display . '", which is not a known value.',
                    ];
                }
                if ($type === 'Path' && $entry->target !== '' && !str_starts_with($entry->target, '/')) {
                    $warnings[] = [
                        'code'    => 'path-target-relative',
                        'message' => 'Path Config "' . $entry->name . '" has a container path that is not absolute.',
                    ];
                }
            }

            if ($profile === self::PROFILE_STRICT) {
                if (trim($entry->name) === '') {
                    $errors[] = ['code' => 'config-name-empty', 'message' => 'A Config entry has no name.', 'field' => 'config.name'];
                }
                if (trim($entry->target) === '') {
                    $errors[] = ['code' => 'config-target-empty', 'message' => 'Config "' . ($entry->name ?: '(unnamed)') . '" has no target.', 'field' => 'config.target'];
                }
                if (!in_array($type, TemplateParser::EDITABLE_CONFIG_TYPES, true)) {
                    $warnings[] = [
                        'code'    => 'config-type-non-visual',
                        'message' => 'Config type "' . $type . '" is not editable in the visual builder (strict profile).',
                    ];
                }
                if ($type === 'Path' && $entry->target !== '' && !str_starts_with($entry->target, '/')) {
                    $errors[] = ['code' => 'path-target-relative', 'message' => 'Path Config "' . $entry->name . '" must use an absolute container path.', 'field' => 'config.target'];
                }
                if ($type === 'Port' && $entry->target !== '' && !ctype_digit($entry->target)) {
                    $errors[] = ['code' => 'port-target-not-numeric', 'message' => 'Port Config "' . $entry->name . '" must use a numeric container port.', 'field' => 'config.target'];
                }
                if ($type === 'Port' && $entry->target !== '' && isset($seenPorts[$entry->target])) {
                    $errors[] = ['code' => 'duplicate-port-target', 'message' => 'Container port ' . $entry->target . ' is mapped more than once.', 'field' => 'config.target'];
                }
                if ($type === 'Port') {
                    $seenPorts[$entry->target] = true;
                }
                if ($entry->name !== '' && isset($seenNames[$entry->name])) {
                    $errors[] = ['code' => 'duplicate-config-name', 'message' => 'Config name "' . $entry->name . '" is used more than once.', 'field' => 'config.name'];
                }
                $seenNames[$entry->name] = true;
            }
        }

        if ($profile === self::PROFILE_STRICT) {
            $webui = (string)($container['webui'] ?? '');
            if (str_contains($webui, '[PORT:') && !str_contains($webui, ']')) {
                $warnings[] = [
                    'code'    => 'webui-token-unterminated',
                    'message' => 'The WebUI value contains an unterminated [PORT:...] token.',
                ];
            }
        }

        return [
            'valid'    => count($errors) === 0,
            'profile'  => $profile,
            'errors'   => $errors,
            'warnings' => $warnings,
            'policy'   => $profile === self::PROFILE_STRICT
                ? 'Strict rules are Template Studio policy, not official Unraid requirements.'
                : '',
        ];
    }
}
