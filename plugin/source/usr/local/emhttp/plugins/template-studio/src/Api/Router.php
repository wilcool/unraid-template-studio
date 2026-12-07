<?php
declare(strict_types=1);
/*
 * Transport-agnostic request router (docs/API_SPEC.md §3).
 *
 * Input is a plain array, output is a data array; no superglobals, no headers,
 * no output. The HTTP shell (Endpoint) and the tests both call this, so every
 * endpoint's behaviour is testable without a web server.
 *
 * Reads never accept a path: only catalog IDs. Every mutation is POST and the
 * HTTP shell verifies CSRF before it gets here.
 */

namespace TemplateStudio\Api;

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateSerializer;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\PluginDataPurger;
use TemplateStudio\Service\RecoveryIndex;
use TemplateStudio\Service\SettingsStore;
use TemplateStudio\Service\BackupRelocator;
use TemplateStudio\Service\TemplateEditor;
use TemplateStudio\Service\TemplateDiff;
use TemplateStudio\Service\TemplateWriter;
use TemplateStudio\Service\ComposeImporter;

final class Router
{
    public const MUTATIONS = ['create', 'save', 'duplicate', 'delete', 'restore', 'apply', 'deletebackup', 'purgedeleted', 'purge-plugin-data', 'batch-delete', 'batch-category', 'compose-import', 'backup-create', 'backup-lock', 'backup-settings-save', 'validation-settings-save', 'settings-save', 'backup-location-move'];

    /**
     * Actions that must arrive as POST. `preview` writes nothing but still
     * carries a field payload, so it is POST-only as well; the HTTP shell
     * requires a CSRF token on every POST, which is what we want here too.
     */
    public const POST_ONLY = ['create', 'save', 'duplicate', 'delete', 'restore', 'apply', 'preview', 'deletebackup', 'purgedeleted', 'purge-plugin-data', 'batch-delete', 'batch-category', 'compose-preview', 'compose-import', 'backup-create', 'backup-lock', 'backup-settings-save', 'template-diff', 'advanced-validation', 'validation-settings-save', 'settings-save', 'backup-location-move'];

    public const ACTIONS = [
        'list', 'get', 'export', 'validate', 'backups', 'diff', 'activity', 'recoverable',
        'create', 'save', 'duplicate', 'delete', 'restore', 'apply', 'preview',
        'deletebackup', 'purgedeleted', 'purge-plugin-data', 'batch-delete', 'batch-category', 'compose-preview', 'compose-import',
        'backup-settings', 'backup-settings-save', 'backup-create', 'backup-lock', 'template-diff', 'advanced-validation', 'validation-settings', 'validation-settings-save',
        'settings', 'settings-save', 'backup-location', 'backup-location-move',
    ];

    /** Bound on echoed text so a hostile search string cannot bloat a response. */
    private const MAX_SEARCH_LENGTH = 100;

    public function __construct(
        private readonly FilesystemAdapter $fs,
        private readonly TemplateCatalog $catalog,
        private readonly TemplateWriter $writer,
        private readonly TemplateParser $parser,
        private readonly TemplateValidator $validator,
        private readonly BackupManager $backup,
        private readonly AuditLog $log,
    ) {}

    public function handle(string $method, string $action, array $input): array
    {
        $action = trim($action);
        if (!in_array($action, self::ACTIONS, true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown action.', ['reason' => 'action']);
        }
        if (in_array($action, self::POST_ONLY, true) && strtoupper($method) !== 'POST') {
            throw new TemplateStudioException('INVALID_REQUEST', 'This action requires POST.', ['reason' => 'method']);
        }

        return match ($action) {
            'list'      => $this->listTemplates($input),
            'get'       => $this->getTemplate($input),
            'export'    => $this->exportTemplate($input),
            'validate'  => $this->validateXml($input),
            'backups'   => $this->listBackups($input),
            'diff'      => $this->diffBackup($input),
            'template-diff' => $this->diffTemplates($input),
            'advanced-validation' => $this->advancedValidation($input),
            'validation-settings' => ['settings' => (new \TemplateStudio\Service\ValidationSettingsStore($this->fs))->get()],
            'validation-settings-save' => $this->saveValidationSettings($input),
            'activity'  => $this->activity($input),
            'recoverable' => $this->recoverable($input),
            'create'    => $this->create($input),
            'save'      => $this->save($input),
            'duplicate' => $this->duplicate($input),
            'delete'    => $this->delete($input),
            'restore'   => $this->restore($input),
            'apply'     => $this->applyFields($input),
            'preview'   => $this->previewFields($input),
            'deletebackup' => $this->deleteBackup($input),
            'purgedeleted' => $this->purgeDeleted($input),
            'purge-plugin-data' => $this->purgePluginData($input),
            'batch-delete' => $this->batchDelete($input),
            'batch-category' => $this->batchCategory($input),
            'compose-preview' => $this->composePreview($input),
            'compose-import' => $this->composeImport($input),
            'backup-settings' => ['settings' => $this->backup->retentionSettings(), 'stats' => $this->backup->retentionStats()],
            'backup-settings-save' => $this->saveBackupSettings($input),
            'backup-create' => $this->createManualBackup($input),
            'backup-lock' => $this->setBackupLock($input),
            'settings' => $this->getSettings(),
            'settings-save' => $this->saveSettings($input),
            'backup-location' => $this->backupLocation($input),
            'backup-location-move' => $this->moveBackupLocation($input),
        };
    }

    private function listTemplates(array $input): array
    {
        $search = $this->optionalString($input, 'search');
        if ($search !== null) {
            $search = substr($search, 0, self::MAX_SEARCH_LENGTH);
        }

        // Filters are compared against the enum, never passed through: an
        // unknown value widens the list rather than reaching the catalog.
        $status = (string)($this->optionalString($input, 'status') ?? '');
        if (!in_array($status, TemplateCatalog::FILTER_STATUSES, true)) {
            $status = '';
        }
        $origin = (string)($this->optionalString($input, 'origin') ?? '');
        if (!in_array($origin, [Config::ORIGIN_USER, Config::ORIGIN_SYSTEM], true)) {
            $origin = '';
        }

        $rows   = $this->catalog->list($search, ['status' => $status, 'origin' => $origin]);
        $counts = ['total' => count($rows), 'user' => 0, 'system' => 0, 'invalid' => 0, 'shadowed' => 0];
        foreach ($rows as $row) {
            $counts[$row['origin'] === Config::ORIGIN_USER ? 'user' : 'system']++;
            if ($row['validationStatus'] !== 'ok') {
                $counts['invalid']++;
            }
            if ($row['shadowed']) {
                $counts['shadowed']++;
            }
        }

        return [
            'templates' => $rows,
            'counts'    => $counts,
            'filters'   => ['search' => $search, 'status' => $status, 'origin' => $origin],
            'limits'    => [
                'maxTemplateBytes' => Config::MAX_TEMPLATE_BYTES,
                'backupVersions'   => Config::BACKUP_VERSIONS_PER_TEMPLATE,
            ],
        ];
    }

    private function getTemplate(array $input): array
    {
        $id      = $this->requireId($input);
        $profile = $this->profile($input);
        $entry   = $this->catalog->get($id);
        $opened  = $this->catalog->open($id);
        $doc     = $opened['document'];

        // A malformed file still has metadata and raw bytes; the editor needs
        // that to offer a repair path instead of a hard 404/422.
        $data = [
            'template'   => $entry,
            'model'      => $doc === null ? null : $doc->toModel(),
            'validation' => $doc === null
                ? $this->malformedResult($opened['error'], $profile)
                : $this->validator->validate($doc, $profile),
            'backups'    => $this->backup->list($id),
        ];
        if ($doc === null) {
            $data['parseError'] = [
                'code'    => 'malformed-xml',
                'message' => $opened['error'] !== null ? $opened['error']->getMessage() : '',
            ];
        }
        return $data;
    }

    /** @return array{entries:list<array<string,mixed>>} */
    private function activity(array $input): array
    {
        $limit = 20;
        $raw   = $this->optionalString($input, 'limit');
        if ($raw !== null && preg_match('/^[0-9]{1,3}$/', $raw) === 1) {
            $limit = max(1, min(100, (int)$raw));
        }

        $entries = [];
        foreach ($this->log->tail($limit) as $entry) {
            // Re-whitelist on read: the file is on flash and could have been
            // edited outside the plugin. The key list is the one the writer
            // uses (AuditLog::CONTEXT_KEYS), not a second copy — a copy already
            // drifted once and rejected a key the plugin itself had written.
            $safe = [];
            foreach (array_merge(['ts', 'action'], AuditLog::CONTEXT_KEYS) as $key) {
                if (!isset($entry[$key])) {
                    continue;
                }
                if (is_bool($entry[$key])) {
                    $safe[$key] = $entry[$key];
                } elseif (is_int($entry[$key]) || is_float($entry[$key])) {
                    $safe[$key] = $entry[$key];
                } elseif (is_string($entry[$key])) {
                    $safe[$key] = substr($entry[$key], 0, 200);
                } elseif (is_array($entry[$key])) {
                    $encoded = json_encode($entry[$key], JSON_UNESCAPED_SLASHES);
                    $safe[$key] = $encoded === false ? '[unencodable]' : substr($encoded, 0, 300);
                }
            }
            if ($safe !== []) {
                $entries[] = $safe;
            }
        }
        return ['entries' => $entries];
    }

    private function malformedResult(?TemplateStudioException $error, string $profile): array
    {
        return [
            'valid'    => false,
            'profile'  => $profile,
            'errors'   => [[
                'code'    => 'malformed-xml',
                'message' => $error !== null ? $error->getMessage() : 'The file could not be parsed.',
                'field'   => 'xml',
            ]],
            'warnings' => [],
            'policy'   => '',
        ];
    }

    private function exportTemplate(array $input): array
    {
        $entry = $this->catalog->get($this->requireId($input));
        $read  = $this->fs->read($entry['origin'], $entry['filename']);
        return ['filename' => $entry['filename'], 'xml' => $read['bytes']];
    }

    private function validateXml(array $input): array
    {
        $xml = $this->requireXml($input);

        // A malformed document is a validation result, not a transport error:
        // the editor needs the parse error to show next to the source.
        try {
            $doc = $this->parser->parseString($xml, '');
        } catch (TemplateStudioException $e) {
            if ($e->errorCode !== 'VALIDATION_FAILED') {
                throw $e;
            }
            return [
                'validation' => [
                    'valid'    => false,
                    'profile'  => $this->profile($input),
                    'errors'   => [[
                        'code'    => 'malformed-xml',
                        'message' => $e->getMessage(),
                        'field'   => 'xml',
                    ] + ($e->details !== [] ? ['details' => $e->details] : [])],
                    'warnings' => [],
                    'policy'   => '',
                ],
                'summary' => [
                    'configCount'     => 0,
                    'sourceOnly'      => false,
                    'unknownElements' => [],
                ],
            ];
        }

        return [
            'validation' => $this->validator->validate($doc, $this->profile($input)),
            'summary'    => [
                'configCount'     => $doc->configCount(),
                'sourceOnly'      => $doc->isSourceOnly(),
                'unknownElements' => $doc->unknownElements(),
            ],
            // The same indented form the editor would write on save, so the
            // source preview shows exactly what lands on flash.
            'xml'        => TemplateSerializer::toXmlFormatted($doc),
        ];
    }

    private function listBackups(array $input): array
    {
        $id       = $this->requireId($input);
        $template = $this->catalog->has($id) ? $this->catalog->get($id) : null;
        $backups  = $this->backup->list($id);

        return [
            'template'    => $template,
            'deleted'     => $template === null && $backups !== [],
            'recoverable' => $this->backup->filenameFor($backups[0]['name'] ?? '') !== null,
            'backups'     => $backups,
        ];
    }

    /** Compare a live template with one allowlisted backup snapshot. */
    private function diffBackup(array $input): array
    {
        $id = $this->requireId($input);
        $backupName = $this->requireString($input, 'backup', 255);
        $entry = $this->catalog->get($id);
        $current = $this->catalog->document($id);
        $snapshot = $this->backup->read($id, $backupName);
        $before = $this->parser->parseString($snapshot['bytes'], $entry['filename']);
        $diff = (new TemplateDiff())->compare($before, $current);

        return [
            'filename' => $entry['filename'],
            'backup'   => $backupName,
            'lines'    => $diff['lines'],
            'added'    => $diff['added'],
            'removed'  => $diff['removed'],
            'truncated'=> $diff['truncated'],
            'redacted' => $diff['redacted'],
        ];
    }

    private function diffTemplates(array $input): array
    {
        $id = $this->requireId($input);
        $filename = $this->requireString($input, 'otherFilename', 72);
        PathPolicy::assertSafeFilename($filename);
        $other = $this->catalog->findByFilename($filename);
        if ($other === null || $other['id'] === $id) throw TemplateStudioException::notFound('The comparison template');
        $currentRow = $this->catalog->get($id);
        $diff = (new TemplateDiff())->compare($this->catalog->document($other['id']), $this->catalog->document($id));
        return ['filename' => $currentRow['filename'], 'otherFilename' => $other['filename'], 'lines' => $diff['lines'], 'added' => $diff['added'], 'removed' => $diff['removed'], 'truncated' => $diff['truncated'], 'redacted' => $diff['redacted']];
    }

    private function advancedValidation(array $input): array
    {
        $opened = $this->catalog->open($this->requireId($input));
        if ($opened['document'] === null) return ['valid' => false, 'layers' => ['xmlSyntax' => ['name' => 'XML Syntax', 'enabled' => true, 'state' => 'failed', 'findings' => [['layer' => 'xmlSyntax', 'severity' => 'error', 'code' => 'xml-malformed', 'field' => 'xml', 'message' => 'XML could not be parsed.']]]], 'errors' => []];
        $settings = (new \TemplateStudio\Service\ValidationSettingsStore($this->fs))->get();
        return $this->validator->validateAdvanced($opened['document'], $settings);
    }

    /**
     * Save the whole Validation group: the profile (strictness) and the layers.
     *
     * They are one decision and now share one form and one button. Two actions
     * meant two writes and two "saved" messages for what the page presents as
     * a single panel — and inviting a user to set a profile and forget the
     * layers (or the reverse) produced a state neither section described.
     */
    private function saveValidationSettings(array $input): array
    {
        $layers = [];
        foreach (['xmlSyntax', 'schema', 'unraidCompatibility', 'bestPractices'] as $key) {
            $value = $input[$key] ?? null;
            if (!in_array($value, ['0', '1', 0, 1], true)) throw new TemplateStudioException('INVALID_REQUEST', 'Validation layer setting is invalid.', ['reason' => 'validation-settings']);
            $layers[$key] = (string)$value === '1';
        }
        $validation = (new \TemplateStudio\Service\ValidationSettingsStore($this->fs))->save([
            'layers' => $layers,
            'bestPracticePolicy' => $input['bestPracticePolicy'] ?? null,
        ]);

        $settings = new SettingsStore($this->fs);
        $profile = $input['validationProfile'] ?? $settings->get()['validationProfile'];
        $saved = $settings->save(['validationProfile' => $profile]);
        $this->log->record('validation-settings-save', ['profile' => $saved['validationProfile']]);

        return ['settings' => $validation, 'validationProfile' => $saved['validationProfile']];
    }

    /**
     * Templates that were deleted but still have backups on flash.
     * Rule 8 of AGENTS.md: a deletion must stay recoverable, so the UI needs
     * a way to list them after the row is gone.
     */
    private function recoverable(array $input): array
    {
        $rows = (new RecoveryIndex($this->catalog, $this->backup))->rows();
        return ['rows' => $rows, 'counts' => ['total' => count($rows)]];
    }

    /**
     * Clear the flash state this plugin keeps outside the template folder:
     * backups, the operation log and local settings.
     *
     * Uninstall keeps all of it on purpose (rule 8: a deleted template is only
     * recoverable through its backup), so the Deleted-templates and Recent
     * activity panels come back populated after a reinstall. This is the
     * explicit way to give that up. Two scopes:
     *   orphans (default) — backups of templates that no longer exist, plus
     *                       the log and settings. Live templates keep theirs.
     *   all              — additionally every version of a live template,
     *                       which drops all restore points.
     *
     * Destructive and unrecoverable, so it needs `confirmed=1` like every
     * other deletion path.
     */
    private function purgePluginData(array $input): array
    {
        $confirmed = $this->optionalString($input, 'confirmed');
        if (!in_array($confirmed, ['1', 'true', 'yes'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Clearing plugin data requires explicit confirmation.', ['reason' => 'confirmation']);
        }
        $scope = $this->optionalString($input, 'scope') ?? PluginDataPurger::SCOPE_ORPHANS;
        if (!in_array($scope, [PluginDataPurger::SCOPE_ORPHANS, PluginDataPurger::SCOPE_ALL], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown purge scope.', ['reason' => 'scope']);
        }

        $purger  = new PluginDataPurger($this->backup, $this->log, $this->catalog);
        $removed = $purger->purge($scope);

        return $removed + [
            'summary'     => $purger->summary(),
            'rows'        => (new RecoveryIndex($this->catalog, $this->backup))->rows(),
            'activity'    => $this->log->tail(Config::PANEL_PAGE_SIZE),
        ];
    }

    private function create(array $input): array
    {
        $filename = $this->requireString($input, 'filename', 72);
        return $this->writer->create($filename, $this->requireXml($input), $this->profile($input));
    }

    private function composePreview(array $input): array
    {
        return $this->previewCompose($input);
    }

    private function composeImport(array $input): array
    {
        $preview = $this->previewCompose($input);
        $selectedRaw = $this->requireString($input, 'services', 12000);
        $selected = json_decode($selectedRaw, true);
        if (!is_array($selected) || $selected === [] || count($selected) > 50) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Select between 1 and 50 services.', ['reason' => 'services']);
        }
        foreach ($selected as $name) {
            if (!is_string($name) || strlen($name) > 200) {
                throw new TemplateStudioException('INVALID_REQUEST', 'A selected service name is invalid.', ['reason' => 'services']);
            }
        }
        $selected = array_values(array_unique($selected));
        if ($selected === []) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Select at least one valid service.', ['reason' => 'services']);
        }
        $byName = [];
        foreach ($preview['services'] as $service) {
            $byName[$service['service']] = $service;
        }
        $results = [];
        foreach ($selected as $name) {
            if (!isset($byName[$name])) {
                $results[] = ['service' => $name, 'ok' => false, 'errors' => ['Service was not present in the uploaded Compose file.']];
                continue;
            }
            $service = $byName[$name];
            if (!$service['canCreate']) {
                $results[] = ['service' => $name, 'filename' => $service['filename'], 'ok' => false, 'errors' => $service['errors']];
                continue;
            }
            try {
                $created = $this->writer->create($service['filename'], $service['xml']);
                $results[] = ['service' => $name, 'ok' => true, 'filename' => $created['filename'], 'id' => $created['id'], 'warnings' => $service['warnings']];
            } catch (TemplateStudioException $e) {
                $results[] = ['service' => $name, 'filename' => $service['filename'], 'ok' => false, 'errors' => [$e->getMessage()]];
            }
        }
        return ['results' => $results, 'created' => count(array_filter($results, static fn($row): bool => $row['ok']))];
    }

    private function previewCompose(array $input): array
    {
        $source = $this->requireString($input, 'source', 1048576);
        $prefix = $this->optionalString($input, 'prefix') ?? 'compose';
        if (strlen($prefix) > 120) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The filename prefix is too long.', ['reason' => 'prefix']);
        }
        $preview = (new ComposeImporter($this->parser, $this->validator))->preview($source, $prefix);
        foreach ($preview['services'] as &$service) {
            $existing = $this->catalog->findByFilename($service['filename']);
            if ($existing !== null && $existing['origin'] === Config::ORIGIN_USER) {
                $service['errors'][] = 'A template with this filename already exists.';
                $service['canCreate'] = false;
            }
        }
        unset($service);
        return $preview;
    }

    private function save(array $input): array
    {
        $id       = $this->requireId($input);
        $revision = $this->requireRevision($input);
        return $this->writer->save($id, $revision, $this->requireXml($input), $this->profile($input));
    }

    private function duplicate(array $input): array
    {
        $id       = $this->requireId($input);
        $filename = $this->optionalString($input, 'filename');
        $name     = $this->optionalString($input, 'name');
        if ($filename !== null && strlen($filename) > 72) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The filename is too long.', ['reason' => 'filename']);
        }
        if ($name !== null && strlen($name) > 200) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The name is too long.', ['reason' => 'name']);
        }
        return $this->writer->duplicate($id, $filename, $name);
    }

    private function delete(array $input): array
    {
        $id        = $this->requireId($input);
        $revision  = $this->requireRevision($input);
        $confirmed = $this->optionalString($input, 'confirmed');
        if (!in_array($confirmed, ['1', 'true', 'yes'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Deletion requires explicit confirmation.', ['reason' => 'confirmation']);
        }
        return $this->writer->delete($id, $revision);
    }

    private function restore(array $input): array
    {
        $id     = $this->requireId($input);
        $backup = $this->requireString($input, 'backup', 128);
        return $this->writer->restore($id, $backup);
    }

    /**
     * Drop one backup version of an existing template.
     *
     * Backups are the recovery path, so this is deliberately narrow: the
     * template must still exist (a deleted template's newest backup is what
     * makes it restorable), the name must pass PathPolicy, and the caller has
     * to confirm. No revision is needed — the template file is not touched.
     */
    private function batchDelete(array $input): array
    {
        if (!in_array($this->optionalString($input, 'confirmed'), ['1', 'true', 'yes'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Batch deletion requires explicit confirmation.', ['reason' => 'confirmation']);
        }

        $results = [];
        foreach ($this->batchItems($input) as $item) {
            $id = $item['id'];
            $entry = null;
            try {
                $entry = $this->catalog->get($id);
                $deleted = $this->writer->delete($id, $item['revision']);
                $results[] = [
                    'id' => $id,
                    'filename' => $deleted['filename'],
                    'ok' => true,
                    'backup' => $deleted['backup'],
                ];
            } catch (TemplateStudioException $e) {
                $results[] = [
                    'id' => $id,
                    'filename' => $entry['filename'] ?? '',
                    'ok' => false,
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable) {
                $results[] = [
                    'id' => $id,
                    'filename' => $entry['filename'] ?? '',
                    'ok' => false,
                    'code' => 'INTERNAL_ERROR',
                    'message' => 'The template could not be deleted.',
                ];
            }
        }

        return $this->batchSummary($results);
    }

    private function batchCategory(array $input): array
    {
        $operation = $this->requireString($input, 'operation', 16);
        if (!in_array($operation, ['replace', 'add'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Category operation must be replace or add.', ['reason' => 'operation']);
        }
        $values = $this->batchCategoryValues($input);
        $results = [];

        foreach ($this->batchItems($input) as $item) {
            $id = $item['id'];
            $entry = null;
            try {
                $entry = $this->catalog->get($id);
                if (!$this->fs->isWritableOrigin($entry['origin'])) {
                    throw new TemplateStudioException('FORBIDDEN', 'System templates are read-only.');
                }
                $doc = $this->catalog->document($id);
                $existing = preg_split('/\s+/u', trim((string)($doc->container()['category'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $categories = $operation === 'add'
                    ? array_values(array_unique(array_merge($existing, $values)))
                    : $values;
                (new TemplateEditor())->applyDocument($doc, [
                    'container' => ['Category' => implode(' ', $categories)],
                ]);
                $saved = $this->writer->saveDocument(
                    $id,
                    $item['revision'],
                    $doc,
                    TemplateValidator::PROFILE_COMPATIBILITY
                );
                $results[] = [
                    'id' => $id,
                    'filename' => $saved['filename'],
                    'ok' => true,
                    'revision' => $saved['revision'],
                    'backup' => $saved['backup'],
                    'category' => implode(' ', $categories),
                ];
            } catch (TemplateStudioException $e) {
                $results[] = [
                    'id' => $id,
                    'filename' => $entry['filename'] ?? '',
                    'ok' => false,
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable) {
                $results[] = [
                    'id' => $id,
                    'filename' => $entry['filename'] ?? '',
                    'ok' => false,
                    'code' => 'INTERNAL_ERROR',
                    'message' => 'The template categories could not be updated.',
                ];
            }
        }

        return $this->batchSummary($results);
    }

    /** @return list<array{id:string,revision:string}> */
    private function batchItems(array $input): array
    {
        $raw = $this->requireString($input, 'items', 65536);
        $items = json_decode($raw, true);
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 50) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Select between 1 and 50 templates.', ['reason' => 'items']);
        }

        $normalized = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['id', 'revision']) !== []) {
                throw new TemplateStudioException('INVALID_REQUEST', 'Each selected template needs an id and revision.', ['reason' => 'items']);
            }
            $id = $this->requireId($item);
            if (isset($seen[$id])) {
                throw new TemplateStudioException('INVALID_REQUEST', 'A template may appear only once in a batch.', ['reason' => 'duplicate-id']);
            }
            $seen[$id] = true;
            $normalized[] = ['id' => $id, 'revision' => $this->requireRevision($item)];
        }
        return $normalized;
    }

    /** @return list<string> */
    private function batchCategoryValues(array $input): array
    {
        $raw = $this->requireString($input, 'values', 8192);
        $values = json_decode($raw, true);
        if (!is_array($values) || !array_is_list($values) || count($values) > 30) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Category values must be a list of at most 30 items.', ['reason' => 'values']);
        }
        $normalized = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new TemplateStudioException('INVALID_REQUEST', 'Each category value must be text.', ['reason' => 'values']);
            }
            $value = trim($value);
            if ($value === '' || strlen($value) > 120 || preg_match('/^[^\s\x00-\x1F\x7F<>]+$/u', $value) !== 1) {
                throw new TemplateStudioException('INVALID_REQUEST', 'Category values must be non-empty single tokens.', ['reason' => 'values']);
            }
            $normalized[] = $value;
        }
        return array_values(array_unique($normalized));
    }

    private function batchSummary(array $results): array
    {
        $succeeded = count(array_filter($results, static fn(array $result): bool => $result['ok']));
        return [
            'results' => $results,
            'counts' => [
                'total' => count($results),
                'succeeded' => $succeeded,
                'failed' => count($results) - $succeeded,
            ],
        ];
    }

    private function deleteBackup(array $input): array
    {
        $id        = $this->requireId($input);
        $backup    = $this->requireString($input, 'backup', 128);
        $confirmed = $this->optionalString($input, 'confirmed');
        if (!in_array($confirmed, ['1', 'true', 'yes'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Deleting a backup requires explicit confirmation.', ['reason' => 'confirmation']);
        }

        $entry  = $this->catalog->get($id);
        $removed = $this->backup->delete($id, $backup);

        $this->log->record('delete-backup', [
            'origin'   => $entry['origin'],
            'filename' => $entry['filename'],
            'backup'   => $backup,
        ]);

        return [
            'id'      => $id,
            'backup'  => $removed['name'],
            'size'    => $removed['size'],
            'backups' => $this->backup->list($id),
        ];
    }

    private function createManualBackup(array $input): array
    {
        $id = $this->requireId($input);
        $entry = $this->catalog->get($id);
        if (!$this->fs->isWritableOrigin($entry['origin'])) {
            throw new TemplateStudioException('FORBIDDEN', 'System templates cannot be backed up manually.');
        }
        $current = $this->fs->read($entry['origin'], $entry['filename']);
        $created = $this->backup->create($id, $entry['filename'], $current['bytes']);
        $this->log->record('manual-backup', ['origin' => $entry['origin'], 'filename' => $entry['filename'], 'backup' => $created['name']]);
        return ['id' => $id, 'backup' => $created['name'], 'pruned' => $created['pruned'], 'backups' => $this->backup->list($id)];
    }

    private function setBackupLock(array $input): array
    {
        $id = $this->requireId($input);
        $this->catalog->get($id);
        $backupName = $this->requireString($input, 'backup', 255);
        $rawLocked = $this->requireString($input, 'locked', 5);
        if (!in_array($rawLocked, ['1', '0', 'true', 'false'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The backup lock value must be true or false.', ['reason' => 'locked']);
        }
        $result = $this->backup->setLocked($id, $backupName, in_array($rawLocked, ['1', 'true'], true));
        $this->log->record($result['locked'] ? 'backup-lock' : 'backup-unlock', ['backup' => $backupName]);
        return $result + ['backups' => $this->backup->list($id)];
    }

    private function saveBackupSettings(array $input): array
    {
        $confirmed = $this->optionalString($input, 'confirmed');
        if (!in_array($confirmed, ['1', 'true'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Changing retention requires confirmation.', ['reason' => 'confirmation']);
        }
        $mode = $this->requireString($input, 'mode', 16);
        $count = $this->positiveInteger($input, 'count', 500);
        $days = $this->positiveInteger($input, 'days', 3650);
        $result = $this->backup->saveRetentionSettings($mode, $count, $days);
        $this->log->record('backup-retention', ['mode' => $mode, 'count' => $count, 'days' => $days, 'pruned' => $result['pruned']['removedCount']]);
        return $result;
    }

    /**
     * Forget a deleted template: remove all of its backups from flash.
     *
     * The Deleted-templates panel lists templates whose file is gone but whose
     * backups remain, so a delete stays recoverable. This action is the other
     * half: once the user is sure, drop those backups too. It is refused unless
     * the template is actually gone — deleting backups of a live template must
     * go through `deletebackup`, which never removes the newest version.
     */
    private function purgeDeleted(array $input): array
    {
        $id        = $this->requireId($input);
        $confirmed = $this->optionalString($input, 'confirmed');
        if (!in_array($confirmed, ['1', 'true', 'yes'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Forgetting a deleted template requires explicit confirmation.', ['reason' => 'confirmation']);
        }

        if ($this->catalog->has($id)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That template still exists; delete its backups from its own page instead.', ['reason' => 'not-deleted']);
        }

        // Capture the original filename before the backups are gone, so the
        // activity panel can name what was forgotten.
        $filename = null;
        $latest   = $this->backup->latest($id);
        if ($latest !== null) {
            $filename = $this->backup->filenameFor($latest);
        }

        $removed = $this->backup->purge($id);

        $this->log->record('forget-deleted', [
            'filename' => $filename ?? $id,
            'versions' => $removed['versions'],
        ]);

        return [
            'id'       => $id,
            'versions' => $removed['versions'],
            'bytes'    => $removed['bytes'],
            'rows'     => (new RecoveryIndex($this->catalog, $this->backup))->rows(),
        ];
    }

    /**
     * Structured field edit (Phase 2).
     *
     * The browser sends a change set, never XML: the document is loaded from
     * flash, edited through TemplateEditor (whitelisted fields only) and then
     * written through the same validate -> backup -> temp -> rename pipeline
     * as `save`, including the revision check.
     */
    private function applyFields(array $input): array
    {
        $id       = $this->requireId($input);
        $revision = $this->requireRevision($input);
        $payload  = $this->fieldPayload($input);

        $doc = $this->catalog->document($id);
        (new TemplateEditor())->applyDocument($doc, $payload);

        $result = $this->writer->saveDocument($id, $revision, $doc, $this->profile($input), true);
        return $result;
    }

    /**
     * Dry run of `apply`: build the XML the same way, validate it, write
     * nothing. Lets the UI show the result (and any warnings) before a change
     * becomes a backup plus a file write.
     */
    private function previewFields(array $input): array
    {
        $id      = $this->requireId($input);
        $payload = $this->fieldPayload($input);

        $entry = $this->catalog->get($id);
        $doc   = $this->catalog->document($id);

        // The editor normalises indentation, so comparing the result with the
        // bytes on flash would report "changed" for a payload that changed
        // nothing (an unformatted file gains newlines and spaces). The
        // baseline is the same document put through the same serialiser.
        $baseline = TemplateSerializer::toXmlFormatted($doc);
        (new TemplateEditor())->applyDocument($doc, $payload);
        $xml = TemplateSerializer::toXmlFormatted($doc);

        // Validate a fresh parse of the produced bytes, not the edited DOM:
        // that is exactly what save() will do, so the preview cannot promise
        // something the write would refuse.
        $parsed = $this->parser->parseString($xml, $entry['filename']);
        $result = $this->writer->validationResult($parsed, $this->profile($input));

        $current = $this->fs->read($entry['origin'], $entry['filename']);

        return [
            'id'       => $id,
            'revision' => $current['revision'],
            'writable' => $this->fs->isWritableOrigin($entry['origin']),
            'xml'      => $xml,
            'valid'    => (bool)$result['valid'],
            'errors'   => $result['errors'],
            'warnings' => $result['warnings'],
            'changed'  => $xml !== $baseline,
        ];
    }

    /** Decode the `fields` form field shared by `apply` and `preview`. */
    private function fieldPayload(array $input): array
    {
        $raw     = $this->requireString($input, 'fields', Config::MAX_TEMPLATE_BYTES);
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'fields must be a JSON object.', ['reason' => 'fields']);
        }
        return $payload;
    }
    private function requireId(array $input): string
    {
        $id = $this->requireString($input, 'id', 40);
        if (!PathPolicy::isSafeId($id)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Invalid template ID.', ['reason' => 'id']);
        }
        return $id;
    }

    private function requireRevision(array $input): string
    {
        $revision = $this->requireString($input, 'revision', 64);
        if (preg_match('/^[a-f0-9]{64}$/', $revision) !== 1) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Invalid revision.', ['reason' => 'revision']);
        }
        return $revision;
    }

    private function requireXml(array $input): string
    {
        $xml = $input['xml'] ?? null;
        if (!is_string($xml) || trim($xml) === '') {
            throw new TemplateStudioException('INVALID_REQUEST', 'The template XML is required.', ['reason' => 'xml']);
        }
        if (strlen($xml) > Config::MAX_TEMPLATE_BYTES) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The template is too large.', ['reason' => 'too-large']);
        }
        return $xml;
    }

    private function requireString(array $input, string $key, int $max): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new TemplateStudioException('INVALID_REQUEST', 'Missing required field: ' . $key . '.', ['reason' => $key]);
        }
        if (strlen($value) > $max) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Field is too long: ' . $key . '.', ['reason' => $key]);
        }
        return $value;
    }

    private function positiveInteger(array $input, string $key, int $max): int
    {
        $raw = $this->requireString($input, $key, 6);
        if (preg_match('/^[0-9]{1,6}$/', $raw) !== 1) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The ' . $key . ' value must be a positive whole number.', ['reason' => $key]);
        }
        $value = (int)$raw;
        if ($value < 1 || $value > $max) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The ' . $key . ' value is outside the supported range.', ['reason' => $key]);
        }
        return $value;
    }

    private function optionalString(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Get the three local settings (FR-017).
     *
     * Returned together with the enumerated backup locations and their roots,
     * so the page can render the actual directory it will write to instead of
     * making the user infer it from a label.
     */
    private function getSettings(): array
    {
        $store = new SettingsStore($this->fs);
        $settings = $store->get();
        $locations = [];
        foreach (SettingsStore::LOCATIONS as $key => $root) {
            $locations[] = [
                'value'    => $key,
                'path'     => $root,
                'current'  => $key === $settings['backupLocation'],
                'writable' => is_dir(dirname($root)) && is_writable(dirname($root)),
            ];
        }
        return [
            'settings'  => $settings + ['defaults' => SettingsStore::defaults()],
            'locations' => $locations,
            'profiles'  => SettingsStore::PROFILES,
        ];
    }

    /**
     * Save the New-template defaults group.
     *
     * The validation profile moved out of here and into the Validation group:
     * it is a property of how a document is checked, not of what a new file
     * starts as, and having it in both places was the duplication the page
     * showed. `save()` keeps the existing profile when the key is absent.
     */
    private function saveSettings(array $input): array
    {
        $store = new SettingsStore($this->fs);
        $saved = $store->save([
            'defaultAppdataPath' => $input['defaultAppdataPath'] ?? null,
        ]);
        $this->log->record('settings-save', [
            'profile' => $saved['validationProfile'],
            'appdata' => $saved['defaultAppdataPath'],
        ]);
        return ['settings' => $saved];
    }

    /**
     * Dry run for moving the backup history: how many files, how many bytes,
     * and whether the destination can be written at all.
     */
    private function backupLocation(array $input): array
    {
        $destination = $this->optionalString($input, 'location')
            ?? (new SettingsStore($this->fs))->get()['backupLocation'];
        if (!isset(SettingsStore::LOCATIONS[$destination])) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown backup location.', ['reason' => 'backupLocation']);
        }
        return ['preview' => (new BackupRelocator($this->fs))->preview($destination)];
    }

    /**
     * Move the backup history to another enumerated location.
     *
     * Copy and verify first, persist the setting second, delete the old tree
     * last. A failure in either of the first two steps leaves the previous
     * location and every restore point untouched — which is the only
     * acceptable outcome for a destructive settings change (AGENTS rule 8).
     */
    private function moveBackupLocation(array $input): array
    {
        if (!in_array($this->optionalString($input, 'confirmed'), ['1', 'true', 'yes'], true)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Moving the backup history requires explicit confirmation.', ['reason' => 'confirmation']);
        }
        $destination = $this->requireString($input, 'location', 32);
        if (!isset(SettingsStore::LOCATIONS[$destination])) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Unknown backup location.', ['reason' => 'backupLocation']);
        }

        $store   = new SettingsStore($this->fs);
        $current = $store->get()['backupLocation'];
        $relocator = new BackupRelocator($this->fs);

        $moved = $relocator->copy($destination);
        $store->saveBackupLocation($destination);
        $removed = $relocator->purgeLocation($current);

        $this->log->record('backup-location', [
            'from'   => $current,
            'to'     => $destination,
            'files'  => $moved['files'],
            'pruned' => $removed['files'],
        ]);

        return [
            'from'    => $current,
            'to'      => $destination,
            'files'   => $moved['files'],
            'bytes'   => $moved['bytes'],
            'removed' => $removed,
        ];
    }

    private function profile(array $input): string
    {
        $profile = $this->optionalString($input, 'profile');
        if (in_array($profile, TemplateValidator::PROFILES, true)) {
            return $profile;
        }
        // No explicit profile: use the configured strictness (FR-017) rather
        // than always the tolerant default, so the setting has an effect on
        // every save/apply/validate that the browser does not override.
        return (new SettingsStore($this->fs))->validationProfile();
    }
}
