# Backend API Specification

## 0. Implementation status (2026-12-05)

Routing uses one action parameter instead of REST paths. This is deliberate:
Unraid plugin pages do not guarantee a REST router, and CSRF must arrive as a
`csrf_token` form field (PHASE0_REPORT §4.3).

- Transport: `api.php?action=…` **only**. `api.php` is a real PHP file, so
  php-fpm runs it directly and the envelope is the whole response body.
  The page URL cannot carry the API: nginx routes `/Tools/…` to
  `webGui/template.php`, which writes the full page layout before evaluating
  the body, so a JSON envelope comes back inside an HTML document (verified on
  7.4.1: `GET /Tools/TemplateStudio?format=json&action=list` answers
  `200 text/html`, 213 KB). Requests are form-encoded.
- CSRF: the token must be sent twice — as the `csrf_token` form field Unraid's
  `local_prepend.php` requires, and as a second copy the plugin can still read.
  The prepend validates the field and then **unsets it**, together with
  `X-CSRF-Token`, so a server-side re-check of the form field always failed over
  real HTTP (401 on every mutation) while CLI harnesses passed. The second copy
  is `X-TS-CSRF` for `fetch()` callers, which can set headers, and
  `ts_csrf_token` for the archive export, which is a native `<form>` submit and
  therefore cannot. `Csrf::provided()` reads the header first, then either
  field (for direct/CLI calls).
- Reads: `list`, `get`, `export`, `backups`, `activity`, `recoverable`,
  `settings`, `backup-location` and `backup-settings` (`GET` or `POST`).
- Mutations: `create`, `save`, `duplicate`, `delete`, `restore`, `apply`,
  `deletebackup`, `purgedeleted`, `purge-plugin-data`, `batch-delete`,
  `batch-category`, `compose-preview`, `compose-import`, `backup-create`,
  `backup-lock`, `settings-save`, `backup-location-move`, `create-preview`,
  `zip-export`, `zip-export-preview`, `zip-preview`, `zip-import`,
  `git-clone`, `git-import`, `git-discard`, `import-compare` and
  `backup-settings-save` (`POST` only).
- `batch-delete` and `batch-category` take an `items` JSON list of catalog
  IDs and expected revisions (maximum 50). Delete also requires
  `confirmed:"1"`; each file is backed up before deletion. Category edits take
  `operation` (`add` or `replace`) and a JSON `values` list (at most 30
  single-token paths, 120 bytes each). Values are
  whitespace-separated Category paths such as `MediaApp:Video`; `add` is
  idempotent. Both actions return per-item outcomes and do not roll back
  successful items when another item fails.
- Extra: `validate` (`POST`, returns validation plus the indented `xml`,
  instead of saving) and `preview` (`POST`, returns the XML `apply` would
  write, plus its validation, without writing or backing up). `fields-sync`
  (`POST`) is the UI's live path: it applies one change set to a draft and
  returns the XML and the re-rendered panel, so the editor and the panel are
  always the same document.
- Compose: `compose-preview` takes YAML `source` (up to 1 MiB) and a filename
  `prefix`; it returns independent XML previews, warnings and errors for each
  service. `compose-import` takes the same values plus a JSON `services` list
  of selected service names. Each selected service is created independently
  through the normal validated atomic writer; per-service failures do not
  roll back successful creations. The importer accepts only its documented
  block-YAML subset and never reads `.env` files or host environment values.
- Every mutation requires a valid `csrf_token`; failures return
  `401 UNAUTHORIZED` and change nothing. `preview` writes nothing but is
  `POST`-only too, because it carries the same `fields` payload.
- `get` on a malformed file returns `model: null`, a `malformed-xml`
  validation error and a `parseError` message instead of failing, so the
  editor can offer a repair path. `export` remains byte-exact.
- `activity` returns the newest audit-log entries, re-whitelisted on read
  (`ts`, `action`, `origin`, `filename`, `from_filename`, `profile`,
  `backup`, `revision`, `recovered`). Config values are never logged in the
  first place.
- `backups` still answers for a deleted template: `template` is `null`,
  `deleted` is `true`, and `recoverable` says whether the newest backup
  records the original filename.
- Backup rows include `locked` and `integrity` (`ok`, `corrupt`, or `unknown`).
  Restore refuses a snapshot whose stored full SHA-256 (or legacy filename
  digest) does not match. New snapshots record a full checksum in an adjacent
  metadata file; XML bytes remain unchanged.
- `backup-create` snapshots one editable user template on demand. `backup-lock`
  sets or removes the per-snapshot keep-forever flag. Manual deletion of a
  locked backup and purge of a deleted template require their existing explicit
  confirmations.
- `backup-settings` returns the current local policy and history usage.
  `backup-settings-save` takes `mode` (`count`, `age`, `mixed`, `forever`),
  `count` (1–500), `days` (1–3650), and `confirmed=1`. Saving applies the
  finite policy immediately and reports removed/retained counts and bytes.
  Mixed mode retains the newest N versions **or** versions within D days.
  Every automatic prune retains each template's newest backup and all locked
  versions. A finite policy also observes the 16 MiB flash cap when possible;
  `forever` disables all automatic cleanup.
- `recoverable` lists templates whose file is gone but whose backups remain,
  so a deletion is undone without touching the flash by hand (rule 8).
- `purge-plugin-data` clears the state uninstall deliberately keeps:
  `scope` (`orphans` default, or `all`) and `confirmed=1`. `orphans` removes
  the backups of templates that no longer exist plus the operation log and the
  local settings files; templates that still exist keep every version. `all`
  additionally removes the versions of existing templates, dropping every
  restore point. Template files themselves are never touched. It returns
  `scope`, `templates`, `versions`, `backupBytes`, `files`, `freedBytes`, a
  fresh `summary` and the remaining `rows`. The log file is deleted and not
  rewritten, so `activity` returns an empty list afterwards — anything left
  in it would make the "Recent activity" panel reappear after a reinstall.
- `diff` compares a live template with one selected backup. It accepts only a
  catalog ID and a safe backup name, reads both snapshots, and never writes.
  It returns line operations (`same`, `added`, `removed`) plus counts. If
  either snapshot contains a masked Config, Config `Default` attributes and
  text values are redacted in both sides before diffing. Output is capped at
  600 lines and the response marks truncation.
- `restore` accepts a deleted template: the destination is rebuilt from the
  ID prefix (origin) and the backup name (filename), and the write is
  create-only — it never overwrites a file that has been re-created since.
- `apply` takes `fields`, a JSON change set, and never XML. Groups run in a
  fixed order — `container`, `values`, `attributes`, `remove`, `add`,
  `order` — so a payload is deterministic regardless of key order. Only
  documented `<Container>` children and `<Config>` attributes are accepted
  (AGENTS.md rule 5); anything else is `INVALID_REQUEST`.
- `apply` reuses the request's retained DOM through validation and writing;
  its response model is extracted from the serialized result rather than
  re-reading the template from disk. The temporary-file parse before rename
  remains in place.
- `order` lists Config ids in the wanted sequence. Listed entries move to the
  front in that order and unlisted ones keep their relative position, so an
  up/down control can send the visible order. Only `<Config>` elements move;
  comments, text nodes and unknown elements are never dropped. A duplicate id
  is `INVALID_REQUEST`, an unknown id is `NOT_FOUND`, and an id removed in the
  same payload is skipped.
- `preview` validates a fresh parse of the produced bytes — the same check
  `save` performs — so it cannot promise a write that would be refused. It
  returns `xml`, `valid`, `errors`, `warnings`, `changed` and the current
  `revision`; it creates no backup and changes no file. `xml` is the indented
  form `apply` writes, and `changed` compares against that same normalised
  serialisation, not the raw bytes on flash — otherwise a file that was only
  re-indented would report a change that did not happen.
- `deletebackup` removes one version: `id`, `backup` and `confirmed` (same
  values as `delete`). No revision is involved because the template file is
  not touched. The template must still exist, so the newest backup of a
  deleted template — the thing that makes it recoverable — cannot be dropped
  through this action, and the response echoes the remaining `backups`.
- `purgedeleted` forgets a deleted template: `id` and `confirmed`. It removes
  every backup version (and the now-empty directory) of a template that is
  **gone** from the catalog, and refuses a live template with `INVALID_REQUEST`
  (use `deletebackup` from its own page instead). It returns `versions`,
  `bytes` and the remaining `rows` of the recovery index. This is the other
  half of rule 8 — a delete stays recoverable, and this is how a user chooses
  to give that up.
- `validate` returns `validation`, `summary` and `xml`; `xml` is the indented
  (`formatOutput`) form the editor would write on save, so the source preview
  shows exactly what lands on flash. On a malformed document it returns a
  `malformed-xml` validation result (not a transport error) and no `xml`.
- `list` rows carry a `displayName` derived from the filename (the `my-`
  prefix and `.xml` suffix are dropped), distinct from `name`, which is the
  `<Container><Name>` verbatim. `duplicate` accepts an optional `name`; when
  a name is given (and no `filename`), the filename is derived from it as
  `my-<name>.xml` (sanitised to one safe path segment), so name and filename
  stay in step. When `name` is omitted, the copy keeps a `-copy` filename and
  re-derives its `<Name>` from that filename.

Implemented: every endpoint above. Template-to-template diff is available as
the `template-diff` action; advanced validation settings are implemented as
`validation-settings` / `validation-settings-save`.
XML import is a UI flow (file picker reads locally, then `create` validates
and writes); no separate upload endpoint exists, so no file ever lands in a
temporary server directory.
JSON template import/export and archive (ZIP) packaging are intentionally out
of scope; Unraid XML remains the only template format and it moves one file at
a time.

### Phase 3 API actions

- `backup-settings` and `backup-settings-save`: local backup retention policy.
- `backup-create` and `backup-lock`: manual snapshot and version protection.
- `template-diff`: compare a template ID with a second safe `.xml` filename; masked Config values are redacted.
- `advanced-validation`: return XML Syntax, Schema, Unraid Compatibility and Best Practices findings for a template ID. The compatibility layer adds checks the profile does not make; it does not re-run the profile, so a finding is reported once.
- `validation-settings` and `validation-settings-save`: get/save the four layer toggles, the Best Practices `advisory` or `block` policy **and** the strictness profile (`validationProfile`). The page presents these as one group, so one request carries all of it; `validation-settings` still reads layers and policy only, which is all that file holds. Writes require CSRF; settings use a fixed local plugin config file. The profile lives in `settings.json` and is written by the same action.
- `settings-save`: the New-template defaults group. It writes `defaultAppdataPath` and keeps the stored profile; the profile is edited in the validation group instead of appearing in two places.

### Phase 4 API actions

- `list` also accepts `status` (an enum from `TemplateCatalog::FILTER_STATUSES`)
  and `origin` (`user`/`system`). An unknown value is ignored rather than
  passed through, and the response echoes the filters it actually applied.
- `settings`: the local settings plus the enumerated backup locations (with
  their real paths and whether each is writable) and the allowed profiles.
- `settings-save`: `defaultAppdataPath` and `validationProfile`. The appdata
  path is validated as `/mnt/...` and then only ever written as text.
- `backup-location`: dry run (`location`) — file count, bytes, whether the
  destination exists and is writable.
- `backup-location-move`: `location` + `confirmed=1`. Copies and verifies every
  backup, persists the setting, then removes the old tree. Returns
  `{from,to,files,bytes,removed}`; a failure before the setting is persisted
  leaves the previous location intact.

Validation findings now carry `line` (an integer, or `null` when the finding
cannot be placed), including inside each advanced-validation layer.

## 1. General

The API is local to the Unraid WebGUI plugin. It must use authenticated
same-origin requests, CSRF protection and server-side authorization. The
exact routing mechanism should follow the supported Unraid plugin page
conventions.

Suggested base path: plugin-local API routes. Do not assume a public
REST server is required.

All responses use JSON unless downloading a file.

## 2. Common response

Success:

``` json
{
  "ok": true,
  "data": {},
  "requestId": "opaque-id"
}
```

Failure:

``` json
{
  "ok": false,
  "error": {
    "code": "VALIDATION_FAILED",
    "message": "The template is not valid.",
    "details": []
  },
  "requestId": "opaque-id"
}
```

Never return stack traces or filesystem secrets to the browser.

## 3. Endpoints

### GET /templates

List managed templates.

Response fields: id, filename, name, repository, category, modifiedAt,
validationStatus, configCount, revision.

### POST /templates

Create a template.

Input: safe filename, initial model or approved starter identifier.

### GET /templates/{id}

Return template metadata, parsed model, warnings and revision.

### PUT /templates/{id}

Save an existing template.

Input: revision, document representation, validation profile. Reject
stale revisions with `409 REVISION_CONFLICT`.

### POST /templates/{id}/duplicate

Duplicate a template with a new filename and optional new container
name.

### DELETE /templates/{id}

Delete a template only after confirmation and backup. Never accept an
arbitrary path.

### POST /validate

Validate an XML document or internal model without saving.

### POST /preview

Dry run of `apply`: takes `id` and `fields`, returns the XML that would be
written plus its validation. Nothing is written and no backup is created.

### POST /create-preview

The XML that `create` would write, plus its validation. Takes `xml` and an
optional `fields` change set, so the Create page's field panel and its source
area describe the same document. Nothing is written.

### POST /fields-sync

Apply one field change set to a draft and return both the resulting XML and the
field panel re-rendered from it. Nothing is written and no backup is created.

| Field | Meaning |
| --- | --- |
| `xml` | The XML currently in the editor. |
| `fields` | One change set, in the same shape `apply` accepts. |
| `id` | Optional. When given, a system template yields a read-only panel. |
| `mode` | Optional. `create` renders the panel as the Create page's `<div>`. |

Response: `{ "xml": "…", "panel": "…", "valid": true }`.

This exists so the field panel and the source editor are one document rather
than two views that can drift: the script posts the change the user just made,
writes the returned `xml` into the textarea, and replaces the panel with
`panel`. Because it runs the same `TemplateEditor` an `apply` runs, a change the
panel accepts is exactly a change a save would accept — a refused attribute
fails in the request that made it instead of at Save time.

Config entries are addressed in this payload by **position** (`"#0"`, `"#1"`, …)
as well as by their derived `cfg-…` id. The derived id covers `Name`, `Target`
and order, so it changes when an entry is renamed or moved; a position does not,
which is what makes a Name editable in the panel at all. Both forms address
nothing but a `<Config>` child of the document being edited.

### Compose actions

`compose-preview` and `compose-import` are `POST` actions on the actual API
endpoint. One Compose service becomes one user XML template. The importer
supports image, container name, basic published ports, simple volume strings,
environment mapping/list, privileged and bridge/host/none network mode.
Dependencies and inter-service networking are not recreated. Unsupported
service options and syntax are shown as warnings; a service without an image
cannot be created. The UI displays each proposed filename and generated XML
before the user confirms selected services.

### GET /templates/{id}/export

Download a single XML file, byte-exact — the file on flash, never a
reserialised model. A multi-template archive has its own `zip-export` action
(§3), which is POST because it takes a selection with revisions.

### GET /templates/{id}/backups

List backups for a template.

### POST /templates/{id}/backups

Create a manual backup.

### POST /templates/{id}/backups/{backupId}/restore

Restore a backup after creating a snapshot of the current version.

### POST /templates/{id}/backups/{backupId}/delete

Delete one backup version (`deletebackup`). Requires `confirmed=1`; the
template file is untouched, and only a template that still exists may lose a
version.

### GET /templates/{id}/diff/{backupId}

Compare current version with a backup.

### GET /settings

Return non-secret plugin settings.

### PUT /settings

Update validated settings.

### Phase 4 actions

Full requirements: `docs/PHASE4_REQUIREMENTS.md` §13. They follow the existing
router shape: reads are `GET`, mutations are `POST` with CSRF, batches return
per-item results, and **no action accepts a filesystem path** — a remote path
is a value the scanner produced, and a local target is always resolved through
the catalog.

| Action | Method | Notes |
| --- | --- | --- |
| `zip-export` | POST | Build the archive and return it through the binary transport. |
| `zip-export-preview` | POST | Count and size of what a selection would pack. Writes nothing. |
| `zip-preview` | POST | Analyse a posted archive. Writes nothing. |
| `zip-import` | POST | Import the chosen entries. |
| `git-clone` | POST | Clone a repository into a temporary workspace and classify it. |
| `git-import` | POST | Import the chosen entries, then delete the workspace. |
| `git-discard` | POST | Delete a workspace without importing. |
| `import-compare` | POST | Diff an incoming template against the local file of the same name. |
| `create-preview` | POST | The XML `create` would write, for the Create page. Writes nothing. |

The `repo-*` actions and `share-*` actions of earlier Phase 4 builds no longer
exist. A Git repository is a way to obtain XML files once, not a configured
resource, so there is no `repository.json`, no token on flash, no cache and no
`repo-*` endpoint at all.

### Archive transport

`zip-export` returns `application/zip` with `Content-Disposition: attachment`,
not a JSON envelope. `Endpoint` recognises it by a `zipPath` key, streams the
file and deletes it in a `finally`, so a failed download cannot leave an archive
on the flash drive.

`zip-preview` and `zip-import` take the archive as a **base64 form field**, not
a file upload. This is forced by measurement, not preference: the device's
`upload_max_filesize` is 2 MiB, while `post_max_size` is 8 MiB, so a 4 MiB
archive (≈5.7 MiB base64) fits in a field but not in an upload. The decoded size
is checked against `ZipCodec::MAX_ARCHIVE_BYTES` before libzip sees it.

```jsonc
// zip-export (POST)  items = JSON [{id, revision}]
//   returns the archive itself, not JSON

// zip-export-preview (POST)  items = JSON [{id, revision}]
{ "count": 3, "bytes": 5512 }

// zip-preview (POST)  archive = base64
{ "entries": [
    { "name": "a.xml", "origin": "zip", "size": 1843,
      "class": "new|identical|conflict|invalid|duplicate|unsafe|oversized|unreadable",
      "reason": "", "templateName": "Alpha", "localName": "", "localSize": 0,
      "localModified": 0, "action": "import|skip" }
  ],
  "summary": { "new": 1, "conflict": 1, "identical": 0, "invalid": 0, "…": 0 },
  "rejected": [ { "name": "x.txt", "path": "docs/x.txt", "size": 120, "reason": "Not an XML file." } ],
  "limits": { "entries": 200, "archiveBytes": 4194304, "entryBytes": 2097152, "totalBytes": 8388608 } }

// zip-import (POST)  archive = base64, decisions = JSON [{name, action}]
{ "results": [ { "name": "a.xml", "ok": true, "action": "import",
                 "filename": "a.xml", "revision": "…", "backup": null } ],
  "summary": { "imported": 1, "replaced": 0, "skipped": 1 } }
```

`action` is `import` (New only), `replace` (Conflict only) or `skip`. A decision
naming an entry that is not in the re-read archive is `INVALID_REQUEST`; an
action the entry's class does not permit is refused per item with
`IMPORT_ACTION_NOT_ALLOWED`, never downgraded. Entry bytes are never echoed back
in any response.

### Git transport

```jsonc
// git-clone (POST)  url, branch?, path?, token?
{ "workspace": "ts-import-1a2b3c4d5e6f7a8b",
  "repository": { "url": "https://gitea.example.org/team/templates.git", "branch": "" },
  "entries": [ … same shape as zip-preview entries, origin "git" … ],
  "summary": { "new": 4, "conflict": 1, "…": 0 },
  "skipped": "2 not .xml, 1 too deep",
  "counts": { "scanned": 11, "candidates": 5, "maxDepth": 3 } }

// git-import (POST)  workspace, path?, decisions = JSON [{name, action}]
//   same response shape as zip-import; the workspace is deleted in a finally

// git-discard (POST)  workspace
{ "removed": true }

// import-compare (POST)  name, and either archive=<base64> or workspace=…
{ "filename": "a.xml", "lines": [ { "type": "added|removed|same", "text": "…" } ],
  "added": 2, "removed": 1, "truncated": false, "redacted": false }
```

`workspace` is an opaque id validated against the exact shape
`ts-import-<16 hex>` and resolved under one fixed root, so a request cannot name
a directory of its choosing. The clone is kept between `git-clone` and
`git-import` because the user has not chosen anything yet — and deleted by both
`git-import` and `git-discard`, plus a sweep that removes workspaces whose
marker is older than the TTL. `GitUrlPolicy` accepts `https` only and refuses
userinfo, a query string, a non-443 port and any `ext::` transport.

## 4. Security requirements

-   Every state-changing request requires CSRF validation.
-   Every endpoint checks user authorization.
-   Template IDs resolve through server-side catalog entries.
-   No endpoint accepts an unrestricted destination path.
-   Uploads are size-limited and content-validated.
-   Responses must not expose secret values unnecessarily.
-   Audit logs must redact sensitive values.

## 5. Error codes

-   `INVALID_REQUEST`
-   `UNAUTHORIZED`
-   `FORBIDDEN`
-   `NOT_FOUND`
-   `VALIDATION_FAILED`
-   `REVISION_CONFLICT`
-   `PATH_NOT_ALLOWED`
-   `BACKUP_FAILED`
-   `WRITE_FAILED`
-   `RESTORE_FAILED`
-   `IMPORT_UNSUPPORTED`
-   `INTERNAL_ERROR`

Phase 4 adds:

-   `AUTH_FAILED` — the token was rejected. Configuration is kept; writes are
    disabled.
-   `AUTH_REQUIRED` — the repository needs a credential that is not configured.
-   `REPOSITORY_UNAVAILABLE` — 404 on the repository: deleted, private, or
    invisible to this token. The message names all three possibilities.
-   `BRANCH_NOT_FOUND` — the tree endpoint answered 404, so the branch or tag
    does not exist. Deliberately distinct from `REPOSITORY_UNAVAILABLE`: the
    repository answered fine one call earlier, and conflating them sends the user
    looking for a permission problem they do not have. Measured on 7.4.1, where a
    `master` repository scanned at `main` reported "may be private".
-   `RATE_LIMITED` — quota exhausted. `details.reset` is the epoch second the
    limit lifts; where a stale snapshot exists the scan succeeds anyway and
    reports `source: "stale"` instead of an error.
-   `RESPONSE_TOO_LARGE` — an upstream body exceeded the 2 MiB cap mid-stream.
-   `NETWORK_UNAVAILABLE` — the host could not be reached, or answered 5xx.
    Mapped to HTTP 502: the plugin worked, the upstream did not.
-   `CONFLICT` — the remote moved under a write (Phase 4.4).
-   `REMOTE_CHANGED` — the remote file moved between the diff and the write.
-   `REMOTE_WRITE_FORBIDDEN` — write permission was not verified.
-   `ARCHIVE_TOO_LARGE`, `ARCHIVE_TOO_MANY_ENTRIES`, `ARCHIVE_ENTRY_UNSAFE`,
    `ARCHIVE_DUPLICATE_NAME`
-   `IMPORT_ACTION_NOT_ALLOWED` — the requested action does not match the
    entry's class (e.g. `import` on a conflict). Reported per item; the other
    entries in the same batch still proceed.

Implemented so far: `ARCHIVE_TOO_LARGE`, `ARCHIVE_TOO_MANY_ENTRIES`,
`ARCHIVE_DUPLICATE_NAME`, `IMPORT_ACTION_NOT_ALLOWED` (Phase 4.1) and
`AUTH_FAILED`, `BRANCH_NOT_FOUND`, `REPOSITORY_UNAVAILABLE`, `RATE_LIMITED`,
`RESPONSE_TOO_LARGE`, `NETWORK_UNAVAILABLE` (Phase 4.2). `URL_NOT_ALLOWED` is
not emitted: a refused URL is `INVALID_REQUEST` with a `details.reason` of
`url-scheme`, `url-userinfo`, `url-private`, `url-resolve`, `url-port`,
`url-query`, `url-length` or `url-host`, which is more specific than one code
and needs no second mapping table in the UI.

The rest belong to the write path and the update checker and are not emitted
yet.

## 6. Concurrency

Each template response includes a revision token, preferably SHA-256 of
the source file. Save operations compare the submitted revision with the
current file hash. If different, reject the write and require reload or
explicit conflict resolution.
