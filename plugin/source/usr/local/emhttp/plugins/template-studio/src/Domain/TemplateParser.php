<?php
declare(strict_types=1);
/*
 * XML -> TemplateDocument.
 *
 * Hardening: LIBXML_NONET, no entity substitution, no external DTD loading,
 * size cap before parse, BOM stripped for parsing only. The DOM is retained
 * with preserveWhiteSpace so untouched regions serialise back unchanged.
 *
 * Parsing never leaks filenames into error messages (files are read as bytes
 * and parsed from string) and never returns Config values in warnings.
 */

namespace TemplateStudio\Domain;

use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;

final class TemplateParser
{
    /**
     * Root-level elements this build understands. Anything else is preserved
     * and reported, never dropped (PHASE0_REPORT F5).
     */
    public const KNOWN_ELEMENTS = [
        'Name', 'Repository', 'Registry', 'Network', 'Networking', 'Shell', 'Privileged',
        'PrivilegedReq', 'Overview', 'Support', 'Project', 'Category', 'WebUI', 'TemplateURL',
        'Icon', 'IconSecure', 'Requires', 'ExtraParams', 'Config', 'PostArgs', 'Date', 'Changes',
        'Beta', 'GitHub', 'ReadMe', 'DonateText', 'DonateLink', 'DonateImg', 'Description',
        'Version', 'Tag', 'Banner', 'Screenshot', 'Debug', 'Hostname', 'MyIP', 'ExtraHosts',
        'CPUset', 'CPUSet', 'CPUShares', 'Memory', 'Cmd', 'Entrypoint',
    ];

    public const KNOWN_CONFIG_ATTRIBUTES = [
        'Name', 'Target', 'Default', 'Mode', 'Description', 'Type',
        'Display', 'Required', 'Mask',
    ];

    /** Types the visual builder supports; others are preserved, not edited. */
    public const EDITABLE_CONFIG_TYPES = ['Path', 'Port', 'Variable', 'Device'];

    public const DISPLAY_VALUES = ['always', 'advanced', 'hidden'];

    /**
     * Element name => line number from the last successful parse.
     *
     * DOMNode::getLineNo() gives the real source position because libxml records
     * it during the parse, so a validator finding can name the line the user
     * has to look at (FR-009) without a second scan of the text.
     *
     * Rebuilt by every parseString() call, so a stale map can never be read.
     * Keys: lower-case element name for container fields, and `Config:<id>`
     * for each entry.
     *
     * @var array<string,int>
     */
    private array $lastLineMap = [];

    /** @return array<string,int> */
    public function lastLineMap(): array
    {
        return $this->lastLineMap;
    }

    /**
     * Element name (and `Config[<id>]`) => source line, from one pass over the
     * parsed DOM. libxml records the line during the parse, so this is the real
     * position and needs no second scan of the text.
     *
     * Keys are lower-case element names for the singleton fields a validator
     * can name, plus `Config:<config id>` so a per-entry finding points at its
     * own line even when several <Config> elements exist.
     *
     * @return array<string,int>
     */
    private function buildLineMap(\DOMDocument $dom): array
    {
        $root = $dom->documentElement;
        if ($root === null) {
            return [];
        }
        $map = [];
        $configIndex = 0;
        foreach ($root->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $line = $node->getLineNo();
            if ($line <= 0) {
                continue;
            }
            $tag = strtolower($node->nodeName);
            if (!isset($map[$tag])) {
                $map[$tag] = $line;
            }
            if ($node->nodeName === 'Config') {
                $id = $this->configId(
                    $node->getAttribute('Name'),
                    $node->getAttribute('Target'),
                    ($configIndex + 1) * 10
                );
                $map['Config:' . $id] = $line;
                $configIndex++;
            }
        }
        return $map;
    }

    public function parseFile(string $path, ?string $filename = null): TemplateDocument
    {
        $size = @filesize($path);
        if ($size === false) {
            throw TemplateStudioException::notFound('The template file');
        }
        if ($size > Config::MAX_TEMPLATE_BYTES) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The template file is too large to open.', ['reason' => 'too-large']);
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The template file could not be read.');
        }
        return $this->parseString($bytes, $filename ?? basename($path));
    }

    public function parseString(string $xml, string $filename = ''): TemplateDocument
    {
        // Editors on Windows add a BOM; the declaration must be first. The
        // bytes on disk are untouched, this only affects the in-memory parse.
        if (strncmp($xml, "\xEF\xBB\xBF", 3) === 0) {
            $xml = substr($xml, 3);
        }
        if (trim($xml) === '') {
            throw TemplateStudioException::validation('The template file is empty.', ['reason' => 'empty']);
        }
        if (strlen($xml) > Config::MAX_TEMPLATE_BYTES) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The template is too large to parse.', ['reason' => 'too-large']);
        }

        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = true;
        $dom->formatOutput       = false;
        $dom->resolveExternals   = false;
        $dom->substituteEntities = false;
        $dom->validateOnParse    = false;

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $ok = $dom->loadXML($xml, LIBXML_NONET);
        } catch (\ValueError $e) {
            // PHP 8 throws for an empty source string rather than returning false.
            $ok = false;
        }
        $rawErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        // Remembered so the DOM can carry it: a schema/compatibility finding
        // then points at a line instead of only naming a field (FR-009).
        $this->lastLineMap = $ok ? $this->buildLineMap($dom) : [];

        if (!$ok) {
            throw TemplateStudioException::validation(
                'The template is not well-formed XML.',
                ['reason' => 'malformed', 'errors' => $this->summariseErrors($rawErrors)]
            );
        }

        $root = $dom->documentElement;
        if ($root === null) {
            throw TemplateStudioException::validation('The template has no root element.', ['reason' => 'empty']);
        }
        if ($root->localName !== 'Container') {
            throw TemplateStudioException::validation(
                'The root element must be <Container>.',
                ['reason' => 'root-element', 'found' => $root->localName]
            );
        }

        $warnings        = [];
        $unknownElements = [];
        $sourceOnly      = false;

        if ($dom->doctype !== null) {
            $warnings[] = [
                'code'    => 'doctype-present',
                'message' => 'The template declares a DOCTYPE. External entities are never resolved; editing is restricted to source mode.',
            ];
            $sourceOnly = true;
        }
        if ($this->containsEntityReference($dom)) {
            $warnings[] = [
                'code'    => 'entity-references-present',
                'message' => 'Entity references are present. They are preserved verbatim; editing is restricted to source mode.',
            ];
            $sourceOnly = true;
        }

        $container      = $this->extractContainer($root);
        $configs        = [];
        $networkCount   = 0;
        $seenNames      = [];
        $order          = 0;

        foreach ($root->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                // A non-whitespace text node directly under <Container> is
                // almost always a mistake — a stray string dropped next to a
                // tag (e.g. "<Name>x</Name>garbage") instead of wrapped in its
                // own element. It parses as legal XML, so surface it rather
                // than silently carrying it through a save.
                if ($node instanceof \DOMText && trim($node->nodeValue ?? '') !== '') {
                    $warnings[] = [
                        'code'    => 'stray-text-node',
                        'message' => 'Stray text "' . substr(trim($node->nodeValue ?? ''), 0, 40) . '" was found directly inside <Container> and is not wrapped in an element.',
                    ];
                }
                continue;
            }
            $tag = $node->nodeName;

            if ($tag === 'Config') {
                $order += 10;
                $entry = $this->extractConfig($node, $order, $seenNames, $warnings);
                $configs[] = $entry;
                continue;
            }

            if ($tag === 'Network') {
                $networkCount++;
            }

            if (!in_array($tag, self::KNOWN_ELEMENTS, true)) {
                $unknownElements[] = $tag;
                $warnings[] = [
                    'code'    => 'unknown-element:' . $this->safeName($tag),
                    'message' => 'Unknown element <' . $this->safeName($tag) . '> is preserved unchanged.',
                ];
            }
        }

        if ($networkCount > 1) {
            // PHASE0_REPORT F7: 7.4 supports multiple custom networks; the
            // model cannot represent them yet, so flag instead of guessing.
            $warnings[] = [
                'code'    => 'multiple-network-elements',
                'message' => 'The template declares more than one <Network> element; they are preserved but only the first is shown.',
            ];
        }
        if (($container['network'] ?? '') === '') {
            $warnings[] = [
                'code'    => 'network-missing',
                'message' => 'No <Network> element found; Unraid defaults apply.',
            ];
        }

        return new TemplateDocument(
            $dom,
            hash('sha256', $xml),
            $filename,
            $warnings,
            array_values(array_unique($unknownElements)),
            $sourceOnly,
            $container,
            $configs,
            $this->lastLineMap
        );
    }

    private function extractContainer(\DOMElement $root): array
    {
        $get = fn(string $name): string => $this->childText($root, $name);

        $privileged = $this->childText($root, 'Privileged');
        return [
            'name'       => $get('Name'),
            'repository' => $get('Repository'),
            'registry'   => $get('Registry'),
            'network'    => $get('Network'),
            'shell'      => $get('Shell'),
            'privileged' => $privileged === '' ? null : $this->toBool($privileged),
            'overview'   => $get('Overview'),
            'category'   => $get('Category'),
            'webui'      => $get('WebUI'),
            'icon'       => $get('Icon'),
            'support'    => $get('Support'),
            'project'    => $get('Project'),
            'version'    => $root->getAttribute('version'),
        ];
    }

    /**
     * @param array<string,true> $seenNames mutated to detect duplicates
     * @param list<array{code:string,message:string}> $warnings mutated
     */
    private function extractConfig(\DOMElement $config, int $order, array &$seenNames, array &$warnings): ConfigEntry
    {
        $attributes = [];
        foreach ($config->attributes as $attr) {
            $attributes[$attr->nodeName] = $attr->nodeValue ?? '';
        }

        $unknown = [];
        foreach ($attributes as $name => $value) {
            if (!in_array($name, self::KNOWN_CONFIG_ATTRIBUTES, true)) {
                $unknown[$name] = $value;
                $warnings[] = [
                    'code'    => 'config-unknown-attribute:' . $this->safeName($name),
                    'message' => 'Unknown Config attribute "' . $this->safeName($name) . '" is preserved unchanged.',
                ];
            }
        }

        $name   = $attributes['Name'] ?? '';
        $target = $attributes['Target'] ?? '';
        $type   = $attributes['Type'] ?? '';
        $mask   = $this->toBool($attributes['Mask'] ?? 'false');
        $value  = $config->textContent;

        if (trim($type) === '') {
            $warnings[] = [
                'code'    => 'config-missing-type',
                'message' => 'A Config entry has no Type attribute; it cannot be edited in the visual builder.',
            ];
        } elseif (!in_array($type, self::EDITABLE_CONFIG_TYPES, true)) {
            $warnings[] = [
                'code'    => 'config-unsupported-type:' . $this->safeName($type),
                'message' => 'Config type "' . $this->safeName($type) . '" is preserved but not editable in the visual builder.',
            ];
        }

        if ($name !== '' && isset($seenNames[$name])) {
            $warnings[] = [
                'code'    => 'duplicate-config-name:' . $this->safeName($name),
                'message' => 'Duplicate Config name "' . $this->safeName($name) . '".',
            ];
        }
        $seenNames[$name] = true;

        // Never include the value itself, only the fact that one is present.
        if ($mask && ($value !== '' || ($attributes['Default'] ?? '') !== '')) {
            $warnings[] = [
                'code'    => 'masked-value-present:' . $this->safeName($name),
                'message' => 'A masked Config entry has a non-empty value. Masking is display-only.',
            ];
        }

        return new ConfigEntry(
            id: $this->configId($name, $target, $order),
            order: $order,
            name: $name,
            target: $target,
            default: $attributes['Default'] ?? '',
            value: $value,
            mode: $attributes['Mode'] ?? '',
            description: $attributes['Description'] ?? '',
            type: $type,
            display: $attributes['Display'] ?? '',
            required: $this->toBool($attributes['Required'] ?? 'false'),
            mask: $mask,
            unknownAttributes: $unknown,
            hasTextValue: $config->hasChildNodes(),
        );
    }

    /** Stable across round-trips: derived from data Unraid itself preserves. */
    private function configId(string $name, string $target, int $order): string
    {
        return 'cfg-' . substr(hash('sha256', $order . "\x00" . $name . "\x00" . $target), 0, 12);
    }

    private function childText(\DOMElement $parent, string $name): string
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->nodeName === $name) {
                return $node->textContent;
            }
        }
        return '';
    }

    private function toBool(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['true', 'yes', '1'], true);
    }

    private function containsEntityReference(\DOMNode $node): bool
    {
        if ($node->nodeType === XML_ENTITY_REF_NODE) {
            return true;
        }
        foreach ($node->childNodes as $child) {
            if ($this->containsEntityReference($child)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<\LibXMLError> $errors */
    private function summariseErrors(array $errors): array
    {
        $out = [];
        foreach (array_slice($errors, 0, 3) as $error) {
            $message = trim(preg_replace('/\s+/', ' ', $error->message) ?? '');
            if ($message === '') {
                continue;
            }
            $out[] = ['line' => $error->line, 'message' => substr($message, 0, 200)];
        }
        return $out;
    }

    /** Element/attribute names go into warning text: keep them printable. */
    private function safeName(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9._:-]/', '?', $name) ?? '?';
    }
}
