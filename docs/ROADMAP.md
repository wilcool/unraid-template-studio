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
| Dashboard counts, list UI, search | done (basic) |
| Source-mode editor with validate/save, malformed-file recovery | done |
| JSON API (list/get/export/validate/backups/activity/recoverable/create/save/duplicate/delete/restore) | done |
| XML import (file picker → create) and single-file export | done |
| Visual builder, ZIP export, diff, batch ops | not built |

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
| Path, Port, Variable and Device entries: add (queued, repeatable), remove, edit | done |
| Field ordering (up/down, order persisted) | done |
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

Status (2026-12-05): the first vertical slice is implemented: compare a live
template with a selected backup from the editor. The bounded line diff keeps
unknown XML visible and redacts Config defaults/text in both snapshots when
either version contains a masked entry. Remaining Phase 3 work is listed
below.

| Feature | Status |
| --- | --- |
| Compare a template with one of its backups | done (read-only API + editor dialog) |
| Compose import with unsupported-construct reporting | not built |
| JSON import/export | done (versioned, lossless source package) |
| Template-to-template diff | not built |
| Batch operations with per-file outcomes | not built |
| Advanced validation settings | not built |
| Backup retention settings | not built |

Features: - Compose import - JSON import/export - XML diff - Batch
operations - Advanced validation profiles - Backup retention settings

Acceptance: - Unsupported Compose constructs are reported, not silently
dropped. - ZIP import rejects traversal attempts. - Batch operations
provide per-file outcomes. - Diff identifies meaningful changes while
redacting masked values. JSON packages carry exact source XML, so unknown XML
nodes, attributes, comments and namespaces survive export and reimport.

## Phase 4 --- Ecosystem

Features: - Git repository integration - Multiple template sources -
Update checks - Share/export bundles - Community Apps publishing
assistance

Acceptance: - Remote repository content is staged and reviewed before
local overwrite. - Credentials are not stored in plaintext. - Network
operations are optional and disabled by default.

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
denied - Backup restore - Malicious XML and ZIP fixtures
