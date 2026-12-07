<?php
declare(strict_types=1);
/*
 * Template catalog: the only place that maps a browser-supplied ID to a file.
 * IDs are derived from (origin, filename), never sent as paths, and never
 * expose the filesystem layout.
 *
 * Two roots are listed. Same filename in both roots is legal; the user entry
 * wins and the system entry is reported as shadowed (ARCHITECTURE §3.3).
 *
 * There is no catalog.json cache: a directory of a few dozen small files is
 * cheap to scan, and a stale cache on a flash device is a correctness risk.
 */

namespace TemplateStudio\Catalog;

use TemplateStudio\Config;
use TemplateStudio\Domain\TemplateDocument;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;

final class TemplateCatalog
{
    /** @var list<array>|null */
    private ?array $rows = null;

    public function __construct(
        private readonly FilesystemAdapter $fs,
        private readonly TemplateParser $parser,
    ) {}

    public static function idFor(string $origin, string $filename): string
    {
        $prefix = $origin === Config::ORIGIN_USER ? 'u-' : 's-';
        return $prefix . substr(hash('sha256', strtolower($filename)), 0, 12);
    }

    /**
     * Filter values the list accepts (FR-002).
     *
     * `attention` is the composite the dashboard already counts: anything not
     * `ok`. `warning` is separate because a template can parse cleanly and
     * still carry parser warnings, which is a different thing to chase.
     */
    public const FILTER_STATUSES = ['ok', 'attention', 'warning', 'invalid', 'empty', 'too-large', 'unreadable'];

    /**
     * @param string|null $search case-insensitive substring over filename,
     *        name, repository and category
     * @param array{status?:string,origin?:string} $filters
     * @return list<array>
     */
    public function list(?string $search = null, array $filters = []): array
    {
        $rows = $this->all();

        $status = (string)($filters['status'] ?? '');
        if ($status !== '' && in_array($status, self::FILTER_STATUSES, true)) {
            $rows = array_values(array_filter($rows, static function (array $row) use ($status): bool {
                return match ($status) {
                    'attention' => $row['validationStatus'] !== 'ok',
                    'warning'   => (int)$row['warningCount'] > 0,
                    default     => $row['validationStatus'] === $status,
                };
            }));
        }

        $origin = (string)($filters['origin'] ?? '');
        if (in_array($origin, [Config::ORIGIN_USER, Config::ORIGIN_SYSTEM], true)) {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $row): bool => $row['origin'] === $origin
            ));
        }

        if ($search === null || trim($search) === '') {
            return $rows;
        }
        $needle = trim($search);
        return array_values(array_filter($rows, static function (array $row) use ($needle): bool {
            foreach (['filename', 'name', 'repository', 'category'] as $field) {
                if (stripos((string)($row[$field] ?? ''), $needle) !== false) {
                    return true;
                }
            }
            return false;
        }));
    }

    /** @return list<array> */
    public function all(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $rows = [];
        foreach ([Config::ORIGIN_USER, Config::ORIGIN_SYSTEM] as $origin) {
            foreach ($this->fs->scan($origin) as $file) {
                if (!PathPolicy::isSafeFilename($file['filename'])) {
                    continue;
                }
                $rows[] = $this->buildRow($origin, $file);
            }
        }

        // Report shadowing: the system template is listed but not the one the
        // native UI will use for that filename.
        $byName = [];
        foreach ($rows as $index => $row) {
            $byName[strtolower($row['filename'])][] = $index;
        }
        foreach ($byName as $indexes) {
            if (count($indexes) > 1) {
                foreach ($indexes as $index) {
                    if ($rows[$index]['origin'] === Config::ORIGIN_SYSTEM) {
                        $rows[$index]['shadowed'] = true;
                    }
                }
            }
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['origin'] !== $b['origin']) {
                return $a['origin'] === Config::ORIGIN_USER ? -1 : 1;
            }
            return strcasecmp($a['filename'], $b['filename']);
        });

        return $this->rows = $rows;
    }

    /** Drop the in-request cache after a mutation. */
    public function refresh(): void
    {
        $this->rows = null;
    }

    /** @return array */
    public function get(string $id): array
    {
        foreach ($this->all() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        throw TemplateStudioException::notFound('The template');
    }

    /**
     * Does this ID currently resolve to a file?
     *
     * Used by restore(): a deleted template has no row, but its backups are
     * still on flash and it must remain recoverable.
     */
    public function has(string $id): bool
    {
        if (!PathPolicy::isSafeId($id)) {
            return false;
        }
        foreach ($this->all() as $row) {
            if ($row['id'] === $id) {
                return true;
            }
        }
        return false;
    }

    /** User entry wins for a filename; used by create/duplicate checks. */
    public function findByFilename(string $filename): ?array
    {
        foreach ($this->all() as $row) {
            if (strcasecmp($row['filename'], $filename) === 0 && $row['origin'] === Config::ORIGIN_USER) {
                return $row;
            }
        }
        foreach ($this->all() as $row) {
            if (strcasecmp($row['filename'], $filename) === 0) {
                return $row;
            }
        }
        return null;
    }

    /** Raw bytes of one template, without parsing (byte-exact export / recovery). */
    public function raw(string $id): array
    {
        $row = $this->get($id);
        return $this->fs->read($row['origin'], $row['filename']);
    }

    public function document(string $id): TemplateDocument
    {
        return $this->parse($this->raw($id), $this->get($id));
    }

    /**
     * Open a template for editing without failing on malformed XML.
     *
     * A template that does not parse is exactly the one a user needs to repair,
     * so the editor must still show its bytes. Only parse failures are
     * tolerated here; unreadable or oversized files still surface as errors.
     *
     * @return array{document:?TemplateDocument, raw:array, error:?TemplateStudioException}
     */
    public function open(string $id): array
    {
        $row = $this->get($id);
        $raw = $this->fs->read($row['origin'], $row['filename']);
        try {
            return ['document' => $this->parse($raw, $row), 'raw' => $raw, 'error' => null];
        } catch (TemplateStudioException $e) {
            if ($e->errorCode !== 'VALIDATION_FAILED') {
                throw $e;
            }
            return ['document' => null, 'raw' => $raw, 'error' => $e];
        }
    }

    private function parse(array $raw, array $row): TemplateDocument
    {
        return $this->parser->parseString((string)$raw['bytes'], (string)$row['filename']);
    }

    private function buildRow(string $origin, array $file): array
    {
        // The list shows a display name derived from the filename, dropping
        // Unraid's "my-" convention and the .xml suffix, so my-mi-gpt-copy.xml
        // reads "mi-gpt-copy". This is what a duplicate produces, and it keeps
        // the list readable even when a stale <Name> is left in the file.
        $fileStem = preg_replace('/\.xml$/i', '', $file['filename']) ?? '';
        $displayName = preg_replace('/^my-/i', '', $fileStem) ?? $fileStem;

        $row = [
            'id'               => self::idFor($origin, $file['filename']),
            'origin'           => $origin,
            'filename'         => $file['filename'],
            'name'             => $fileStem,
            'displayName'      => $displayName,
            'repository'       => '',
            'category'         => '',
            'network'          => '',
            'modifiedAt'       => $file['mtime'] > 0 ? gmdate('c', $file['mtime']) : '',
            'size'             => $file['size'],
            'revision'         => $file['revision'],
            'configCount'      => 0,
            'validationStatus' => 'ok',
            'warningCount'     => 0,
            'sourceOnly'       => false,
            'writable'         => $this->fs->isWritableOrigin($origin),
            'shadowed'         => false,
        ];

        try {
            $read = $this->fs->read($origin, $file['filename']);
            $row['revision'] = $read['revision'];
            $doc = $this->parser->parseString($read['bytes'], $file['filename']);
            $container = $doc->container();

            $row['name']        = $container['name'] !== '' ? (string)$container['name'] : $row['name'];
            $row['repository']  = (string)$container['repository'];
            $row['category']    = (string)$container['category'];
            $row['network']     = (string)$container['network'];
            $row['configCount'] = $doc->configCount();
            $row['warningCount'] = count($doc->warnings());
            $row['sourceOnly']  = $doc->isSourceOnly();
        } catch (TemplateStudioException $e) {
            $row['validationStatus'] = match ($e->errorCode) {
                'VALIDATION_FAILED' => ($e->details['reason'] ?? '') === 'empty' ? 'empty' : 'invalid',
                'INVALID_REQUEST'   => 'too-large',
                default             => 'unreadable',
            };
            $row['warningCount'] = 1;
        }

        return $row;
    }
}
