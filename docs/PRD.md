# Product Requirements Document

## 1. Product summary

Unraid Template Studio is a native Unraid plugin that provides a visual
management experience for Docker container templates. It reduces manual
XML editing while keeping generated templates compatible with Unraid
Docker Manager.

## 2. Problem statement

Unraid's built-in template workflow is functional but limited for users
who maintain many templates or need repeatable configuration. Users may
need to edit XML manually to control defaults, field order, advanced
visibility, masking, metadata, and WebUI configuration. Importing
Compose definitions also requires manual interpretation.

## 3. Product goals

1.  Create, inspect, edit, duplicate, validate, import, export and back
    up user templates.
2.  Provide a visual form builder and source XML editor backed by one
    shared model.
3.  Preserve existing XML content, including elements not understood by
    the current version.
4.  Prevent accidental data loss through backups, validation and atomic
    writes.
5.  Operate offline for core template management.

## 4. Non-goals

-   Container lifecycle management.
-   Container image pulling or updating.
-   Docker Socket access.
-   Editing Unraid system/core files.
-   Replacing the native Docker page.
-   Guaranteeing compatibility with every third-party template
    extension.
-   Full fidelity conversion of every Docker Compose feature in MVP.

## 5. Personas

### Home-lab administrator

Maintains multiple Docker containers and wants consistent defaults and
repeatable templates.

### Template author

Creates templates for personal use or sharing and needs control over
fields, descriptions, visibility and XML output.

### Advanced user

Needs direct XML editing and must retain uncommon or vendor-specific XML
content.

## 6. Information architecture

-   Dashboard
-   Templates
-   Template Builder
-   XML Editor
-   Import / Export
-   Backups
-   Settings

The MVP may combine XML Editor and Builder into a single editor
workspace.

## 7. Functional requirements

### FR-001 Template discovery

The plugin shall list XML files in the configured user-template
directory. It shall show filename, template name, repository, category
when available, last modified time and parse status. The configuration
count is shown in the editor's summary for the template being looked at;
it was removed from the list by user request because the column cost
width without informing a choice (see the status table in §10.1).

### FR-002 Search and filter

Users shall be able to search by template name, container name,
repository and filename, and filter by validation status.

### FR-003 Create

Users shall be able to create a template from a blank template or a
built-in starter. Required fields must be validated before save.

### FR-004 Edit

Users shall be able to edit supported metadata and Config entries.
Existing unknown nodes and attributes must be retained.

### FR-005 Duplicate

Users shall be able to duplicate a template with a new filename and
optionally a new container name. The original must remain unchanged.

### FR-006 Delete

Delete must require explicit confirmation and create a recoverable
backup first. The plugin must only delete files inside its allowed
user-template directory.

### FR-007 Visual Builder

Users shall be able to add, edit, remove, duplicate and reorder
supported Config entries: Path, Port, Variable and Device.

### FR-008 Field presentation

Users shall be able to configure Display, Required, Mask, Default, Mode
and Description where supported by the target Unraid template format.

### FR-009 XML source editor

Users shall be able to view and edit XML with syntax highlighting,
formatting, line numbers and parse diagnostics.

### FR-010 Bidirectional editing

Visual and source modes shall operate on a shared document state.
Switching modes must not silently discard changes. Unsupported XML
structures must be preserved or trigger source-only mode.

### FR-011 Validation

The plugin shall perform XML well-formedness checks and configurable
semantic checks. Validation messages shall include severity, message and
location where available.

### FR-012 Import XML

Users shall be able to upload or paste XML. The plugin shall validate
the document and show a preview before writing it to the managed
directory.

### FR-013 Export XML

Users shall be able to download an individual template as a single `.xml`
file. Within the MVP, XML is the only export format: a download is always one
template and never a package of several. (Phase 4 adds a separate ZIP bundle
feature for moving *sets* of templates; it does not change FR-013. See
`docs/PHASE4_REQUIREMENTS.md` §10.)

### FR-014 Backup

The plugin shall create a backup before modifications and deletion.
Users shall be able to create manual backups and restore a selected
version.

### FR-015 Diff

Users shall be able to compare the current template with a backup or
another template.

### FR-016 Audit log

The plugin shall record timestamp, operation, template identifier,
outcome and a concise reason. Secrets and full sensitive values must not
be logged.

### FR-017 Settings

Users shall be able to configure backup retention, backup location,
default appdata path and validation strictness.

### FR-018 Compose import (Phase 3)

The plugin may parse Docker Compose YAML and map supported fields to
template fields. Unsupported constructs must be reported and never
silently discarded.

## 8. UX requirements

-   Destructive actions require confirmation.
-   Save status is visible: clean, dirty, saving, saved, failed,
    conflict.
-   Validation errors are actionable and link to the relevant field or
    XML line.
-   Advanced fields are visually distinguished.
-   Masked values are never revealed in list previews or logs.
-   The editor must work at common Unraid desktop viewport sizes.
-   Keyboard navigation and accessible labels are required.

## 9. Non-functional requirements

-   Core features work without Internet access.
-   No database required in MVP.
-   No privileged Docker access.
-   File writes are atomic where the filesystem permits.
-   Large or malformed XML must not freeze the UI.
-   All backend operations enforce authorization and path restrictions.
-   Plugin should degrade safely when the Unraid version is unsupported.

## 10. MVP scope

Included: - Template list/search - Create/edit/duplicate/delete - Visual
builder for Path, Port, Variable and Device - XML source editor - XML
syntax and baseline semantic validation - Import/export XML - Automatic
and manual backups - Restore and basic diff - Settings

Excluded: - Compose conversion - Community Apps publishing - Container
lifecycle operations - Remote multi-host management

Two exclusions from the MVP list have since been taken up in Phase 4, and the
reasons are recorded here so this list is not read as still current:

- **GitHub synchronization** is Phase 4 scope, not out of scope. See
  `docs/PHASE4_REQUIREMENTS.md`.
- **Archive (ZIP) import or export** was excluded because the MVP requirement
  was "export *this* template", where an archive around one file adds a format
  and a step for no benefit. Phase 4's requirement is different: move *a set*
  of templates between servers. That is the one case where an archive pays
  off, so Phase 4 adds it back, narrowed to a plain ZIP of XML files with no
  manifest and no network. The MVP itself still exports one file at a time.

### 10.1 Requirement status (2026-12-06)

Every FR below is implemented and covered by an automated suite; the
on-device record is `docs/DEVICE_TEST_7.4.1.md`.

| Requirement | Where it lives |
| --- | --- |
| FR-001 discovery (name, repository, category, status, modified) | list view columns; the config count lives in the editor's row summary, not in the list |
| FR-002 search and filter by status | toolbar selects + `TemplateCatalog::FILTER_STATUSES` |
| FR-003/004/005/006 create, edit, duplicate, delete | `TemplateWriter`, revision-checked |
| FR-007 visual builder incl. copy and reorder | field editor; drag + up/down; a copy is placed below its source |
| FR-008 Display/Required/Mask/Mode per type | field editor, type-specific visibility |
| FR-009 source editor with highlighting, line numbers, diagnostics | `ts-code` editor + `TemplateDocument::lineFor()`; previews repeat the gutter |
| FR-010 shared document, source-only fallback | `PageView` + `TemplateEditor` |
| FR-011 validation with severity and location | `TemplateValidator`: one profile pass, plus four layers that add to it without restating it |
| FR-012 import with preview | New template page |
| FR-013 single-file export | `export` action (no archive) |
| FR-014 backup and restore | `BackupManager` |
| FR-015 diff vs backup or another template | `TemplateDiff` |
| FR-016 audit log without values | `AuditLog` + activity panel |
| FR-017 settings | `SettingsStore`: appdata prefix, backup location, strictness, retention |
| FR-018 Compose import | `ComposeImporter` |

## 11. Success metrics

-   A user can create and save a valid simple template without editing
    XML manually.
-   Import → edit → export retains supported and unknown XML content.
-   Failed saves never truncate the original file.
-   Every destructive operation is recoverable from a backup.
-   The generated template is recognized by the native Unraid Add
    Container workflow on each supported test version.
