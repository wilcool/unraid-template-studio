# UI and Interaction Specification

## 0. Implementation status (2026-12-05)

Single menu entry, three server-rendered views:

| View | URL | Contents |
| --- | --- | --- |
| Templates (dashboard + list) | `?view=list` | counts, search, origin/status badges, per-row Edit/Duplicate/Download/Delete, recent activity |
| Editor (source mode) | `?view=edit&id=…` | read-only summary, XML textarea, Save/Validate/Duplicate/Download, backup list with Restore; malformed files open as raw source for repair |
| New template | `?view=new` | optional `.xml` import picker (read locally, then Create), filename + starter XML |
| Diagnostics | `?view=diagnostics` | Phase 0 environment/parse diagnostics |

Progressive enhancement: list, summary, activity and XML render without
JavaScript; save, create, duplicate, delete and restore require it (and CSRF).

Not built: visual builder (Phase 2), field-level forms, ZIP export,
undo/redo, multi-select batch actions. Sections 4+ describe the target design.

## 1. Design principles

-   Follow Unraid WebGUI visual conventions.
-   Keep primary actions obvious.
-   Use progressive disclosure for advanced properties.
-   Provide clear validation and save states.
-   Avoid excessive modal dialogs.
-   Ensure all destructive actions require confirmation.

## 2. Navigation

1.  Dashboard
2.  Templates
3.  Builder
4.  Backups
5.  Settings

Builder and XML Editor should be two modes of one workspace.

## 3. Dashboard

Show: - Total managed templates - Valid templates - Invalid templates -
Recent modifications - Recent operations - Quick actions: New Template,
Import XML, Validate All, Backup All

Do not show misleading health metrics; only report facts derived from
local files.

## 4. Template list

Columns: - Name - Repository - Category - Config count - Validation
status - Last modified - Actions

Actions: - Edit - Duplicate - Validate - Export - View XML - Backup -
Delete

Search should match filename, template name and repository. Filters
should include validation status and category when available.

## 5. Builder workspace

### Basic information section

-   Template filename
-   Container name
-   Repository
-   Registry
-   Network
-   Privileged
-   Overview
-   Category
-   Support URL
-   Project URL
-   WebUI

### Config list

Each row shows drag handle, name, type, target, visibility and actions.

### Field editor

Common properties: - Name - Target - Default - Mode - Description -
Type - Display - Required - Mask

Only show properties relevant to the selected field type, but preserve
hidden/unknown attributes.

### Ordering

Drag-and-drop order must match serialized Config order. Provide
keyboard-accessible move up/down actions.

## 6. XML source mode

Use a locally bundled, version-pinned CodeMirror 6 build. Provide: - XML
syntax highlighting - Line numbers - Formatting - Parse diagnostics -
Find - Dirty-state indicator

Monaco is an alternative but has a larger asset footprint. Select one
editor for MVP.

## 7. Preview mode

Show a read-only approximation of the template form. Clearly label it as
a preview; only native Unraid Docker Manager can confirm final rendering
and behavior.

## 8. Save behavior

States: - Clean - Dirty - Validating - Saving - Saved - Failed -
Conflict

Save must not proceed if XML is malformed. Semantic warnings may be
allowed according to the selected validation profile. Show a diff or
summary before overwriting when useful.

## 9. Masked fields

Masked values must be obscured in UI summaries and logs. Reveal
controls, if ever provided, must be explicit and permission-checked.
Mask does not imply encryption.

## 10. Responsive behavior

Prioritize desktop layouts used by Unraid administrators. On narrower
viewports, stack the builder and properties panel. Do not make
drag-and-drop the only way to reorder fields.
