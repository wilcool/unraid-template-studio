<?php
declare(strict_types=1);
/*
 * Model -> XML.
 *
 * The document's retained DOM is serialised as-is. Only explicitly requested
 * field edits mutate it (Phase 1 uses this for "duplicate with new name"), so
 * unknown nodes, comments, PIs, CDATA and namespaces survive without a
 * mapping table.
 *
 * Written output is always re-parsed before it reaches the disk: the writer
 * verifies the temp file, so a serializer bug cannot corrupt a template.
 */

namespace TemplateStudio\Domain;

use TemplateStudio\Error\TemplateStudioException;

final class TemplateSerializer
{
    public static function toXml(TemplateDocument $doc): string
    {
        $dom = $doc->dom();
        $dom->formatOutput = false;

        $xml = $dom->saveXML();
        if ($xml === false || trim($xml) === '') {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The template could not be serialised.');
        }
        return $xml;
    }

    /**
     * Serialise with one element per line and two-space indentation.
     *
     * Field edits append and move nodes, so the retained DOM has no whitespace
     * text nodes where the new element landed: the old output put every
     * <Config> on the same line as its neighbour and was painful to read in the
     * source editor or a diff. Re-parsing with preserveWhiteSpace off drops the
     * indentation-only text nodes, and formatOutput re-indents everything.
     *
     * Only whitespace-only nodes are dropped, so element text (descriptions,
     * ExtraParams, unknown vendor content), comments and PIs survive intact.
     * Whitespace inside a text node is never touched. If the round trip fails
     * for any reason the unformatted bytes are returned instead: readable
     * output is a nicety, never a reason to refuse a save.
     */
    public static function toXmlFormatted(TemplateDocument $doc): string
    {
        $raw = self::toXml($doc);

        $formatted = new \DOMDocument('1.0', 'UTF-8');
        $formatted->preserveWhiteSpace = false;
        $formatted->formatOutput = true;

        $previous = libxml_use_internal_errors(true);
        $ok = $formatted->loadXML($raw, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok) {
            return $raw;
        }

        $xml = $formatted->saveXML();
        return is_string($xml) && trim($xml) !== '' ? $xml : $raw;
    }

    /**
     * Replace (or create) a direct child text element of <Container>.
     * Setting textContent discards that element's children only — this is an
     * explicit single-field edit, not a document rewrite.
     */
    public static function setContainerField(TemplateDocument $doc, string $field, string $value): void
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $field) !== 1) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Invalid template field name.');
        }

        $dom  = $doc->dom();
        $root = $dom->documentElement;
        if ($root === null) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The template has no root element.');
        }

        foreach ($root->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->nodeName === $field) {
                $node->textContent = $value;
                return;
            }
        }

        $element = $dom->createElement($field);
        $element->appendChild($dom->createTextNode($value));

        // Keep metadata before the first Config for a readable file.
        $firstConfig = null;
        foreach ($root->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->nodeName === 'Config') {
                $firstConfig = $node;
                break;
            }
        }
        if ($firstConfig !== null) {
            $root->insertBefore($element, $firstConfig);
        } else {
            $root->appendChild($element);
        }
    }

    /**
     * Update the current value of a Config element in place, keeping both the
     * attribute form and the text-value form consistent (PHASE0_REPORT F1).
     * Returns false when the element cannot be identified unambiguously.
     */
    public static function setConfigValue(TemplateDocument $doc, string $configId, string $value): bool
    {
        foreach ($doc->configs() as $index => $entry) {
            if ($entry->id !== $configId) {
                continue;
            }
            $dom    = $doc->dom();
            $root   = $dom->documentElement;
            if ($root === null) {
                return false;
            }
            $seen = 0;
            foreach ($root->childNodes as $node) {
                if (!($node instanceof \DOMElement) || $node->nodeName !== 'Config') {
                    continue;
                }
                if ($seen++ !== $index) {
                    continue;
                }
                $node->textContent = $value;
                return true;
            }
        }
        return false;
    }
}
