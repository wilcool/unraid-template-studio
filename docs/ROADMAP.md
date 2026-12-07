# Roadmap and Acceptance Criteria

## Phase 0 --- Discovery and compatibility spike

Deliverables: - Identify supported Unraid versions. - Inspect native
user-template examples from each target version. - Confirm plugin page
integration and authorization conventions. - Confirm PHP extensions and
runtime capabilities. - Build XML fixture corpus.

Exit criteria: - A minimal PLG installs and uninstalls cleanly on a test
system. - Plugin page loads without modifying core Unraid files. -
User-template directory is correctly identified and permission-tested.

## Phase 1 --- MVP Template Manager

Status (2026-12-05): Phase 1 is implemented end to end and verified on a real
Unraid 7.4.1 server — install, upgrade, uninstall, page rendering through
Unraid's own pipeline, both JSON entry points and CSRF with the live token.
Not yet verified: a logged-in browser click-through, the Add Container
selector, multi-network templates (A4). See `docs/DEVICE_TEST_7.4.1.md`.

| Feature | Status |
| --- | --- |
| Filesystem adapter (allowlist, containment, atomic write) | done |
| Catalog: list, search, origin tagging, stable ID, revision | done (service) |
| Parser / serializer with unknown-node preservation | done |
| Syntax + semantic validation (basic/compatibility/strict) | done |
| Automatic/manual backup, retention, restore, restore-after-delete | done (service + UI) |
| Create / edit / duplicate / delete with revision checks | done (service + UI) |
| Operation log with secret redaction | done (service + recent-activity panel) |
| Dashboard counts, list UI, search, status/origin filters | done |
| Source-mode editor with line numbers, highlighting, validate/save, malformed-file recovery | done |
| JSON API (list/get/export/validate/backups/activity/recoverable/create/save/duplicate/delete/restore) | done |
| XML import (file picker → create) and single-file export | done |
| Visual builder, diff, batch ops | done in Phase 2/3 (see below) |

Features: - Dashboard (counts, recent changes, quick actions) - List and
search templates - Read-only listing of system templates with origin
tagging - Create, edit, duplicate and delete - XML
import/export - Syntax validation - Basic semantic validation -
Automatic/manual backup - Restore - Operation log

Acceptance: - Create a basic template and see it in the native Add
Container template picker. - Edit a template without losing unknown
nodes. - Invalid XML cannot overwrite a valid original. - Delete creates
a backup. - Restore returns the exact previous file content. - Exported
XML can be imported again. - Round-trip test passes on the whole
fixture corpus: parse -> model -> serialize -> parse -> model, with
byte-level differences limited to known-normalized constructs.

## Phase 2 --- Visual Builder

Status (2026-12-05): the field editor is implemented as a change-set editor —
the browser sends fields, never XML, and the server edits the retained DOM
through the same validate → backup → temp → rename pipeline with revision
checks. Verified on Unraid 7.4.1 (`tests/dev-harness/ts-phase2.php`).

| Feature | Status |
| --- | --- |
| Basic metadata form (Name, Repository, Network, Icon, WebUI, Description) | done |
| Path, Port, Variable and Device entries: add (queued, repeatable), **copy**, remove, edit | done |
| Field ordering (up/down buttons **and** drag, order persisted) | done |
| Display, Required, Mask, Mode, Type properties | done |
| Preview (dry run of the change set, with validation) | done (file preview, not the Unraid form) |
| Source editor alongside the form, sharing one document | done |
| Undo/redo | done for the unsaved field-editor draft (bounded in-memory history); source XML keeps native browser editing history |
| Field-type-specific forms (only relevant properties shown) | done — Mode is shown for Path/Port/Device and Mask for Variable; hidden values remain in the form and untouched in XML |

Features: - Basic metadata form - Path, Port, Variable and Device
fields - Field ordering - Display, Required and Mask properties - Source
editor - Preview - Shared model and undo/redo

Acceptance: - Visual edits serialize to correct XML for the test
corpus. - Source edits appear in visual mode when supported. - Unknown
XML content survives round-trip. - Unsupported structures trigger a
warning or source-only mode. - Field ordering is preserved.

Acceptance status (2026-12-05):

| Criterion | Status |
| --- | --- |
| Visual edits serialize to correct XML | done — `tests/suites/editor.php`, `api.php` |
| Source edits appear in visual mode | done — both modes read the same document on each request |
| Unknown XML survives round-trip | done — comments, PIs, unknown elements and attributes asserted after edits, reordering and removal |
| Unsupported structures warn or fall back to source-only | done — `isSourceOnly()` disables structural edits and the UI says so |
| Field ordering is preserved | done — `order` group plus on-device check |

## Phase 3 --- Advanced workflows

Status (2026-12-06): Compose import, backup comparison, batch Category/delete
operations, backup retention, template-to-template comparison and configurable
Advanced Validation are implemented. JSON template import/export is cancelled
so Unraid XML remains the sole template format, and archive (ZIP) import/export
is withdrawn for the same reason — one template is one `.xml` file.

| Feature | Status |
| --- | --- |
| Compare a template with one of its backups | done (read-only API + editor dialog) |
| Compose import with unsupported-construct reporting | done (bounded YAML subset, preview, per-service create) |
| JSON template import/export | cancelled (XML remains the sole template format) |
| Template-to-template diff | done (bounded, masked values redacted) |
| Batch delete and Category label add/replace | done (per-file outcomes, revision checks and backups) |
| Validation settings | done (one group: strictness profile, four additional layers, Best practices advisory or blocking; layers add to the profile instead of restating it) |
| Backup retention settings | done (count/age/mixed/forever, manual snapshots, lock and integrity checks) |
| FR-002 status/origin filtering | done (list cards are filter links, toolbar selects, filters survive paging) |
| FR-007 copying a Config entry | done (clone in the browser, written through the same `add` path; `new:<n>` order tokens place the copy below its source) |
| FR-009 line numbers and highlighting | done (gutter + painted layer behind the textarea; findings link to their line) |
| FR-017 local settings | done (appdata prefix, enumerated backup location with a verified move, validation strictness) |
| UX §8 save state | done (clean/dirty/saving/saved/failed/conflict; conflict kept distinct) |
| Archive (ZIP) import/export | withdrawn from the MVP (XML is the only format; see PRD FR-013). **Reinstated in Phase 4** for sets of templates — see the Phase 4 section below. |

Features: - Compose import - XML diff - Batch
operations - Advanced validation profiles - Backup retention settings

Acceptance: - Unsupported Compose constructs are reported, not silently
dropped. - Batch operations
provide per-file outcomes. - Diff identifies meaningful changes while
redacting masked values. JSON remains out of scope; within the MVP, XML is the
sole template format, exported one file at a time (no archive packaging).

Compose import emits a separate XML template for each service. It does not
model service dependencies or shared networks. The currently supported YAML
subset is intentionally bounded to block mappings/lists with simple scalars;
flow collections, anchors, aliases and multiline values are rejected or
reported. Preview displays warnings for unsupported service options, variable
interpolation, host path caveats and network/dependency behavior. No YAML
library, `.env` file access, database, or background service is required.

### Batch operations

The initial batch scope is limited to user templates:

- **Batch delete:** select multiple templates and confirm once. Back up each
  template before deleting it.
- **Replace Category labels:** replace each selected template's `<Category>`
  values with the supplied set.
- **Add Category labels:** add supplied values to the existing `<Category>`
  list. Adding an existing value is idempotent.

The XML `<Category>` element remains the source of truth. It contains a
whitespace-separated list of category paths; a colon is part of a category
path (for example, `MediaApp:Video`) and must not be used as the token
separator. Do not invent a separate tag store. Preserve unrelated XML and
comments. Check writable origin and expected revision per
file, and return an independent result for every item. Successful items are
not rolled back when another item fails. Requests contain catalog IDs,
revisions and category changes, never filesystem paths or template XML.

### Advanced Validation

Report four independently identifiable layers. XML Syntax errors and
documented Schema violations block writes. Unraid Compatibility errors block
writes; Best Practices findings are warnings by default.

| Layer | Checks |
| --- | --- |
| XML Syntax | Well-formed XML, supported encoding and safe parser settings (XXE and network resolution disabled) |
| Schema | Root and known-node placement/cardinality, documented element types and value shapes; unknown constructs are preserved and are not rejected solely because they are unknown |
| Unraid Compatibility | Required template fields, non-empty Name and Repository where required (without online registry lookups), documented Port/Path forms, supported Network values for the target Unraid version |
| Best Practices | Duplicate host ports, duplicate container paths, duplicate environment-variable names, invalid Network values, missing important configuration, privileged mode, `latest` image tags and path-permission concerns |

For Port entries, validate provided port values and ranges. For Path entries,
check required mapping fields and container-path shape. Do not test host-path
existence or permissions; report only safe, explainable heuristics.

Each finding includes layer, severity, code and affected field; messages never
include secret values. Back rules with verified Unraid documentation and
fixtures. Detect duplicate host ports with protocol-aware comparisons.
Path-permission findings are advisory heuristics only: never probe arbitrary host
paths, change permissions or access Docker. Initial settings may toggle layers
and warning policy. User-authored rules are deferred to a later phase.

### Backup Retention

Implemented: count, age, mixed and keep-forever policies, with a manual
protection lock for important versions. Defaults keep the newest 20 versions
or versions within 30 days. Policy settings and per-version checksums/locks
are persisted separately from immutable backup XML; no database or background
service is introduced. Mixed retention keeps a backup if it is among the
newest N **or** is within D days; prune only when it is outside both windows.
Keep-forever disables automatic pruning. Locked backups are never
automatically deleted. Finite policies also observe the existing 16 MiB flash
cap when possible, while protecting every newest backup. If locked or newest
versions exceed the cap, they are retained and the Settings page reports the
overage.

Automatic backup before every overwrite, delete and restore remains in place.
The editor supports manual backup creation, history viewing, restore of a
chosen version, automatic pruning and integrity verification. New backups
store a full SHA-256 beside the XML; legacy backups are checked against the
short digest in their filenames. A mismatch blocks restore and is shown in the
history. Automatic pruning never deletes the newest backup in any template
directory, which preserves the only recovery version of a deleted template.
Removing a locked backup or purging its template requires a separate explicit
user action.

### Remaining acceptance criteria

- Unsupported Compose constructs are reported, not silently dropped.
- Batch results identify changed, failed and skipped templates with a reason;
  stale revisions leave that template untouched.
- Validation separates the profile's findings from the additional layers, so
  one problem is reported once, and distinguishes blocking errors from
  advisory warnings.

## Phase 4 — Template import and export

Full requirements: `docs/PHASE4_REQUIREMENTS.md` (revision 3.0). That document
is the baseline; this section records scope and the acceptance bar.

Delivery status:

| Step | Scope | State |
| --- | --- | --- |
| 4.1 | Add Template chooser; Compose and `.xml` modes rehomed | **done** |
| 4.2 | ZIP import, ZIP bulk export | **done** |
| 4.3 | Git import (clone, scan, decide, forget) | **done** (clone machinery verified against a local repository; a remote host on a device is still outstanding) |
| 4.4 | Create Manually on the editor's own form | **done** |
| — | Repository page, share page, update checks, upload/sync | **withdrawn**, see §0 of the requirements |

Scope:

- **One way in.** `?view=new` is a chooser: Compose, existing `.xml`, ZIP, Git,
  manual. Each mode is one panel with a back link, not a section of a form.
- **One pipeline.** ZIP and Git produce candidates; validation, duplicate
  detection, conflict decisions and the atomic write are one implementation.
- **Create and Edit share one form**, so a field that can be edited can also be
  created.
- **Bulk export** in the template list: a plain ZIP of `.xml` files, no
  manifest.

Also of note:

- **The withdrawn revision 2.0 is not coming back.** It configured a primary
  GitHub repository, cached its tree and stored a token on flash. A shallow
  `git clone` has no hourly quota and works against GitLab, Gitea and Forgejo,
  and none of it needs to persist between requests.
- **Community Apps publishing assistance is not in scope.** CA metadata
  validation is a repository-time check that `.github/workflows/ci.yml` already
  runs; exposing it as a per-user button would let every user re-run a check
  that cannot change anything.

Acceptance: - Imported content is reviewed before a local overwrite; nothing
is overwritten without a per-file decision, and a replace keeps a backup. -
No credential is stored. A Git token is used for one clone and forgotten: not
in the URL, not in argv, not in `.git/config`, not in a log line. - A cloned
repository cannot run a script: hooks are disabled, submodules are not
recursed, and only https is a permitted transport. - A temporary workspace
never outlives its import, and a crash is covered by a TTL sweep. - No token in
logs, in the page, or in API responses. - **No action, no network request.**
Opening any page issues no outbound request; only the Clone button does, and
there is no background polling and no timer anywhere. - Every clone URL is
`https`-only and a value that could become an option or a shell argument is
refused before it reaches argv. - Importing a template never touches a running
container.

## MVP Definition of Done

-   [ ] PLG installs and uninstalls on supported test versions.
-   [ ] Plugin page follows Unraid authentication conventions.
-   [ ] Template CRUD works only inside the allowlisted directory.
-   [ ] XML parser disables external entity resolution.
-   [ ] Unknown XML content is preserved or editing is restricted
    safely.
-   [ ] Save uses backup, revision check and atomic replacement.
-   [ ] XML import/export round-trip tests pass.
-   [ ] Visual and source modes share one document state.
-   [ ] Masked values are redacted from logs.
-   [ ] Native Add Container recognizes generated test templates.
-   [ ] No Docker Socket or container lifecycle permissions are
    required.
-   [ ] Documentation and license notices are included.

## Test matrix

Test at minimum: - Each supported Unraid version - Empty template -
Path-only template - Port-only template - Variable-only template -
Device mapping - Multiple Config entries - Unknown elements and
attributes - Comments and namespaces - Malformed XML - Large XML -
Duplicate filename - Concurrent modification - Disk full / permission
denied - Backup restore - Malicious XML fixtures
