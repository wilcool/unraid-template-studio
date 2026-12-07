<?php
declare(strict_types=1);
/*
 * Structured field editing (Phase 2).
 *
 * The browser never sends XML back: it sends a list of field changes, and this
 * service applies them to the retained DOM. That keeps the storage contract in
 * one place — unknown elements, comments, PIs and namespaces still survive
 * because only the named nodes are touched.
 *
 * Everything accepted here is checked against a whitelist. AGENTS.md rule 5
 * forbids inventing XML: a field can be created only when it is a documented
 * <Container> child, and a Config attribute only when it is one of the ones in
 * docs/XML_SPEC.md.
 */

namespace TemplateStudio\Service;

use TemplateStudio\Domain\TemplateDocument;
use TemplateStudio\Domain\TemplateSerializer;
use TemplateStudio\Error\TemplateStudioException;

final class TemplateEditor
{
    /** Container children a user may edit when they already exist. */
    public const CONTAINER_FIELDS = [
        'Name', 'Repository', 'Network', 'Description', 'Icon', 'WebUI',
        'ExtraParams', 'Support', 'Project', 'Category', 'Overview',
        'Privileged', 'Shell', 'Repository', 'MyIP', 'PostArgs', 'CPUset',
    ];

    /**
     * Container children that may be created when missing. Restricted to the
     * elements docs/XML_SPEC.md documents as standard, so we never invent a
     * vendor-specific node.
     */
    public const CREATABLE_FIELDS = [
        'Name', 'Repository', 'Network', 'Description', 'Icon', 'WebUI',
        'ExtraParams', 'Support', 'Project', 'Category', 'Overview', 'Shell',
    ];

    /** Attributes of a <Config> element, per docs/XML_SPEC.md. */
    public const CONFIG_ATTRIBUTES = [
        'Name', 'Target', 'Default', 'Mode', 'Description', 'Type',
        'Display', 'Required', 'Mask',
    ];

    /**
     * Documented values; anything else is refused rather than invented.
     *
     * Mode is type-dependent in real templates — Path uses rw/ro, Port uses
     * tcp/udp — and Variable/Device entries usually carry none at all, so the
     * empty string is accepted too. Rejecting it would make a template that
     * omits Mode uneditable, and rejecting tcp made Port edits fail on a real
     * server.
     */
    public const MODES = ['rw', 'ro', 'tcp', 'udp', ''];
    public const TYPES = ['Path', 'Port', 'Variable', 'Device', 'Label'];
    public const DISPLAYS = ['always', 'advanced', 'always-hide', 'advanced-hide'];
    public const BOOLEANS = ['true', 'false'];

    /** Mode a new entry gets when the payload does not set one. */
    private const MODE_DEFAULTS = ['Path' => 'rw', 'Port' => 'tcp'];

    private const MAX_TEXT = 2000;
    private const MAX_CONFIGS = 200;

    /**
     * Apply a structured change set and return the new XML.
     *
     * Groups run in a fixed order so a payload is deterministic regardless of
     * the key order the client happened to send: container fields, values,
     * attributes, remove, add, order. Reordering last means every id in
     * `order` still refers to the document the client was looking at.
     *
     * @param array{
     *   container?: array<string,string>,
     *   values?: list<array{id:string,value:string}>,
     *   attributes?: list<array{id:string,attributes:array<string,string>}>,
     *   add?: list<array{attributes:array<string,string>,value?:string}>,
     *   remove?: list<string>,
     *   order?: list<string>
     * } $payload
     */
    public function apply(TemplateDocument $doc, array $payload): string
    {
        $this->applyDocument($doc, $payload);
        return TemplateSerializer::toXmlFormatted($doc);
    }

    /** Mutate the retained DOM without serialising it. */
    public function applyDocument(TemplateDocument $doc, array $payload): void
    {
        $unknown = array_diff(
            array_keys($payload),
            ['container', 'values', 'attributes', 'add', 'remove', 'order']
        );
        if ($unknown !== []) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown field group.', ['groups' => array_values($unknown)]);
        }

        // Resolve every Config id against the unmodified document first: an
        // edit may change Name/Target, which changes the derived id, so ids
        // must be matched before anything is written.
        $nodes = $this->configNodes($doc);

        foreach ($this->listOf($payload, 'container') as $field => $value) {
            $this->setContainerField($doc, (string)$field, (string)$value);
        }

        foreach ($this->listOf($payload, 'values') as $change) {
            $id    = (string)($change['id'] ?? '');
            $value = (string)($change['value'] ?? '');
            $this->assertConfigId($nodes, $id);
            $this->assertText($value, 'value');
            if (!TemplateSerializer::setConfigValue($doc, $id, $value)) {
                throw new TemplateStudioException('INVALID_REQUEST', 'That Config entry could not be located.', ['id' => $id]);
            }
        }

        foreach ($this->listOf($payload, 'attributes') as $change) {
            $id   = (string)($change['id'] ?? '');
            $node = $this->assertConfigId($nodes, $id);
            foreach ((array)($change['attributes'] ?? []) as $attribute => $value) {
                $this->setConfigAttribute($node, (string)$attribute, (string)$value);
            }
        }

        $removed = [];
        foreach ($this->listOf($payload, 'remove') as $id) {
            $node = $this->assertConfigId($nodes, (string)$id);
            $node->parentNode?->removeChild($node);
            $removed[(string)$id] = true;
        }

        $added = [];
        foreach ($this->listOf($payload, 'add') as $new) {
            $added[] = $this->addConfig($doc, (array)($new['attributes'] ?? []), (string)($new['value'] ?? ''));
        }

        if ($this->attachedConfigs($doc) > self::MAX_CONFIGS) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Too many Config entries.', ['limit' => self::MAX_CONFIGS]);
        }

        // `new:<n>` tokens let a browser place a freshly added entry where the
        // user put it (a copy sits below its source, not at the end). Without
        // them the server could only append, so the preview showed a different
        // order from the one on screen. A payload with no order at all (an API
        // client adding one entry) still appends, as before.
        $order = $this->listOf($payload, 'order');
        if ($order !== []) {
            $this->reorder($doc, $order, $nodes, $removed, $added);
        }
    }

    /* ------------------------------------------------------------------ */

    private function listOf(array $payload, string $key): array
    {
        $value = $payload[$key] ?? [];
        if (!is_array($value)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'A field group must be an array.', ['group' => $key]);
        }
        return $value;
    }

    private function setContainerField(TemplateDocument $doc, string $field, string $value): void
    {
        if (!in_array($field, self::CONTAINER_FIELDS, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That template field is not editable.', ['field' => $field]);
        }
        $this->assertText($value, $field);

        $exists = false;
        $root   = $doc->dom()->documentElement;
        foreach ($root?->childNodes ?? [] as $node) {
            if ($node instanceof \DOMElement && $node->nodeName === $field) {
                $exists = true;
                break;
            }
        }
        if (!$exists && !in_array($field, self::CREATABLE_FIELDS, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That field cannot be added to this template.', ['field' => $field]);
        }

        TemplateSerializer::setContainerField($doc, $field, $value);
    }

    /**
     * Map each ConfigEntry id to its DOM element.
     *
     * IDs come from the parser, never recomputed here: the derivation includes
     * the entry's order, and duplicating that rule would silently diverge.
     * configs() yields every <Config> child in document order, so the nth
     * entry belongs to the nth element.
     *
     * Each element is also addressable as `#<n>`, its position in document
     * order. The panel sends these instead of the derived hash: the hash
     * includes Name, Target and order, so renaming or reordering an entry
     * changed every id after it and the next edit referred to an entry that no
     * longer existed. A position is stable for exactly as long as the browser's
     * list matches the document, which is the premise the change set already
     * relies on, and it still addresses nothing but a <Config> child of this
     * document.
     *
     * @return array<string,\DOMElement>
     */
    private function configNodes(TemplateDocument $doc): array
    {
        $elements = $this->configElements($doc);

        $nodes = [];
        foreach ($doc->configs() as $index => $entry) {
            if (isset($elements[$index])) {
                $nodes[$entry->id] = $elements[$index];
                $nodes['#' . $index] = $elements[$index];
            }
        }
        return $nodes;
    }

    /**
     * Every <Config> element currently attached, in document order.
     *
     * Read from the live DOM rather than from TemplateDocument::configs():
     * the model is a parse-time snapshot, so it would be stale once this class
     * has removed or added a node.
     *
     * @return list<\DOMElement>
     */
    private function configElements(TemplateDocument $doc): array
    {
        $elements = [];
        $root = $doc->dom()->documentElement;
        foreach ($root?->childNodes ?? [] as $node) {
            if ($node instanceof \DOMElement && $node->nodeName === 'Config') {
                $elements[] = $node;
            }
        }
        return $elements;
    }

    private function attachedConfigs(TemplateDocument $doc): int
    {
        return count($this->configElements($doc));
    }

    /**
     * Move <Config> elements into a requested order.
     *
     * Listed ids are placed first, in the given order; every other entry keeps
     * its relative position after them. That lets an up/down UI send the full
     * visible order while staying tolerant of an id that was removed in the
     * same payload.
     *
     * Only <Config> elements move. Comments, text nodes, processing
     * instructions and unknown elements are never moved or dropped, so an
     * interleaved comment stays in the document even though its position
     * relative to the reordered entries may change (AGENTS.md rule 6).
     *
     * @param list<mixed> $orderIds
     * @param array<string,\DOMElement> $nodes id => element, from configNodes()
     * @param array<string,true> $removed ids removed earlier in this payload
     * @param list<\DOMElement> $added elements this payload appended, in payload order
     */
    private function reorder(TemplateDocument $doc, array $orderIds, array $nodes, array $removed, array $added = []): void
    {
        $elements = $this->configElements($doc);
        if (count($elements) < 2) {
            return;
        }

        $requested = [];
        foreach ($orderIds as $raw) {
            if (!is_string($raw) || $raw === '') {
                throw new TemplateStudioException('INVALID_REQUEST', 'An order entry must be a Config id.', ['reason' => 'order']);
            }
            if (isset($removed[$raw])) {
                continue; // removed by this same payload: nothing to place
            }
            if (str_starts_with($raw, 'new:')) {
                // An entry added by this same payload has no file id yet; the
                // token addresses it by position in `add`.
                $index = substr($raw, 4);
                if (!ctype_digit($index) || !isset($added[(int)$index])) {
                    throw new TemplateStudioException('INVALID_REQUEST', 'An added-entry reference does not match the payload.', ['id' => $raw]);
                }
                $element = $added[(int)$index];
                if (isset($requested[spl_object_id($element)])) {
                    throw new TemplateStudioException('INVALID_REQUEST', 'An added entry is listed twice in the order.', ['id' => $raw]);
                }
                $requested[spl_object_id($element)] = $element;
                continue;
            }
            if (!isset($nodes[$raw])) {
                throw new TemplateStudioException('NOT_FOUND', 'That Config entry is not part of this template.', ['id' => $raw]);
            }
            if (isset($requested[spl_object_id($nodes[$raw])])) {
                throw new TemplateStudioException('INVALID_REQUEST', 'A Config id is listed twice in the order.', ['id' => $raw]);
            }
            $requested[spl_object_id($nodes[$raw])] = $nodes[$raw];
        }

        // Target sequence: the requested entries, then the rest as they stand.
        $target = array_values($requested);
        $claimed = [];
        foreach ($target as $element) {
            $claimed[spl_object_id($element)] = true;
        }
        foreach ($elements as $element) {
            if (!isset($claimed[spl_object_id($element)])) {
                $target[] = $element;
            }
        }

        // Selection-sort by moving nodes. insertBefore() relocates an element
        // that is already in the tree, so no clone and no data is lost.
        $ref = $elements[0];
        foreach ($target as $element) {
            if ($element === $ref) {
                $ref = $this->nextConfigElement($ref);
                if ($ref === null) {
                    break;
                }
                continue;
            }
            $parent = $ref->parentNode;
            if ($parent === null) {
                break;
            }
            $parent->insertBefore($element, $ref);
        }
    }

    /** Next <Config> element after this one among its siblings, or null. */
    private function nextConfigElement(\DOMElement $element): ?\DOMElement
    {
        for ($node = $element->nextSibling; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof \DOMElement && $node->nodeName === 'Config') {
                return $node;
            }
        }
        return null;
    }

    private function assertConfigId(array $nodes, string $id): \DOMElement
    {
        if (!isset($nodes[$id])) {
            throw new TemplateStudioException('NOT_FOUND', 'That Config entry is not part of this template.', ['id' => $id]);
        }
        return $nodes[$id];
    }

    private function setConfigAttribute(\DOMElement $node, string $attribute, string $value): void
    {
        if (!in_array($attribute, self::CONFIG_ATTRIBUTES, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That Config attribute cannot be changed.', ['attribute' => $attribute]);
        }
        $this->assertText($value, $attribute);

        if ($attribute === 'Mode' && !in_array($value, self::MODES, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Invalid Mode.', ['allowed' => self::MODES]);
        }
        if ($attribute === 'Type' && !in_array($value, self::TYPES, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Invalid Type.', ['allowed' => self::TYPES]);
        }
        if ($attribute === 'Display' && !in_array($value, self::DISPLAYS, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Invalid Display.', ['allowed' => self::DISPLAYS]);
        }
        if (in_array($attribute, ['Required', 'Mask'], true) && !in_array($value, self::BOOLEANS, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Expected true or false.', ['attribute' => $attribute]);
        }
        if ($attribute === 'Name' || $attribute === 'Target') {
            if (trim($value) === '') {
                throw new TemplateStudioException('INVALID_REQUEST', 'Name and Target cannot be empty.', ['attribute' => $attribute]);
            }
        }

        $node->setAttribute($attribute, $value);
    }

    private function addConfig(TemplateDocument $doc, array $attributes, string $value): \DOMElement
    {
        $name = (string)($attributes['Name'] ?? '');
        $target = (string)($attributes['Target'] ?? '');
        $type = (string)($attributes['Type'] ?? '');
        if ($name === '' || $target === '') {
            throw new TemplateStudioException('INVALID_REQUEST', 'A new Config needs a Name and a Target.');
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'A new Config needs a valid Type.', ['allowed' => self::TYPES]);
        }

        foreach ($attributes as $attribute => $_) {
            if (!in_array((string)$attribute, self::CONFIG_ATTRIBUTES, true)) {
                throw new TemplateStudioException('INVALID_REQUEST', 'That Config attribute cannot be set.', ['attribute' => (string)$attribute]);
            }
        }

        $dom  = $doc->dom();
        $root = $dom->documentElement;
        if ($root === null) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The template has no root element.');
        }

        $element = $dom->createElement('Config');
        foreach ($attributes as $attribute => $attributeValue) {
            $this->setConfigAttribute($element, (string)$attribute, (string)$attributeValue);
        }
        // Defaults documented in XML_SPEC so dockerMan's UI behaves. Mode
        // follows the type: rw for a Path, tcp for a Port, none otherwise.
        $modeDefault = self::MODE_DEFAULTS[$type] ?? '';
        foreach (['Mode' => $modeDefault, 'Display' => 'always', 'Required' => 'false', 'Mask' => 'false'] as $attribute => $fallback) {
            if (!$element->hasAttribute($attribute)) {
                $element->setAttribute($attribute, $fallback);
            }
        }
        if ($value !== '') {
            $this->assertText($value, 'value');
            $element->appendChild($dom->createTextNode($value));
        }
        $root->appendChild($element);
        return $element;
    }

    private function assertText(string $value, string $what): void
    {
        if (strlen($value) > self::MAX_TEXT) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That value is too long.', ['field' => $what]);
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That value contains control characters.', ['field' => $what]);
        }
    }
}
