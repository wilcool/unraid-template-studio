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
                    $errors[] = ['code' => 'config-name-empty', 'message' => 'A Config entry has no name.', 'field' => 'config.' . $entry->id];
                }
                if (trim($entry->target) === '') {
                    $errors[] = ['code' => 'config-target-empty', 'message' => 'Config "' . ($entry->name ?: '(unnamed)') . '" has no target.', 'field' => 'config.' . $entry->id];
                }
                if (!in_array($type, TemplateParser::EDITABLE_CONFIG_TYPES, true)) {
                    $warnings[] = [
                        'code'    => 'config-type-non-visual',
                        'message' => 'Config type "' . $type . '" is not editable in the visual builder (strict profile).',
                    ];
                }
                if ($type === 'Path' && $entry->target !== '' && !str_starts_with($entry->target, '/')) {
                    $errors[] = ['code' => 'path-target-relative', 'message' => 'Path Config "' . $entry->name . '" must use an absolute container path.', 'field' => 'config.' . $entry->id];
                }
                if ($type === 'Port' && $entry->target !== '' && !ctype_digit($entry->target)) {
                    $errors[] = ['code' => 'port-target-not-numeric', 'message' => 'Port Config "' . $entry->name . '" must use a numeric container port.', 'field' => 'config.' . $entry->id];
                }
                if ($type === 'Port' && $entry->target !== '' && isset($seenPorts[$entry->target])) {
                    $errors[] = ['code' => 'duplicate-port-target', 'message' => 'Container port ' . $entry->target . ' is mapped more than once.', 'field' => 'config.' . $entry->id];
                }
                if ($type === 'Port') {
                    $seenPorts[$entry->target] = true;
                }
                if ($entry->name !== '' && isset($seenNames[$entry->name])) {
                    $errors[] = ['code' => 'duplicate-config-name', 'message' => 'Config name "' . $entry->name . '" is used more than once.', 'field' => 'config.' . $entry->id];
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
            'errors'   => $this->withLines($errors, $doc),
            'warnings' => $this->withLines($warnings, $doc),
            'policy'   => $profile === self::PROFILE_STRICT
                ? 'Strict rules are Template Studio policy, not official Unraid requirements.'
                : '',
        ];
    }

    /**
     * Attach a source line to every finding that can be located (FR-009).
     *
     * A finding without a resolvable line keeps `line => null` rather than
     * pointing at line 1: a wrong line is worse than none, because it sends
     * the user to edit the wrong element.
     *
     * @param list<array<string,mixed>> $findings
     * @return list<array<string,mixed>>
     */
    private function withLines(array $findings, TemplateDocument $doc): array
    {
        foreach ($findings as $index => $finding) {
            if (isset($finding['line']) && is_int($finding['line'])) {
                continue;
            }
            $findings[$index]['line'] = $doc->lineFor((string)($finding['field'] ?? ''));
        }
        return $findings;
    }

    /**
     * Layer diagnostics: checks that run *in addition to* the profile.
     *
     * This used to call validate() again inside the compatibility layer, which
     * meant every profile error appeared twice (once from the profile, once
     * restated under "Unraid Compatibility") and, when the configured profile
     * was strict, the layer judged by the wrong rules. A layer now reports only
     * what the profile does not already cover, so one problem is one finding.
     */
    public function validateAdvanced(TemplateDocument $doc, array $settings): array
    {
        $enabled = $settings['layers'] ?? [];
        $policy = ($settings['bestPracticePolicy'] ?? 'advisory') === 'block' ? 'block' : 'advisory';
        $layers = [];
        foreach (['xmlSyntax' => 'XML Syntax', 'schema' => 'Schema', 'unraidCompatibility' => 'Unraid Compatibility', 'bestPractices' => 'Best Practices'] as $key => $name) {
            $layers[$key] = ['name' => $name, 'enabled' => (bool)($enabled[$key] ?? true), 'findings' => []];
        }
        $add = static function (string $layer, string $severity, string $code, string $field, string $message) use (&$layers, $policy): void {
            if ($layer === 'bestPractices' && $policy === 'block') $severity = 'error';
            $layers[$layer]['findings'][] = compact('layer', 'severity', 'code', 'field', 'message');
        };
        // A document reaching this method has already passed secure XML parsing.
        if ($layers['xmlSyntax']['enabled']) $add('xmlSyntax', 'ok', 'xml-well-formed', 'xml', 'XML is well formed.');
        $dom = $doc->dom(); $root = $dom->documentElement;
        if ($layers['schema']['enabled']) {
            if (!$root || $root->tagName !== 'Container') $add('schema', 'error', 'container-root-required', 'xml', 'Root element must be Container.');
            $singletonCounts = [];
            if ($root) foreach ($root->childNodes as $child) if ($child instanceof \DOMElement && in_array($child->tagName, ['Name', 'Repository', 'Registry', 'Privileged'], true)) $singletonCounts[$child->tagName] = ($singletonCounts[$child->tagName] ?? 0) + 1;
            foreach ($singletonCounts as $tag => $count) if ($count > 1) $add('schema', 'error', 'duplicate-singleton', strtolower($tag), 'A singleton container element is repeated.');
        }
        if ($layers['unraidCompatibility']['enabled']) {
            // Deliberately no validate() call here. The profile already judged
            // these rules and its findings are shown above this panel; calling
            // it again restated each one under a second heading and, with a
            // strict profile configured, judged by different rules. Only the
            // checks the profile does not make belong to this layer.
            $network = trim((string)($doc->container()['network'] ?? ''));
            if ($network !== '' && (preg_match('/[\x00-\x20]/', $network) || !preg_match('/^[A-Za-z0-9_.:-]+$/', $network))) $add('unraidCompatibility', 'error', 'network-invalid', 'network', 'Network contains an invalid value.');
            foreach ($doc->configs() as $entry) {
                $field = 'config.' . $entry->id;
                if ($entry->type === 'Port') {
                    foreach ([$entry->target, $entry->default] as $port) if ($port !== '' && !preg_match('/^\d+(?:-\d+)?$/', $port)) { $add('unraidCompatibility', 'error', 'port-invalid', $field, 'Port must be a number or range.'); break; }
                }
                if ($entry->type === 'Path' && $entry->target !== '' && !str_starts_with($entry->target, '/')) $add('unraidCompatibility', 'error', 'container-path-invalid', $field, 'Container path must be absolute.');
            }
        }
        if ($layers['bestPractices']['enabled']) {
            $configs = $doc->configs(); $seen = [];
            foreach ($configs as $entry) {
                $field = 'config.' . $entry->id;
                if ($entry->type === 'Variable' && $entry->target !== '') {
                    if (isset($seen['var:' . strtolower($entry->target)])) $add('bestPractices', 'warning', 'duplicate-variable', $field, 'Environment variable is defined more than once.');
                    $seen['var:' . strtolower($entry->target)] = true;
                }
                if ($entry->type === 'Path' && $entry->target !== '') {
                    if (isset($seen['path:' . $entry->target])) $add('bestPractices', 'warning', 'duplicate-container-path', $field, 'Container path is mapped more than once.');
                    $seen['path:' . $entry->target] = true;
                    if (in_array(strtolower($entry->default), ['/','/boot','/etc','/root'], true)) $add('bestPractices', 'warning', 'sensitive-host-path', $field, 'Host path appears to expose a sensitive system location.');
                }
                if ($entry->type === 'Port' && $entry->default !== '') {
                    $key = strtolower($entry->mode) . ':' . $entry->default;
                    if (isset($seen['port:' . $key])) $add('bestPractices', 'warning', 'duplicate-host-port', $field, 'Host port mapping is duplicated.');
                    $seen['port:' . $key] = true;
                }
            }
            $container = $doc->container();
            if (strcasecmp(trim((string)($container['privileged'] ?? '')), 'true') === 0) $add('bestPractices', 'warning', 'privileged-container', 'privileged', 'Privileged mode is enabled.');
            if (preg_match('/(?:^|:)latest$/i', trim((string)($container['repository'] ?? '')))) $add('bestPractices', 'warning', 'latest-image-tag', 'repository', 'The image uses the mutable latest tag.');
        }
        foreach ($layers as $key => $layer) if (!$layer['enabled']) $layers[$key]['state'] = 'disabled'; else $layers[$key]['state'] = 'checked';
        // Layer findings name a field too (`config.<id>`, `repository`, ...),
        // so they get the same line treatment as the profile findings.
        foreach ($layers as $key => $layer) {
            $layers[$key]['findings'] = $this->withLines($layer['findings'], $doc);
        }
        $errors = []; foreach ($layers as $layer) foreach ($layer['findings'] as $f) if ($f['severity'] === 'error') $errors[] = $f;
        return ['valid' => $errors === [], 'layers' => $layers, 'errors' => $errors, 'policy' => $policy];
    }
}
