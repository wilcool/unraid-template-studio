<?php
declare(strict_types=1);
/*
 * Parsed template: the retained DOM is the source of truth for writing, the
 * extracted model is the editing view. Both are produced from the same bytes
 * so visual and source modes cannot drift (docs/ARCHITECTURE.md §6).
 *
 * The DOM is intentionally exposed: Phase 2 edits known nodes in place so
 * unknown elements, attributes, comments, CDATA, PIs and namespaces survive.
 */

namespace TemplateStudio\Domain;

final class TemplateDocument
{
    /**
     * @param list<array{code:string,message:string}> $warnings
     * @param list<string> $unknownElements
     */
    public function __construct(
        private readonly \DOMDocument $dom,
        private readonly string $sha256,
        private readonly string $filename,
        private readonly array $warnings = [],
        private readonly array $unknownElements = [],
        private readonly bool $sourceOnly = false,
        private readonly array $container = [],
        private readonly array $configs = [],
        /** @var array<string,int> element name / "Config:<id>" => source line */
        private readonly array $lines = [],
    ) {}

    public function dom(): \DOMDocument
    {
        return $this->dom;
    }

    /**
     * Source line for a finding's field, or null when it cannot be located.
     *
     * `config.<id>` (the field shape the advanced layers use) resolves to that
     * entry's own line. A coarse field (`config.name`, `config.target`) is
     * deliberately NOT mapped: several entries can produce the same code, so
     * any single line would point at the wrong one — the duplicate-name case
     * reported the *first* entry when the duplicate was the second. Those
     * findings keep `null` and the UI shows no line, which is honest.
     */
    public function lineFor(string $field): ?int
    {
        if ($field === '') {
            return null;
        }
        if (str_starts_with($field, 'config.')) {
            $id = substr($field, 7);
            return $this->lines['Config:' . $id] ?? null;
        }
        $key = strtolower($field);
        return $this->lines[$key] ?? null;
    }

    public function revision(): string
    {
        return $this->sha256;
    }

    public function filename(): string
    {
        return $this->filename;
    }

    /** @return list<array{code:string,message:string}> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return list<string> */
    public function unknownElements(): array
    {
        return $this->unknownElements;
    }

    /** True when editing may be lossy; UI must switch to source-only mode. */
    public function isSourceOnly(): bool
    {
        return $this->sourceOnly;
    }

    public function container(): array
    {
        return $this->container;
    }

    /** @return list<ConfigEntry> */
    public function configs(): array
    {
        return $this->configs;
    }

    public function configCount(): int
    {
        return count($this->configs);
    }

    public function toModel(bool $redactSecrets = false): array
    {
        return [
            'schemaVersion' => 1,
            'source'        => [
                'filename' => $this->filename,
                'sha256'   => $this->sha256,
                'mode'     => $this->sourceOnly ? 'source-only' : 'round-trip',
            ],
            'container'     => $this->container,
            'configs'       => array_map(
                static fn(ConfigEntry $c): array => $c->toArray($redactSecrets),
                $this->configs
            ),
            'extensions'    => [
                'preservationRequired' => true,
                'unknownElements'      => $this->unknownElements,
                'warnings'             => $this->warnings,
            ],
        ];
    }
}
