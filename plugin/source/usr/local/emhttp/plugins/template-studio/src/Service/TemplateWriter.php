<?php
declare(strict_types=1);
/*
 * All mutating template workflows (docs/ARCHITECTURE.md §4, SECURITY.md §8).
 *
 * Order is fixed and must not be reordered:
 *   resolve ID -> revision check -> parse + validate -> backup ->
 *   temp write -> reparse temp -> atomic rename -> audit
 *
 * Any failure before the rename leaves the original file untouched. Only the
 * user root is ever written; system templates can be duplicated into it but
 * never modified in place.
 */

namespace TemplateStudio\Service;

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Domain\TemplateDocument;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateSerializer;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;

final class TemplateWriter
{
    public function __construct(
        private readonly FilesystemAdapter $fs,
        private readonly TemplateCatalog $catalog,
        private readonly TemplateParser $parser,
        private readonly TemplateValidator $validator,
        private readonly BackupManager $backup,
        private readonly AuditLog $log,
    ) {}

    /** @return array{id:string,filename:string,revision:string,warnings:array} */
    public function create(string $filename, string $xml, string $profile = TemplateValidator::PROFILE_COMPATIBILITY): array
    {
        PathPolicy::assertSafeFilename($filename);
        // Creating is explicit: a taken filename in the user root is an error,
        // not a silent rename. A name that only exists in the system root is
        // allowed: the user copy shadows it by design (ARCHITECTURE §3.3).
        if ($this->fs->exists(Config::ORIGIN_USER, $filename)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'A template with that filename already exists.', ['reason' => 'exists']);
        }

        $doc    = $this->parser->parseString($xml, $filename);
        $result = $this->validationResult($doc, $profile);
        if (!$result['valid']) {
            throw TemplateStudioException::validation('The template is not valid.', $result);
        }

        $revision = $this->fs->writeAtomic(
            Config::ORIGIN_USER,
            $filename,
            TemplateSerializer::toXml($doc),
            $this->verifier($profile, Config::ORIGIN_USER, $filename, null, true)
        );

        $this->catalog->refresh();
        $this->log->record('create', [
            'origin'  => Config::ORIGIN_USER,
            'filename' => $filename,
            'revision' => $revision,
            'profile'  => $profile,
        ]);

        return [
            'id'       => TemplateCatalog::idFor(Config::ORIGIN_USER, $filename),
            'filename' => $filename,
            'revision' => $revision,
            'warnings' => $result['warnings'],
        ];
    }

    /** @return array{id:string,filename:string,revision:string,backup:string,warnings:array} */
    public function save(string $id, ?string $expectedRevision, string $xml, string $profile = TemplateValidator::PROFILE_COMPATIBILITY): array
    {
        $entry = $this->catalog->get($id);
        if (!$this->fs->isWritableOrigin($entry['origin'])) {
            throw new TemplateStudioException('FORBIDDEN', 'System templates are read-only. Duplicate one into user templates instead.');
        }

        $current = $this->fs->read($entry['origin'], $entry['filename']);
        if ($expectedRevision !== null && $expectedRevision !== '' && !hash_equals($current['revision'], $expectedRevision)) {
            throw TemplateStudioException::revisionConflict();
        }

        $doc = $this->parser->parseString($xml, $entry['filename']);
        return $this->saveDocument($id, $expectedRevision, $doc, $profile);
    }

    /** @return array{id:string,filename:string,revision:string,backup:string,warnings:array,model?:array} */
    public function saveDocument(string $id, ?string $expectedRevision, TemplateDocument $doc, string $profile = TemplateValidator::PROFILE_COMPATIBILITY, bool $includeModel = false): array
    {
        $entry = $this->catalog->get($id);
        if (!$this->fs->isWritableOrigin($entry['origin'])) {
            throw new TemplateStudioException('FORBIDDEN', 'System templates are read-only. Duplicate one into user templates instead.');
        }
        $current = $this->fs->read($entry['origin'], $entry['filename']);
        if ($expectedRevision !== null && $expectedRevision !== '' && !hash_equals($current['revision'], $expectedRevision)) {
            throw TemplateStudioException::revisionConflict();
        }

        $result = $this->validationResult($doc, $profile);
        if (!$result['valid']) {
            throw TemplateStudioException::validation('The template is not valid.', $result);
        }

        $backupFile = $this->backup->create($entry['id'], $entry['filename'], $current['bytes']);

        $formattedXml = TemplateSerializer::toXmlFormatted($doc);
        $validatedDocument = null;
        $modelCallback = $includeModel
            ? static function (TemplateDocument $validated) use (&$validatedDocument): void {
                $validatedDocument = $validated;
            }
            : null;
        $revision = $this->fs->writeAtomic(
            $entry['origin'],
            $entry['filename'],
            $formattedXml,
            $this->verifier($profile, $entry['origin'], $entry['filename'], $current['revision'], false, $modelCallback)
        );

        $model = null;
        if ($includeModel) {
            // Reuse the document parsed from the temporary file by the final
            // write verifier. This keeps the response model tied to the exact
            // bytes that passed validation without parsing them twice.
            if (!$validatedDocument instanceof TemplateDocument) {
                throw new TemplateStudioException('INTERNAL_ERROR', 'The written template was not verified.');
            }
            $model = $validatedDocument->toModel(true);
            $model['source']['sha256'] = $revision;
        }

        $this->catalog->refresh();
        $this->log->record('save', [
            'origin'   => $entry['origin'],
            'filename' => $entry['filename'],
            'revision' => $revision,
            'backup'   => $backupFile['name'],
            'profile'  => $profile,
        ]);

        $saved = [
            'id'       => $entry['id'],
            'filename' => $entry['filename'],
            'revision' => $revision,
            'backup'   => $backupFile['name'],
            'warnings' => $result['warnings'],
        ];
        if ($model !== null) {
            $saved['model'] = $model;
        }
        return $saved;
    }

    public function validationResult(TemplateDocument $doc, string $profile = TemplateValidator::PROFILE_COMPATIBILITY): array
    {
        $result = $this->validator->validate($doc, $profile);
        // Layers add findings the profile does not make. They no longer restate
        // the profile's own errors, so the merge below needs no de-duplication.
        $advanced = $this->validator->validateAdvanced($doc, (new ValidationSettingsStore($this->fs))->get());
        $result['advancedValidation'] = $advanced;
        foreach ($advanced['layers'] as $layer) foreach ($layer['findings'] as $finding) {
            if ($finding['severity'] === 'error') $result['errors'][] = $finding;
            elseif ($finding['severity'] === 'warning') $result['warnings'][] = $finding;
        }
        $result['valid'] = $result['valid'] && $advanced['valid'];
        return $result;
    }

    /** @return array{id:string,filename:string,backup:string} */
    public function delete(string $id, ?string $expectedRevision): array
    {
        $entry = $this->catalog->get($id);
        if (!$this->fs->isWritableOrigin($entry['origin'])) {
            throw new TemplateStudioException('FORBIDDEN', 'System templates cannot be deleted.');
        }

        $current = $this->fs->read($entry['origin'], $entry['filename']);
        if ($expectedRevision !== null && $expectedRevision !== '' && !hash_equals($current['revision'], $expectedRevision)) {
            throw TemplateStudioException::revisionConflict();
        }

        // Re-read immediately before deleting: if someone replaced the file
        // after our revision check, delete must not destroy their version.
        $confirm = $this->fs->read($entry['origin'], $entry['filename']);
        if (!hash_equals($current['revision'], $confirm['revision'])) {
            throw TemplateStudioException::revisionConflict();
        }

        // Deletion is always recoverable (AGENTS.md rule 8).
        $backupFile = $this->backup->create($entry['id'], $entry['filename'], $confirm['bytes']);
        $this->fs->delete($entry['origin'], $entry['filename']);

        $this->catalog->refresh();
        $this->log->record('delete', [
            'origin'   => $entry['origin'],
            'filename' => $entry['filename'],
            'backup'   => $backupFile['name'],
        ]);

        return ['id' => $entry['id'], 'filename' => $entry['filename'], 'backup' => $backupFile['name']];
    }

    /**
     * Duplicate any readable template (including a system one) into the user
     * root — the only supported write path that involves a system template.
     *
     * @return array{id:string,filename:string,revision:string,warnings:array}
     */
    public function duplicate(string $id, ?string $newFilename = null, ?string $newName = null): array
    {
        $entry = $this->catalog->get($id);
        $read  = $this->fs->read($entry['origin'], $entry['filename']);
        $doc   = $this->parser->parseString($read['bytes'], $entry['filename']);

        if ($newName !== null && trim($newName) !== '') {
            TemplateSerializer::setContainerField($doc, 'Name', trim($newName));
        }

        $filename = $newFilename !== null && trim($newFilename) !== ''
            ? $newFilename
            : (($newName !== null && trim($newName) !== '')
                ? $this->filenameFromName(trim($newName))
                : $this->copyFilename($entry['filename']));
        PathPolicy::assertSafeFilename($filename);
        $filename = $this->uniqueFilename($filename);

        // A duplicate that did not ask for a specific name should not keep the
        // source's <Name>: my-mi-gpt-copy.xml would otherwise still read
        // "mi-gpt" in the list. Derive the new container name from the final
        // filename (drop .xml and the my- convention) unless one was given.
        if ($newName === null || trim($newName) === '') {
            $derived = preg_replace('/\.xml$/i', '', $filename) ?? $filename;
            $derived = preg_replace('/^my-/i', '', $derived) ?? $derived;
            TemplateSerializer::setContainerField($doc, 'Name', $derived);
        }

        $result = $this->validationResult($doc, TemplateValidator::PROFILE_COMPATIBILITY);
        if (!$result['valid']) {
            throw TemplateStudioException::validation('The duplicated template is not valid.', $result);
        }

        $revision = $this->fs->writeAtomic(
            Config::ORIGIN_USER,
            $filename,
            TemplateSerializer::toXml($doc),
            $this->verifier(TemplateValidator::PROFILE_COMPATIBILITY, Config::ORIGIN_USER, $filename, null, true)
        );

        $this->catalog->refresh();
        $this->log->record('duplicate', [
            // `origin` is the template the copy came from; the activity panel
            // only reads keys Router::activity() whitelists, and `from_origin`
            // was outside that set, so it never reached the UI.
            'origin'        => $entry['origin'],
            'from_filename' => $entry['filename'],
            'filename'      => $filename,
            'revision'      => $revision,
        ]);

        return [
            'id'       => TemplateCatalog::idFor(Config::ORIGIN_USER, $filename),
            'filename' => $filename,
            'revision' => $revision,
            'warnings' => $result['warnings'],
        ];
    }

    /**
     * Restore a backup over the current file, snapshotting the current version
     * first so a restore is itself reversible.
     *
     * @return array{id:string,filename:string,revision:string,backup:string}
     */
    public function restore(string $id, string $backupName): array
    {
        if (!$this->catalog->has($id)) {
            return $this->recoverDeleted($id, $backupName);
        }

        $entry = $this->catalog->get($id);
        if (!$this->fs->isWritableOrigin($entry['origin'])) {
            throw new TemplateStudioException('FORBIDDEN', 'System templates are read-only.');
        }

        $snapshot = $this->backup->read($entry['id'], $backupName);
        $doc      = $this->parser->parseString($snapshot['bytes'], $entry['filename']);
        $result   = $this->validationResult($doc, TemplateValidator::PROFILE_COMPATIBILITY);
        if (!$result['valid']) {
            throw TemplateStudioException::validation('The backup is not a valid template.', $result);
        }

        $current = $this->fs->read($entry['origin'], $entry['filename']);
        $currentBackup = $this->backup->create($entry['id'], $entry['filename'], $current['bytes']);

        $revision = $this->fs->writeAtomic(
            $entry['origin'],
            $entry['filename'],
            TemplateSerializer::toXml($doc),
            $this->verifier(TemplateValidator::PROFILE_COMPATIBILITY, $entry['origin'], $entry['filename'], $current['revision'])
        );

        $this->catalog->refresh();
        $this->log->record('restore', [
            'origin'   => $entry['origin'],
            'filename' => $entry['filename'],
            'revision' => $revision,
            'backup'   => $backupName,
            'snapshot' => $currentBackup['name'],
        ]);

        return [
            'id'       => $entry['id'],
            'filename' => $entry['filename'],
            'revision' => $revision,
            'backup'   => $currentBackup['name'],
        ];
    }

    /**
     * Put a deleted template back from its backup.
     *
     * The catalog has no row for a deleted file, so the destination is
     * reconstructed from the ID (origin prefix) and the backup name (which
     * carries the original filename). The write is create-only: if the name
     * was re-used in the meantime we refuse instead of overwriting it.
     */
    private function recoverDeleted(string $id, string $backupName): array
    {
        $filename = $this->backup->filenameFor($backupName);
        if ($filename === null) {
            throw new TemplateStudioException(
                'NOT_FOUND',
                'This backup predates filename tracking, so its original filename is unknown.',
                ['reason' => 'legacy-backup']
            );
        }
        if (!PathPolicy::isSafeFilename($filename)) {
            throw TemplateStudioException::pathNotAllowed('backup-filename');
        }

        $origin = str_starts_with($id, 'u-') ? Config::ORIGIN_USER : Config::ORIGIN_SYSTEM;
        if (!$this->fs->isWritableOrigin($origin)) {
            throw new TemplateStudioException('FORBIDDEN', 'That template cannot be restored into an editable root.');
        }

        $snapshot = $this->backup->read($id, $backupName);
        $doc      = $this->parser->parseString($snapshot['bytes'], $filename);
        $result   = $this->validationResult($doc, TemplateValidator::PROFILE_COMPATIBILITY);
        if (!$result['valid']) {
            throw TemplateStudioException::validation('The backup is not a valid template.', $result);
        }

        $revision = $this->fs->writeAtomic(
            $origin,
            $filename,
            TemplateSerializer::toXml($doc),
            $this->verifier(TemplateValidator::PROFILE_COMPATIBILITY, $origin, $filename, null, true)
        );

        $this->catalog->refresh();
        $this->log->record('restore', [
            'origin'    => $origin,
            'filename'  => $filename,
            'revision'  => $revision,
            'backup'    => $backupName,
            'recovered' => true,
        ]);

        return [
            'id'        => $id,
            'filename'  => $filename,
            'revision'  => $revision,
            'backup'    => $backupName,
            'recovered' => true,
        ];
    }

    /**
     * Re-read and re-validate the temp file before it replaces the original.
     * Runs inside FilesystemAdapter::writeFileAtomic, i.e. before the rename.
     *
     * When a destination revision is supplied, the destination is re-hashed
     * here as well: the check in save() happened before parsing and before the
     * backup, so this second check closes the window between that check and
     * the rename (security acceptance test: concurrent stale save rejected).
     *
     * $mustNotExist covers create/duplicate: their uniqueness check also ran
     * earlier, so it is repeated here. FAT32 offers no atomic create-exclusive
     * rename, so this narrows the race rather than eliminating it; the window
     * is two syscalls on a single-user flash mount.
     */
    private function verifier(
        string $profile,
        ?string $origin = null,
        ?string $filename = null,
        ?string $expectedRevision = null,
        bool $mustNotExist = false,
        ?callable $onValidated = null
    ): callable {
        return function (string $tempPath) use ($profile, $origin, $filename, $expectedRevision, $mustNotExist, $onValidated): bool {
            $doc = $this->parser->parseFile($tempPath);
            $result = $this->validationResult($doc, $profile);
            if (!$result['valid']) {
                throw new TemplateStudioException('WRITE_FAILED', 'The written template failed validation.', $result);
            }

            if ($onValidated !== null) {
                $onValidated($doc);
            }

            if ($origin !== null && $filename !== null) {
                if ($mustNotExist && $this->fs->exists($origin, $filename)) {
                    throw new TemplateStudioException('INVALID_REQUEST', 'A template with that filename already exists.', ['reason' => 'exists']);
                }
                if ($expectedRevision !== null) {
                    $current = $this->fs->read($origin, $filename);
                    if (!hash_equals($current['revision'], $expectedRevision)) {
                        throw TemplateStudioException::revisionConflict();
                    }
                }
            }
            return true;
        };
    }

    /** Append -2, -3 ... until the filename is free in the user root. */
    private function uniqueFilename(string $filename): string
    {
        if (!$this->fs->exists(Config::ORIGIN_USER, $filename)) {
            return $filename;
        }
        $base = preg_replace('/\.xml$/i', '', $filename) ?? 'template';
        $base = rtrim($base, '. ');
        for ($i = 2; $i <= 999; $i++) {
            $candidate = $base . '-' . $i . '.xml';
            if (strlen($candidate) > 68) {
                $candidate = substr($base, 0, 60) . '-' . $i . '.xml';
            }
            if (!$this->fs->exists(Config::ORIGIN_USER, $candidate)) {
                return $candidate;
            }
        }
        throw new TemplateStudioException('INVALID_REQUEST', 'No free filename could be allocated.');
    }

    private function copyFilename(string $filename): string
    {
        $base = preg_replace('/\.xml$/i', '', $filename) ?? 'template';
        $base = rtrim(substr($base, 0, 50), '. ');
        return $base . '-copy.xml';
    }

    /**
     * Turn a container name into the user-template filename Unraid expects:
     * my-<name>.xml. Duplicating "mi-gpt-copy222" therefore lands on
     * my-mi-gpt-copy222.xml instead of a -copy.xml name that no longer
     * matches what the list shows.
     *
     * The name is sanitised to a single safe path segment (leading alphanumeric,
     * no trailing dot/space, only [A-Za-z0-9._ -]) before the my- convention is
     * applied, and a leading my- on the input is not doubled.
     */
    private function filenameFromName(string $name): string
    {
        $base = preg_replace('/\.xml$/i', '', $name) ?? $name;
        $base = preg_replace('/[^A-Za-z0-9._ -]/', '-', $base) ?? 'template';
        $base = preg_replace('/^my-/i', '', $base);
        $base = preg_replace('/^[^A-Za-z0-9]+/', '', $base);
        $base = preg_replace('/[. ]+$/', '', $base);
        if (!preg_match('/^[A-Za-z0-9]/', $base)) {
            $base = 'template' . ($base !== '' ? '-' . $base : '');
        }
        $base = rtrim(substr($base, 0, 60), '. ');
        return 'my-' . $base . '.xml';
    }

}
