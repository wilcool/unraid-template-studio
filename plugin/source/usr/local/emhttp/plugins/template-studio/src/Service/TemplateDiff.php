<?php
declare(strict_types=1);

namespace TemplateStudio\Service;

use TemplateStudio\Domain\TemplateDocument;
use TemplateStudio\Domain\TemplateSerializer;

/** Read-only, bounded line diff for two parsed template snapshots. */
final class TemplateDiff
{
    private const MAX_LCS_CELLS = 500000;
    private const MAX_OUTPUT_LINES = 600;

    /**
     * @return array{lines:list<array{type:string,text:string}>,added:int,removed:int,truncated:bool,redacted:bool}
     */
    public function compare(TemplateDocument $before, TemplateDocument $after): array
    {
        // A mask may have changed between versions. If either snapshot has a
        // masked entry, hide Config defaults and text values in both snapshots
        // so toggling Mask or renaming/reordering a field cannot reveal one.
        $redacted = $this->hasMaskedConfig($before) || $this->hasMaskedConfig($after);
        $oldLines = $this->lines($before, $redacted);
        $newLines = $this->lines($after, $redacted);
        $n = count($oldLines);
        $m = count($newLines);

        $emit = [];
        $counts = ['added' => 0, 'removed' => 0];
        $truncated = false;
        $append = static function (string $type, string $line) use (&$emit, &$counts, &$truncated): void {
            if ($type === 'added') {
                $counts['added']++;
            } elseif ($type === 'removed') {
                $counts['removed']++;
            }
            if (count($emit) < self::MAX_OUTPUT_LINES) {
                $emit[] = ['type' => $type, 'text' => $line];
            } else {
                $truncated = true;
            }
        };

        if ($n * $m <= self::MAX_LCS_CELLS) {
            $matches = self::lcsMatches($oldLines, 0, $n, $newLines, 0, $m);
            $oldAt = 0;
            $newAt = 0;
            foreach ($matches as [$oldMatch, $newMatch]) {
                while ($oldAt < $oldMatch) {
                    $append('removed', $oldLines[$oldAt++]);
                }
                while ($newAt < $newMatch) {
                    $append('added', $newLines[$newAt++]);
                }
                $append('same', $oldLines[$oldMatch]);
                $oldAt = $oldMatch + 1;
                $newAt = $newMatch + 1;
            }
            while ($oldAt < $n) {
                $append('removed', $oldLines[$oldAt++]);
            }
            while ($newAt < $m) {
                $append('added', $newLines[$newAt++]);
            }
        } else {
            // For very large documents, preserve equal outer context and show
            // the changed middle as removals/additions instead of allocating a
            // quadratic LCS table or spending unbounded CPU.
            $prefix = 0;
            while ($prefix < $n && $prefix < $m && $oldLines[$prefix] === $newLines[$prefix]) {
                $prefix++;
            }
            $suffix = 0;
            while ($suffix < $n - $prefix && $suffix < $m - $prefix
                && $oldLines[$n - 1 - $suffix] === $newLines[$m - 1 - $suffix]) {
                $suffix++;
            }
            for ($i = 0; $i < $prefix; $i++) {
                $append('same', $oldLines[$i]);
            }
            for ($i = $prefix; $i < $n - $suffix; $i++) {
                $append('removed', $oldLines[$i]);
            }
            for ($i = $prefix; $i < $m - $suffix; $i++) {
                $append('added', $newLines[$i]);
            }
            for ($i = $suffix; $i > 0; $i--) {
                $append('same', $oldLines[$n - $i]);
            }
        }

        return [
            'lines' => $emit,
            'added' => $counts['added'],
            'removed' => $counts['removed'],
            'truncated' => $truncated,
            'redacted' => $redacted,
        ];
    }

    private function hasMaskedConfig(TemplateDocument $doc): bool
    {
        foreach ($doc->configs() as $config) {
            if ($config->mask) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private function lines(TemplateDocument $doc, bool $redact): array
    {
        if ($redact) {
            $root = $doc->dom()->documentElement;
            foreach ($root?->childNodes ?? [] as $node) {
                if (!$node instanceof \DOMElement || $node->nodeName !== 'Config') {
                    continue;
                }
                if ($node->hasAttribute('Default')) {
                    $node->setAttribute('Default', '[REDACTED]');
                }
                $this->redactTextNodes($node);
            }
        }

        $xml = trim(TemplateSerializer::toXmlFormatted($doc));
        return $xml === '' ? [] : explode("\n", str_replace("\r\n", "\n", $xml));
    }

    private function redactTextNodes(\DOMNode $node): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText || $child instanceof \DOMCdataSection) {
                if (trim($child->nodeValue ?? '') !== '') {
                    $child->nodeValue = '[REDACTED]';
                }
            } else {
                $this->redactTextNodes($child);
            }
        }
    }

    /**
     * Hirschberg LCS: linear memory, and called only when the cell budget is
     * bounded. Matches are pairs of source line indexes.
     * @return list<array{int,int}>
     */
    private static function lcsMatches(array $a, int $a0, int $a1, array $b, int $b0, int $b1): array
    {
        $n = $a1 - $a0;
        $m = $b1 - $b0;
        if ($n === 0 || $m === 0) {
            return [];
        }
        if ($n === 1) {
            for ($j = $b0; $j < $b1; $j++) {
                if ($a[$a0] === $b[$j]) {
                    return [[$a0, $j]];
                }
            }
            return [];
        }

        $amid = $a0 + intdiv($n, 2);
        $left = self::lcsLengths($a, $a0, $amid, $b, $b0, $b1, false, false);
        $right = self::lcsLengths($a, $amid, $a1, $b, $b0, $b1, true, true);
        $split = 0;
        $best = -1;
        for ($j = 0; $j <= $m; $j++) {
            $score = $left[$j] + $right[$m - $j];
            if ($score > $best) {
                $best = $score;
                $split = $j;
            }
        }
        $bmid = $b0 + $split;
        return array_merge(
            self::lcsMatches($a, $a0, $amid, $b, $b0, $bmid),
            self::lcsMatches($a, $amid, $a1, $b, $bmid, $b1)
        );
    }

    /** @return list<int> */
    private static function lcsLengths(array $a, int $a0, int $a1, array $b, int $b0, int $b1, bool $reverseA, bool $reverseB): array
    {
        $m = $b1 - $b0;
        $previous = array_fill(0, $m + 1, 0);
        for ($i = 0, $n = $a1 - $a0; $i < $n; $i++) {
            $current = array_fill(0, $m + 1, 0);
            $av = $a[$reverseA ? $a1 - 1 - $i : $a0 + $i];
            for ($j = 0; $j < $m; $j++) {
                $bv = $b[$reverseB ? $b1 - 1 - $j : $b0 + $j];
                $current[$j + 1] = $av === $bv
                    ? $previous[$j] + 1
                    : max($previous[$j + 1], $current[$j]);
            }
            $previous = $current;
        }
        return $previous;
    }
}
