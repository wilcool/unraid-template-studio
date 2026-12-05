<?php
declare(strict_types=1);

namespace TemplateStudio\Service;

use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;

/**
 * Converts a bounded block-YAML Compose subset to separate Unraid templates.
 * This is intentionally not a general YAML parser. Unsupported constructs are
 * reported in preview and are never silently treated as imported.
 */
final class ComposeImporter
{
    private const MAX_BYTES = 1048576;
    private const MAX_SERVICES = 50;
    private const MAX_LINES = 12000;

    public function __construct(
        private readonly TemplateParser $parser,
        private readonly TemplateValidator $validator,
    ) {}

    public function preview(string $source, string $prefix): array
    {
        if (trim($source) === '') {
            return ['prefix' => '', 'services' => [], 'warnings' => [], 'errors' => ['The Compose file is empty.']];
        }
        if (strlen($source) > self::MAX_BYTES) {
            return ['prefix' => '', 'services' => [], 'warnings' => [], 'errors' => ['The Compose file exceeds the 1 MiB limit.']];
        }
        $prefix = $this->safePrefix($prefix);
        [$specs, $warnings, $errors] = $this->parseCompose($source);
        if (count($specs) > self::MAX_SERVICES) {
            $errors[] = 'The Compose file has more than 50 services.';
            $specs = array_slice($specs, 0, self::MAX_SERVICES, true);
        }
        if ($specs === [] && $errors === []) {
            $errors[] = 'No services were found under the top-level services key.';
        }
        if (count($specs) > 1) {
            $warnings[] = $this->warning('service-networking-not-transferred', 'Compose service-to-service networks, DNS names and dependency ordering are not recreated by separate Unraid templates.');
        }

        $services = [];
        $filenames = [];
        foreach ($specs as $name => $spec) {
            $service = $this->convertService($name, $spec, $prefix);
            if ($errors !== []) {
                $service['errors'][] = 'The Compose document contains structural errors; correct them before creating templates.';
                $service['canCreate'] = false;
            }
            $key = strtolower($service['filename']);
            if (isset($filenames[$key])) {
                $service['errors'][] = 'Its generated filename collides with another service name.';
                $service['canCreate'] = false;
            }
            $filenames[$key] = true;
            $services[] = $service;
        }
        return ['prefix' => $prefix, 'services' => $services, 'warnings' => $warnings, 'errors' => $errors];
    }

    private function parseCompose(string $source): array
    {
        $tokens = [];
        $errors = [];
        $source = preg_replace('/^\xEF\xBB\xBF/', '', $source) ?? $source;
        $rawLines = preg_split('/\r\n|\n|\r/', $source) ?: [];
        if (count($rawLines) > self::MAX_LINES) {
            return [[], [], ['The Compose file has too many lines.']];
        }
        foreach ($rawLines as $index => $raw) {
            if (str_contains($raw, "\t")) {
                $errors[] = 'Line ' . ($index + 1) . ' uses tabs for indentation; use spaces.';
                continue;
            }
            $indent = strlen($raw) - strlen(ltrim($raw, ' '));
            $content = $this->stripComment(substr($raw, $indent));
            if (trim($content) === '') {
                continue;
            }
            if ($indent % 2 !== 0 || $indent > 8) {
                $errors[] = 'Line ' . ($index + 1) . ' has unsupported indentation.';
                continue;
            }
            if (in_array(trim($content), ['---', '...'], true)) {
                $errors[] = 'Line ' . ($index + 1) . ' uses an unsupported multi-document marker.';
                continue;
            }
            $tokens[] = ['indent' => $indent, 'content' => rtrim($content), 'line' => $index + 1];
        }
        if ($errors !== []) {
            return [[], [], $errors];
        }

        $services = [];
        $warnings = [];
        $inServices = false;
        $current = null;
        $seenServicesBlock = false;
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token['indent'] === 0) {
                $current = null;
                $inServices = false;
                $pair = $this->mappingPair($token['content']);
                if ($pair === null) {
                    $errors[] = 'Line ' . $token['line'] . ' is not a supported top-level mapping.';
                    continue;
                }
                [$key, $value] = $pair;
                if ($key === 'services') {
                    if ($seenServicesBlock) {
                        $errors[] = 'The Compose file has more than one services mapping.';
                    }
                    $seenServicesBlock = true;
                    if ($value !== '') {
                        $errors[] = 'Line ' . $token['line'] . ' must use a block services mapping.';
                    }
                    $inServices = true;
                } elseif (!in_array($key, ['version', 'name'], true)) {
                    $warnings[] = $this->warning('top-level-not-transferred', 'Top-level Compose key "' . $key . '" is not transferred to Unraid templates.');
                }
                continue;
            }
            if (!$inServices) {
                continue;
            }
            if ($token['indent'] === 2) {
                $pair = $this->mappingPair($token['content']);
                if ($pair === null || $pair[1] !== '' || !$this->validServiceName($pair[0])) {
                    $errors[] = 'Line ' . $token['line'] . ' has an invalid service declaration.';
                    $current = null;
                    continue;
                }
                $current = $pair[0];
                if (isset($services[$current])) {
                    $errors[] = 'Service names must be unique.';
                    $current = null;
                    continue;
                }
                $services[$current] = ['properties' => [], 'warnings' => []];
                continue;
            }
            if ($token['indent'] === 4 && $current !== null) {
                $pair = $this->mappingPair($token['content']);
                if ($pair === null) {
                    $services[$current]['warnings'][] = $this->warning('unsupported-service-yaml', 'A service property uses unsupported YAML syntax and was not converted.');
                    continue;
                }
                [$key, $inline] = $pair;
                if (array_key_exists($key, $services[$current]['properties'])) {
                    $services[$current]['warnings'][] = $this->warning('duplicate-service-key', 'Duplicate service key "' . $key . '" was not converted.');
                    continue;
                }
                $children = [];
                while (isset($tokens[$i + 1]) && $tokens[$i + 1]['indent'] > 4) {
                    $children[] = $tokens[++$i];
                }
                [$value, $blockWarnings] = $this->parseBlockValue($inline, $children);
                $services[$current]['properties'][$key] = $value;
                array_push($services[$current]['warnings'], ...$blockWarnings);
                continue;
            }
            $errors[] = 'Line ' . $token['line'] . ' is outside a supported services block.';
        }
        if (!$seenServicesBlock) {
            $errors[] = 'The Compose file must contain a top-level services mapping.';
        }
        return [$services, $warnings, $errors];
    }

    private function parseBlockValue(string $inline, array $children): array
    {
        $warnings = [];
        if ($inline !== '') {
            $value = $this->scalar($inline);
            if ($value === null && trim($inline) !== 'null' && trim($inline) !== '~') {
                $warnings[] = $this->warning('unsupported-yaml-scalar', 'A YAML scalar uses syntax outside the supported subset and was ignored.');
            }
            if ($children !== []) {
                $warnings[] = $this->warning('nested-scalar-content', 'Nested YAML under a scalar value was ignored.');
            }
            return [$value, $warnings];
        }
        if ($children === []) {
            return [null, []];
        }
        $base = $children[0]['indent'];
        foreach ($children as $child) {
            if ($child['indent'] !== $base) {
                return [null, [$this->warning('nested-yaml-not-supported', 'Nested or mixed YAML structures were not converted.')]];
            }
        }
        $isList = str_starts_with($children[0]['content'], '-');
        $values = [];
        foreach ($children as $child) {
            if ($isList) {
                if (!preg_match('/^-\s*(.*)$/', $child['content'], $match)) {
                    return [null, [$this->warning('mixed-yaml-block', 'Mixed list and mapping content was not converted.')]];
                }
                $raw = (string)$match[1];
                $value = $this->scalar($raw);
                if ($value === null && trim($raw) !== 'null' && trim($raw) !== '~') {
                    $warnings[] = $this->warning('unsupported-yaml-scalar', 'A list value uses syntax outside the supported subset and was ignored.');
                } else {
                    $values[] = $value;
                }
            } else {
                $pair = $this->mappingPair($child['content']);
                if ($pair === null) {
                    $warnings[] = $this->warning('unsupported-yaml-map-entry', 'A nested mapping entry uses unsupported YAML syntax and was ignored.');
                    continue;
                }
                [$key, $raw] = $pair;
                if (array_key_exists($key, $values)) {
                    $warnings[] = $this->warning('duplicate-map-key', 'A duplicate nested mapping key was ignored.');
                    continue;
                }
                $value = $this->scalar($raw);
                if ($value === null && trim($raw) !== '' && trim($raw) !== 'null' && trim($raw) !== '~') {
                    $warnings[] = $this->warning('unsupported-yaml-scalar', 'A mapping value uses syntax outside the supported subset and was ignored.');
                } else {
                    $values[$key] = $value;
                }
            }
        }
        return [$values, $warnings];
    }

    private function convertService(string $name, array $spec, string $prefix): array
    {
        $p = $spec['properties'];
        $warnings = $spec['warnings'];
        $errors = [];
        $supported = ['image', 'container_name', 'ports', 'volumes', 'environment', 'privileged', 'network_mode'];
        foreach ($p as $key => $_) {
            if (in_array($key, $supported, true)) {
                continue;
            }
            $message = match ($key) {
                'depends_on' => 'depends_on is not converted; the generated template will not start or order other services.',
                'networks' => 'Compose networks and aliases are not converted; configure Unraid networking separately.',
                'build' => 'build context and Dockerfile are not converted. Use image to create a template.',
                'env_file' => 'env_file is not read; external files and host paths are never opened by the importer.',
                default => 'Service option "' . $key . '" is not represented in Unraid XML and was not converted.',
            };
            $warnings[] = $this->warning('service-option-not-transferred', $message);
        }

        $image = $this->scalarProperty($p, 'image');
        if ($image === '') {
            $errors[] = 'No image value is available; this service cannot be converted to a template.';
        }
        $containerName = $this->scalarProperty($p, 'container_name');
        if ($containerName === '') {
            $containerName = $name;
        }
        if (preg_match('/\$\{[^}]*\}/', $image . ' ' . $containerName)) {
            $warnings[] = $this->warning('interpolation-not-resolved', 'Compose variable interpolation is left literal; .env and shell variables are not read.');
        }

        $network = strtolower($this->scalarProperty($p, 'network_mode'));
        if (!in_array($network, ['bridge', 'host', 'none'], true)) {
            if ($network !== '') {
                $warnings[] = $this->warning('network-mode-not-mapped', 'This network_mode is not bridge, host or none; the generated template uses bridge.');
            }
            $network = 'bridge';
        }
        $privileged = strtolower($this->scalarProperty($p, 'privileged'));
        if (!in_array($privileged, ['', 'true', 'false'], true)) {
            $warnings[] = $this->warning('privileged-value-invalid', 'privileged is not a boolean; the generated template uses false.');
            $privileged = 'false';
        }
        if ($privileged === 'true') {
            $warnings[] = $this->warning('privileged-container', 'This service requests privileged mode. Review the security impact before using the generated template.');
        }

        $configs = [];
        foreach ($this->asList($p['ports'] ?? null, 'ports', $warnings) as $port) {
            foreach ($this->parsePort((string)$port, $warnings) as $mapping) {
                $configs[] = $this->config('Port: ' . $mapping['container'], $mapping['container'], $mapping['host'], $mapping['protocol'], 'Compose published port', 'Port', 'false');
            }
        }
        foreach ($this->asList($p['volumes'] ?? null, 'volumes', $warnings) as $volume) {
            $mapping = $this->parseVolume((string)$volume, $warnings);
            if ($mapping !== null) {
                $configs[] = $this->config('Path: ' . $mapping['container'], $mapping['container'], $mapping['host'], $mapping['mode'], 'Compose volume mapping; review the host path.', 'Path', 'false');
            }
        }
        foreach ($this->environment($p['environment'] ?? null, $warnings) as [$key, $value]) {
            $mask = preg_match('/(PASS|TOKEN|SECRET|CREDENTIAL|PRIVATE.?KEY)/i', $key) === 1 ? 'true' : 'false';
            if ($mask === 'true') {
                $warnings[] = $this->warning('environment-masked', 'Environment variable "' . $key . '" is marked masked in the template; Mask does not encrypt XML.');
            }
            if (preg_match('/\$\{[^}]*\}/', $value)) {
                $warnings[] = $this->warning('interpolation-not-resolved', 'Compose interpolation in an environment value is left literal; .env and shell variables are not read.');
            }
            $configs[] = $this->config('Variable: ' . $key, $key, $value, '', 'Imported from Compose environment.', 'Variable', $mask);
        }

        $filename = $this->filename($prefix, $name);
        $xml = '';
        if ($errors === []) {
            $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Container version=\"2\">\n"
                . '  <Name>' . $this->xml($containerName) . "</Name>\n"
                . '  <Repository>' . $this->xml($image) . "</Repository>\n"
                . '  <Network>' . $this->xml($network) . "</Network>\n"
                . '  <Privileged>' . $this->xml($privileged === 'true' ? 'true' : 'false') . "</Privileged>\n"
                . implode('', array_map(static fn(string $config): string => '  ' . $config . "\n", $configs))
                . "</Container>\n";
            try {
                $doc = $this->parser->parseString($xml, $filename);
                $validation = $this->validator->validate($doc, TemplateValidator::PROFILE_COMPATIBILITY);
                if (!$validation['valid']) {
                    $errors[] = 'The generated template failed compatibility validation.';
                }
                foreach ($validation['warnings'] as $warning) {
                    $warnings[] = $this->warning((string)$warning['code'], (string)$warning['message']);
                }
            } catch (\Throwable) {
                $errors[] = 'The generated XML could not be parsed safely.';
            }
        }
        return [
            'service' => $name,
            'containerName' => $containerName,
            'filename' => $filename,
            'image' => $image,
            'xml' => $xml,
            'warnings' => $warnings,
            'errors' => array_values(array_unique($errors)),
            'canCreate' => $errors === [],
        ];
    }

    private function parsePort(string $value, array &$warnings): array
    {
        $value = trim($value);
        if ($value === '') {
            $warnings[] = $this->warning('port-empty', 'An empty port mapping was not converted.');
            return [];
        }
        $protocol = 'tcp';
        if (str_contains($value, '/')) {
            [$value, $protocol] = explode('/', $value, 2);
            $protocol = strtolower($protocol);
        }
        if (!in_array($protocol, ['tcp', 'udp'], true)) {
            $warnings[] = $this->warning('port-protocol-not-mapped', 'Ports using protocols other than TCP or UDP were not converted.');
            return [];
        }
        $hostIp = '';
        if (preg_match('/^\[([^]]+)\]:(.*)$/', $value, $match)) {
            $hostIp = $match[1];
            $value = $match[2];
        }
        $parts = explode(':', $value);
        if (count($parts) > 2) {
            if ($hostIp !== '' || count($parts) !== 3) {
                $warnings[] = $this->warning('port-syntax-not-mapped', 'This port syntax (including an unbracketed IP address) was not converted.');
                return [];
            }
            $hostIp = array_shift($parts);
        }
        if ($hostIp !== '') {
            $warnings[] = $this->warning('port-host-ip-ignored', 'The published host IP is not represented in Unraid XML; the port mapping is imported without that binding restriction.');
        }
        $host = count($parts) === 2 ? $parts[0] : '';
        $container = count($parts) === 2 ? $parts[1] : $parts[0];
        $hostRange = $host === '' ? [] : $this->portRange($host);
        $containerRange = $this->portRange($container);
        if ($containerRange === null || ($host !== '' && $hostRange === null)) {
            $warnings[] = $this->warning('port-syntax-not-mapped', 'A non-numeric or invalid port mapping was not converted.');
            return [];
        }
        if ($host !== '' && count($hostRange) !== count($containerRange)) {
            $warnings[] = $this->warning('port-range-mismatch', 'A port range with different published and container lengths was not converted.');
            return [];
        }
        if (count($containerRange) > 16) {
            $warnings[] = $this->warning('port-range-too-large', 'A port range wider than 16 entries was not converted.');
            return [];
        }
        $result = [];
        foreach ($containerRange as $i => $port) {
            $result[] = ['container' => (string)$port, 'host' => $host === '' ? '' : (string)$hostRange[$i], 'protocol' => $protocol];
        }
        return $result;
    }

    private function portRange(string $value): ?array
    {
        if (preg_match('/^(\d+)(?:-(\d+))?$/', $value, $m) !== 1) {
            return null;
        }
        $start = (int)$m[1];
        $end = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : $start;
        return $start < 1 || $end > 65535 || $end < $start ? null : range($start, $end);
    }

    private function parseVolume(string $value, array &$warnings): ?array
    {
        $parts = explode(':', trim($value));
        if ($value === '' || count($parts) > 3 || preg_match('/^[A-Za-z]:\\\\/', $value) === 1) {
            $warnings[] = $this->warning('volume-syntax-not-mapped', 'This volume syntax was not converted; use Linux-style source:target[:mode].');
            return null;
        }
        if (count($parts) === 1) {
            [$host, $container, $mode] = ['', $parts[0], 'rw'];
            $warnings[] = $this->warning('anonymous-volume', 'A target-only volume has no host path; choose one after import.');
        } else {
            [$host, $container] = [$parts[0], $parts[1]];
            $mode = $parts[2] ?? 'rw';
            if ($host === '' || preg_match('/^[A-Za-z0-9_.-]+$/', $host) === 1) {
                $warnings[] = $this->warning('named-volume-not-mapped', 'A named Compose volume has no Unraid host path; its Path default is blank and needs configuration.');
                $host = '';
            } elseif (!str_starts_with($host, '/') && !str_starts_with($host, './') && !str_starts_with($host, '../')) {
                $warnings[] = $this->warning('volume-source-review', 'This volume source is not an absolute or relative Linux path; review it before creating a container.');
            }
            if (str_starts_with($host, './') || str_starts_with($host, '../')) {
                $warnings[] = $this->warning('relative-volume-path', 'A relative Compose host path was retained literally; replace it with an absolute Unraid host path.');
            }
        }
        if (!str_starts_with($container, '/')) {
            $warnings[] = $this->warning('volume-target-invalid', 'A volume target that is not an absolute container path was not converted.');
            return null;
        }
        if (!in_array($mode, ['rw', 'ro'], true)) {
            $warnings[] = $this->warning('volume-mode-review', 'Compose volume modifiers beyond rw/ro are not represented; the mapping uses rw.');
            $mode = str_contains($mode, 'ro') ? 'ro' : 'rw';
        }
        return ['host' => $host, 'container' => $container, 'mode' => $mode];
    }

    private function environment(mixed $value, array &$warnings): array
    {
        if ($value === null) {
            return [];
        }
        $result = [];
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $entry) {
                if (!is_string($entry) || $entry === '') {
                    $warnings[] = $this->warning('environment-entry-not-mapped', 'A non-text Compose environment entry was not converted.');
                    continue;
                }
                $at = strpos($entry, '=');
                $key = $at === false ? $entry : substr($entry, 0, $at);
                $text = $at === false ? '' : substr($entry, $at + 1);
                if ($at === false) {
                    $warnings[] = $this->warning('environment-value-unresolved', 'Environment variable "' . $key . '" has no value in Compose; the host environment was not read.');
                }
                if ($this->validEnvironmentName($key)) {
                    $result[] = [$key, $text];
                } else {
                    $warnings[] = $this->warning('environment-name-invalid', 'An environment variable with an unsupported name was not converted.');
                }
            }
            return $result;
        }
        if (!is_array($value)) {
            $warnings[] = $this->warning('environment-shape-not-mapped', 'environment must be a block mapping or block list; this value was not converted.');
            return [];
        }
        foreach ($value as $key => $text) {
            if (!is_string($key) || !$this->validEnvironmentName($key)) {
                $warnings[] = $this->warning('environment-name-invalid', 'An environment variable with an unsupported name was not converted.');
                continue;
            }
            if (!is_string($text)) {
                $text = '';
                $warnings[] = $this->warning('environment-value-unresolved', 'Environment variable "' . $key . '" has no concrete Compose value; the host environment was not read.');
            }
            $result[] = [$key, $text];
        }
        return $result;
    }

    private function asList(mixed $value, string $key, array &$warnings): array
    {
        if ($value === null) {
            return [];
        }
        if (is_array($value) && array_is_list($value)) {
            return array_values(array_filter($value, 'is_string'));
        }
        if (is_string($value)) {
            return [$value];
        }
        $warnings[] = $this->warning($key . '-shape-not-mapped', $key . ' uses a mapping or complex YAML form that was not converted.');
        return [];
    }

    private function scalarProperty(array $properties, string $key): string
    {
        $value = $properties[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    private function config(string $name, string $target, string $default, string $mode, string $description, string $type, string $mask): string
    {
        $attributes = [
            'Name' => $name, 'Target' => $target, 'Default' => $default,
            'Mode' => $mode, 'Description' => $description, 'Type' => $type,
            'Display' => 'always', 'Required' => 'false', 'Mask' => $mask,
        ];
        $xml = '<Config';
        foreach ($attributes as $key => $value) {
            $xml .= ' ' . $key . '="' . $this->xml($value) . '"';
        }
        return $xml . '/>';
    }

    private function filename(string $prefix, string $service): string
    {
        $slug = preg_replace('/[^A-Za-z0-9._-]+/', '-', $service) ?? '';
        $slug = trim($slug, '.-_') ?: 'service';
        $room = max(1, 68 - strlen('my-' . $prefix . '-.xml'));
        return 'my-' . $prefix . '-' . rtrim(substr($slug, 0, $room), '. ') . '.xml';
    }

    private function safePrefix(string $prefix): string
    {
        $prefix = preg_replace('/\.(?:ya?ml)$/i', '', basename(str_replace('\\', '/', $prefix))) ?? '';
        $prefix = preg_replace('/[^A-Za-z0-9._-]+/', '-', $prefix) ?? '';
        $prefix = substr(trim($prefix, '.-_'), 0, 28);
        return $prefix !== '' ? $prefix : 'compose';
    }

    private function validServiceName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/', $name) === 1;
    }

    private function validEnvironmentName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1;
    }

    private function mappingPair(string $line): ?array
    {
        return preg_match('/^([A-Za-z0-9_.-]+):(?:[ \t]*(.*))?$/', $line, $m) === 1
            ? [$m[1], trim((string)($m[2] ?? ''))]
            : null;
    }

    private function scalar(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || in_array($raw, ['null', '~'], true)) {
            return null;
        }
        if (str_starts_with($raw, '[') || str_starts_with($raw, '{') || str_starts_with($raw, '|')
            || str_starts_with($raw, '>') || str_starts_with($raw, '!') || str_starts_with($raw, '&') || str_starts_with($raw, '*')
            || preg_match('/(^|\s)[&*][A-Za-z0-9_-]+/', $raw) === 1) {
            return null;
        }
        if ($raw[0] === '"') {
            if (!str_ends_with($raw, '"')) {
                return null;
            }
            $decoded = json_decode($raw, true);
            return is_string($decoded) ? $decoded : null;
        }
        if ($raw[0] === "'") {
            return strlen($raw) >= 2 && str_ends_with($raw, "'")
                ? str_replace("''", "'", substr($raw, 1, -1))
                : null;
        }
        return $raw;
    }

    private function stripComment(string $line): string
    {
        $quote = '';
        $escaped = false;
        for ($i = 0, $length = strlen($line); $i < $length; $i++) {
            $char = $line[$i];
            if ($quote === '"') {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quote = '';
                }
                continue;
            }
            if ($quote === "'") {
                if ($char === "'" && ($line[$i + 1] ?? '') === "'") {
                    $i++;
                } elseif ($char === "'") {
                    $quote = '';
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '#' && ($i === 0 || ctype_space($line[$i - 1]))) {
                return rtrim(substr($line, 0, $i));
            }
        }
        return rtrim($line);
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function warning(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
