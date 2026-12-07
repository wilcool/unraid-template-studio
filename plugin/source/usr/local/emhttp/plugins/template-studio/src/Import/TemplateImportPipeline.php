<?php
declare(strict_types=1);
/*
 * The one place a template enters the local template folder.
 *
 * Every source — ZIP archive, cloned Git repository, a single .xml file, a
 * Compose file — produces a list of candidates, and from that point on they all
 * take exactly this path:
 *
 *   candidates ──> classify (validation + duplicate check)
 *                       │
 *                       ├── new        → importable
 *                       ├── identical  → skipped by default
 *                       ├── conflict   → needs Skip / Replace / Compare
 *                       └── invalid, duplicate, unsafe, oversized, unreadable
 *                                      → refused, with the reason
 *
 *                       ──> decisions ──> atomic write (backup on replace)
 *                                              │
 *                                              ▼
 *                                        import result
 *
 * Why one class rather than one per source: the classification rule ("the same
 * name with different content must not be overwritten silently") and the write
 * rule ("validate, back up, write temp, verify, rename") are the storage
 * contract. A second implementation for Git or for ZIP would drift from the
 * first, and the drift would be silent — which is exactly the failure the
 * contract exists to prevent. Sources therefore only differ in how they produce
 * candidates and how their *bytes* are read; everything after that is here.
 *
 * Nothing in this class parses XML itself: the parser and the validator are the
 * same instances the editor uses, so "valid" means one thing across the plugin.
 */

namespace TemplateStudio\Import;

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;
use TemplateStudio\Service\AuditLog;

final class TemplateImportPipeline
{
    /** Import verdicts. Constants so the UI, the router and the tests share one spelling. */
    public const NEW        = 'new';
    public const IDENTICAL  = 'identical';
    public const CONFLICT   = 'conflict';
    public const INVALID    = 'invalid';
    public const DUPLICATE  = 'duplicate';
    public const UNSAFE     = 'unsafe';
    public const OVERSIZED  = 'oversized';
    public const UNREADABLE = 'unreadable';

    /** Decisions a caller may take on one candidate. */
    public const ACTION_SKIP    = 'skip';
    public const ACTION_IMPORT  = 'import';
    public const ACTION_REPLACE = 'replace';

    /** Bounds, matching the archive caps so no source can exceed them. */
    public const MAX_CANDIDATES = ZipCodec::MAX_ENTRIES;

    public function __construct(
        private readonly FilesystemAdapter $fs,
        private readonly TemplateCatalog $catalog,
        private readonly TemplateParser $parser,
        private readonly TemplateValidator $validator,
        private readonly BackupManager $backup,
        private readonly AuditLog $log,
    ) {}

    /* ---------- classify ---------- */

    /**
     * Turn raw candidates into an import plan.
     *
     * A candidate is `{ name, bytes, origin }` where `name` is the filename the
     * file would land as and `origin` is a short description of where it came
     * from (`archive`, `git`, `upload`). Bytes are carried so the caller does
     * not have to re-read a source after the user has chosen: for a Git import
     * that would mean keeping the clone alive across a second request, which is
     * the one thing the design forbids.
     *
     * @param list<array{name:string,bytes:string,origin?:string}> $candidates
     * @return array{entries:list<array<string,mixed>>,summary:array<string,int>}
     */
    public function analyse(array $candidates): array
    {
        if (count($candidates) > self::MAX_CANDIDATES) {
            throw new TemplateStudioException(
                'ARCHIVE_TOO_MANY_ENTRIES',
                'An import can carry at most ' . self::MAX_CANDIDATES . ' templates.',
                ['reason' => 'entries', 'limit' => self::MAX_CANDIDATES]
            );
        }

        // Two passes, because a basename collision can only be seen once every
        // candidate is known: the second entry is what makes the first one
        // unimportable. Deciding in one pass means retracting a verdict already
        // recorded, which is how "the first is New so import it, the second is
        // Duplicate" happens — the silent drop a flat folder cannot allow.
        $nameCounts = [];
        foreach ($candidates as $candidate) {
            $key = strtolower((string)$candidate['name']);
            $nameCounts[$key] = ($nameCounts[$key] ?? 0) + 1;
        }

        $entries = [];
        foreach ($candidates as $candidate) {
            $entries[] = $this->classifyOne($candidate, $nameCounts);
        }

        $summary = [
            self::NEW => 0, self::IDENTICAL => 0, self::CONFLICT => 0, self::INVALID => 0,
            self::DUPLICATE => 0, self::UNSAFE => 0, self::OVERSIZED => 0, self::UNREADABLE => 0,
        ];
        foreach ($entries as $entry) {
            $summary[$entry['class']] = ($summary[$entry['class']] ?? 0) + 1;
        }

        // Bytes are heavy and only the write path needs them. The response the
        // UI receives is derived from the same plan, minus the payload.
        return ['entries' => $entries, 'summary' => $summary];
    }

    /**
     * Decide one candidate's class.
     *
     * @param array{name:string,bytes:string,origin?:string} $candidate
     * @param array<string,int> $nameCounts
     * @return array<string,mixed>
     */
    private function classifyOne(array $candidate, array $nameCounts): array
    {
        $name  = (string)$candidate['name'];
        $bytes = (string)$candidate['bytes'];
        $key   = strtolower($name);

        $out = [
            'name'          => $name,
            'origin'        => (string)($candidate['origin'] ?? 'import'),
            'size'          => strlen($bytes),
            'class'         => self::INVALID,
            'reason'        => '',
            'templateName'  => '',
            'localName'     => '',
            'localSize'     => 0,
            'localModified' => 0,
            'action'        => self::ACTION_SKIP,
            'bytes'         => null,
        ];

        // The name is what will be written, so it must satisfy the same rule a
        // normal save does — before the parser sees the bytes.
        if (!PathPolicy::isSafeFilename($name)) {
            $out['class']  = self::UNSAFE;
            $out['reason'] = 'The filename cannot be used for a template.';
            return $out;
        }
        if (($nameCounts[$key] ?? 0) > 1) {
            $out['class']  = self::DUPLICATE;
            $out['reason'] = 'Another file in this import is also named "' . $name . '".';
            return $out;
        }
        if ($bytes === '') {
            $out['class']  = self::UNREADABLE;
            $out['reason'] = 'The file is empty.';
            return $out;
        }
        if (strlen($bytes) > Config::MAX_TEMPLATE_BYTES) {
            $out['class']  = self::OVERSIZED;
            $out['reason'] = 'Larger than ' . ZipCodec::describe(Config::MAX_TEMPLATE_BYTES) . '.';
            return $out;
        }

        // Parse and validate with the shared instances: a template that the
        // editor would refuse must not arrive through an import instead.
        try {
            $doc = $this->parser->parseString($bytes, $name);
        } catch (TemplateStudioException $e) {
            $out['class']  = self::INVALID;
            $out['reason'] = $e->getMessage();
            return $out;
        }

        $container = $doc->container();
        $templateName = trim((string)($container['name'] ?? ''));
        if ($templateName === '') {
            $out['class']  = self::INVALID;
            $out['reason'] = 'The file has no <Name> element, so it is not a template.';
            return $out;
        }
        $out['templateName'] = $templateName;

        $validation = $this->validator->validate($doc, TemplateValidator::PROFILE_COMPATIBILITY);
        if (!$validation['valid']) {
            $out['class']  = self::INVALID;
            $out['reason'] = (string)($validation['errors'][0]['message'] ?? 'The template is not valid.');
            return $out;
        }

        // Classify against the local folder by CONTENT, never by size or mtime:
        // an identical file is identical whatever its timestamps say. The bytes
        // are attached before this point because a Conflict is also importable
        // (as Replace), and Replace needs the incoming bytes to overwrite with.
        $out['bytes'] = $bytes;
        $hash = hash('sha256', $bytes);

        if ($this->fs->exists(Config::ORIGIN_USER, $name)) {
            try {
                $local = $this->fs->read(Config::ORIGIN_USER, $name);
            } catch (TemplateStudioException) {
                $local = null;
            }
            if ($local !== null && hash_equals($local['revision'], $hash)) {
                $out['class']  = self::IDENTICAL;
                $out['reason'] = 'A local template with this name already holds identical content.';
                // Nothing to write, so nothing is carried: an Identical entry
                // must not be a vehicle for bytes that will never be used.
                $out['bytes'] = null;
            } else {
                $out['class']  = self::CONFLICT;
                $out['reason'] = 'A local template with this name exists and differs.';
                if ($local !== null) {
                    $out['localSize']     = $local['size'];
                    $out['localModified'] = $local['mtime'];
                    $out['localName']     = $this->localDisplayName($local['bytes']);
                }
            }
            return $out;
        }

        $out['class']  = self::NEW;
        $out['action'] = self::ACTION_IMPORT; // only New defaults to importing
        return $out;
    }

    /**
     * The plan without the byte payload, for a JSON response.
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    public static function publicEntries(array $entries): array
    {
        return array_map(static function (array $entry): array {
            unset($entry['bytes']);
            return $entry;
        }, $entries);
    }

    /* ---------- execute ---------- */

    /**
     * Apply per-entry decisions and write the accepted templates.
     *
     * The plan is rebuilt from the same bytes rather than trusted from the
     * client: a decision names an entry, and re-deriving its class means a
     * decision can never be applied to a different file than the one that was
     * previewed. It also means a template that changed on disk between preview
     * and write is classified against the *current* folder.
     *
     * @param list<array{name:string,bytes:string,origin?:string}> $candidates
     * @param list<array{name:string,action:string}>               $decisions
     * @return array{results:list<array<string,mixed>>,summary:array<string,int>}
     */
    public function execute(array $candidates, array $decisions): array
    {
        if ($decisions === []) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Choose at least one template to import.', ['reason' => 'decisions']);
        }
        if (count($decisions) > self::MAX_CANDIDATES) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Too many decisions.', ['reason' => 'decisions']);
        }

        $plan = $this->analyse($candidates);
        $byName = [];
        foreach ($plan['entries'] as $entry) {
            $byName[strtolower((string)$entry['name'])] = $entry;
        }

        $results  = [];
        $imported = 0;
        $replaced = 0;
        $skipped  = 0;

        foreach ($decisions as $decision) {
            $name   = (string)$decision['name'];
            $action = (string)$decision['action'];
            $entry  = $byName[strtolower($name)] ?? null;

            if ($entry === null) {
                // Not "skip": a decision about an entry that is not in the
                // import means preview and write disagree, and guessing which
                // one is right is how the wrong file gets written.
                throw new TemplateStudioException(
                    'INVALID_REQUEST',
                    'The import does not contain "' . $name . '".',
                    ['reason' => 'decision-name']
                );
            }

            if ($action === self::ACTION_SKIP) {
                $skipped++;
                $results[] = ['name' => $entry['name'], 'ok' => true, 'action' => self::ACTION_SKIP, 'filename' => $entry['name'], 'backup' => null];
                continue;
            }

            if ($action !== self::ACTION_IMPORT && $action !== self::ACTION_REPLACE) {
                throw new TemplateStudioException('INVALID_REQUEST', 'Unknown import action.', ['reason' => 'decision-action']);
            }

            // The class decides what is allowed. A permitted-looking action on
            // the wrong class is refused, never quietly downgraded: "import" on
            // a conflict would be a silent overwrite.
            $allowed = match ($entry['class']) {
                self::NEW      => $action === self::ACTION_IMPORT,
                self::CONFLICT => $action === self::ACTION_REPLACE,
                default        => false,
            };
            if (!$allowed) {
                $results[] = [
                    'name'     => $entry['name'],
                    'ok'       => false,
                    'action'   => $action,
                    'code'     => 'IMPORT_ACTION_NOT_ALLOWED',
                    'message'  => 'This entry is "' . $entry['class'] . '", which does not accept "' . $action . '".',
                    'filename' => $entry['name'],
                    'backup'   => null,
                ];
                continue;
            }

            try {
                $bytes = $entry['bytes'];
                if (!is_string($bytes) || $bytes === '') {
                    throw new TemplateStudioException('VALIDATION_FAILED', 'The template could not be read from its source.');
                }

                // Re-validate at write time. The bytes were validated during
                // analyse, but the write is the moment that matters.
                $doc = $this->parser->parseString($bytes, (string)$entry['name']);
                $validation = $this->validator->validate($doc, TemplateValidator::PROFILE_COMPATIBILITY);
                if (!$validation['valid']) {
                    throw TemplateStudioException::validation('The template is not valid.', $validation);
                }

                $backupName = null;
                if ($action === self::ACTION_REPLACE) {
                    $snapshot = $this->backup->create(
                        TemplateCatalog::idFor(Config::ORIGIN_USER, (string)$entry['name']),
                        (string)$entry['name'],
                        (string)$this->fs->read(Config::ORIGIN_USER, (string)$entry['name'])['bytes']
                    );
                    $backupName = (string)($snapshot['name'] ?? '');
                }

                // Byte-exact write: no reserialisation. That is what makes
                // "export then import produces an identical file" true, and it
                // is also why the verify callback compares hashes rather than
                // re-parsing — parsing would not prove the bytes matched.
                $expected = hash('sha256', $bytes);
                $revision = $this->fs->writeAtomic(
                    Config::ORIGIN_USER,
                    (string)$entry['name'],
                    $bytes,
                    static function (string $tmp) use ($expected): bool {
                        $written = @file_get_contents($tmp);
                        return $written !== false && hash_equals(hash('sha256', $written), $expected);
                    }
                );

                if ($action === self::ACTION_IMPORT) {
                    $imported++;
                } else {
                    $replaced++;
                }

                $results[] = [
                    'name'     => $entry['name'],
                    'ok'       => true,
                    'action'   => $action,
                    'filename' => $entry['name'],
                    'revision' => $revision,
                    'backup'   => $backupName,
                ];
            } catch (TemplateStudioException $e) {
                $results[] = [
                    'name'     => $entry['name'],
                    'ok'       => false,
                    'action'   => $action,
                    'code'     => $e->errorCode,
                    'message'  => $e->getMessage(),
                    'filename' => $entry['name'],
                    'backup'   => null,
                ];
            } catch (\Throwable) {
                $results[] = [
                    'name'     => $entry['name'],
                    'ok'       => false,
                    'action'   => $action,
                    'code'     => 'INTERNAL_ERROR',
                    'message'  => 'The template could not be imported.',
                    'filename' => $entry['name'],
                    'backup'   => null,
                ];
            }
        }

        $this->catalog->refresh();

        if ($imported + $replaced > 0) {
            $this->log->record('template-import', [
                'count' => $imported + $replaced,
                'files' => implode(', ', array_slice(array_column($results, 'filename'), 0, 20)),
                'scope' => (string)($candidates[0]['origin'] ?? 'import'),
            ]);
        }

        return [
            'results' => $results,
            'summary' => ['imported' => $imported, 'replaced' => $replaced, 'skipped' => $skipped],
        ];
    }

    /* ---------- export ---------- */

    /**
     * Pack selected catalog rows into a plain ZIP of XML files.
     *
     * The revision each row showed is passed back and checked here, so an
     * export cannot silently ship a file that changed between render and click.
     * Same conflict code the editor uses: one concept, not two.
     *
     * @param list<array{id:string,revision:string}> $items
     * @return array{path:string,filename:string,count:int,bytes:int}
     */
    public function export(array $items): array
    {
        if ($items === []) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Select at least one template to export.', ['reason' => 'items']);
        }
        if (count($items) > ZipCodec::MAX_ENTRIES) {
            throw new TemplateStudioException(
                'ARCHIVE_TOO_MANY_ENTRIES',
                'One archive can hold at most ' . ZipCodec::MAX_ENTRIES . ' templates.',
                ['reason' => 'entries', 'limit' => ZipCodec::MAX_ENTRIES]
            );
        }

        $files = [];
        foreach ($items as $item) {
            $entry = $this->catalog->get($item['id']);
            if (!$this->fs->isWritableOrigin($entry['origin'])) {
                throw new TemplateStudioException(
                    'FORBIDDEN',
                    'System templates cannot be exported. Duplicate one into your templates first.',
                    ['reason' => 'read-only-root']
                );
            }
            $read = $this->fs->read($entry['origin'], $entry['filename']);
            if ($item['revision'] !== '' && !hash_equals($read['revision'], $item['revision'])) {
                throw new TemplateStudioException(
                    'REVISION_CONFLICT',
                    'One of the selected templates changed since the list was shown. Reload and try again.',
                    ['reason' => 'revision', 'filename' => $entry['filename']]
                );
            }
            $files[$entry['filename']] = $read['bytes'];
        }

        $path = (new ZipCodec())->build($files);

        $this->log->record('template-export', [
            'count' => count($files),
            'files' => implode(', ', array_slice(array_keys($files), 0, 20)),
            'scope' => 'zip',
        ]);

        return [
            'path'     => $path,
            'filename' => 'templates-' . gmdate('Ymd-His') . '.zip',
            'count'    => count($files),
            'bytes'    => (int)@filesize($path),
        ];
    }

    /* ---------- helpers ---------- */

    /** Best-effort display name for an existing local file, for the conflict hint. */
    private function localDisplayName(string $bytes): string
    {
        try {
            $doc = $this->parser->parseString($bytes, '');
            return trim((string)($doc->container()['name'] ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }
}
