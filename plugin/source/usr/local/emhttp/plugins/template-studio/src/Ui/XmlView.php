<?php
declare(strict_types=1);
/*
 * The one way this plugin displays XML text.
 *
 * Three places show XML — the source editor, the preview dialog and the diff
 * dialog — and each used to be its own little arrangement of a gutter and a
 * <pre>. They drifted: the editor scrolled its painted copy with a transform
 * (so a long line ran out from under the right edge and could not be read),
 * the previews scrolled the box instead, and the diff had a third set of
 * paddings. This class emits one structure for all of them.
 *
 * The structure is always the same three boxes:
 *
 *   .ts-xmlbox            the frame (border, radius, height cap, max width)
 *     .ts-xmlbox-scroll   the only thing that scrolls, horizontally and
 *                         vertically, so a long line is reachable by scrolling
 *                         rather than clipped
 *       .ts-xmlbox-gutter line numbers, `position: sticky; left: 0`
 *       .ts-xmlbox-code   a <pre> that is as wide as its longest line
 *
 * Nothing here parses XML: callers pass text, and every byte of it is escaped
 * before it becomes HTML (SECURITY.md §5 — a template's contents are
 * untrusted). Highlighting, when asked for, runs on the escaped text and only
 * wraps spans around tokens, so a document containing markup cannot inject
 * elements.
 */

namespace TemplateStudio\Ui;

final class XmlView
{
    /**
     * A read-only block of XML with a line-number gutter.
     *
     * @param string $text       the XML to show; escaped here
     * @param bool   $numbering  false for a single-line block (a config card's
     *                           value), where a gutter would be noise
     * @param string $className  extra classes for the frame
     * @param int    $highlight  1-based line to mark, 0 for none
     */
    public static function block(string $text, string $className = '', bool $numbering = true, int $highlight = 0): string
    {
        $classes = trim('ts-xmlbox ' . $className);
        if (!$numbering) {
            return '<div class="' . esc_attr($classes) . '">'
                . '<div class="ts-xmlbox-scroll">'
                . '<pre class="ts-xmlbox-code">' . esc_xml($text) . '</pre>'
                . '</div></div>';
        }

        // A trailing newline is not an extra line of content; counting it would
        // number one line that does not exist and push every other number down
        // by one when a preview is repainted.
        $lines = explode("\n", $text);
        if (count($lines) > 1 && end($lines) === '') {
            array_pop($lines);
        }

        $numbers = '';
        $code    = '';
        foreach ($lines as $i => $line) {
            $n = $i + 1;
            $numbers .= $n . "\n";
            $isTarget = $highlight === $n;
            $code .= '<span class="ts-xmlbox-line' . ($isTarget ? ' is-target' : '') . '" data-line="' . $n . '">'
                . ($line === '' ? '&nbsp;' : esc_xml($line))
                . "</span>\n";
        }

        return '<div class="' . esc_attr($classes) . '" data-xmlbox>'
            . '<div class="ts-xmlbox-scroll">'
            . '<div class="ts-xmlbox-rows">'
            . '<div class="ts-xmlbox-gutter" aria-hidden="true" data-xmlbox-gutter>' . $numbers . '</div>'
            . '<pre class="ts-xmlbox-code" data-xmlbox-code>' . $code . '</pre>'
            . '</div></div></div>';
    }

    /**
     * The editable source box: a gutter, a painted copy and a real <textarea>.
     *
     * The textarea stays the control (caret, selection, undo, form submission,
     * screen readers); the painted copy behind it only supplies colours and
     * numbers, and is kept in step by the script. Both live inside one scroll
     * box, so a long line is reachable by scrolling the same way it is in a
     * read-only block — that is the whole reason this moved out of the editor's
     * own markup.
     *
     * Without JavaScript the textarea's own glyphs are visible and the painted
     * copy is empty, which degrades to the plain editor this replaced.
     */
    public static function editor(string $name, string $value, string $id, string $classes, int $rows, string $extraAttributes, bool $readonly): string
    {
        $textarea = '<textarea id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"'
            . ' class="ts-textarea ts-mono ts-code-input" spellcheck="false" rows="' . $rows . '"'
            . ($readonly ? ' readonly' : '') . $extraAttributes . '>'
            . esc_xml($value) . '</textarea>';

        return '<div class="' . esc_attr(trim('ts-code ' . $classes)) . '" data-code-editor>'
            . '<div class="ts-xmlbox-scroll">'
            . '<div class="ts-code-gutter" aria-hidden="true" data-code-gutter>'
            . self::gutterNumbers($value) . '</div>'
            . '<div class="ts-code-main">'
            . '<pre class="ts-code-highlight ts-mono" aria-hidden="true" data-code-highlight></pre>'
            . $textarea
            . '</div></div></div>';
    }

    /** `1\n2\n3\n…` for a textarea's current line count. */
    public static function gutterNumbers(string $text): string
    {
        $count = substr_count($text, "\n") + 1;
        $out = '';
        for ($i = 1; $i <= $count; $i++) {
            $out .= $i . "\n";
        }
        return $out;
    }
}

/** Escape for HTML text content, including quotes. */
function esc_xml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Escape for an attribute value. */
function esc_attr(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
