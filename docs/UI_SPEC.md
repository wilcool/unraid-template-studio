# UI and Interaction Specification

## 0. Implementation status (2026-12-05)

Single menu entry, three server-rendered views:

| View | URL | Contents |
| --- | --- | --- |
| Templates (dashboard + list) | `?view=list` | counts (each card also links to the filter it counts), search, content-sized status and origin filters, origin/status badges, Category column, per-row Edit/Duplicate/Download/Delete (one style, wrapping two per row inside a column sized so the panel never overflows), recent activity; the list and activity panel are paged at 20 rows with Previous/Next, and the active filters survive paging |
| Editor (source mode) | `?view=edit&id=…` | read-only summary, save-state badge, XML editor with a line-number gutter and highlighting, Save/Format XML/Preview source XML/Advanced validation/Compare, backup list with Compare/Restore/Delete-one-version; malformed files open as raw source for repair |
| Editor (fields mode) | same page | container fields, one collapsible card per Config entry (Type/Target/Mode/Default/Description/Display/Required/Mask), drag or move up/down, copy (placed below its source), remove, Add an entry, Preview, Apply fields |
| New template | `?view=new` | optional `.xml` import picker (read locally, then Create), filename + starter XML whose Appdata default follows the configured prefix |
| Settings | `?view=settings` | four titled groups: Validation (strictness + additional layers + Best practices severity, one save), Templates (appdata prefix), Backups (retention policy, location and history move), Plugin data (clear with stated consequences) |
| Diagnostics | `?view=diagnostics` | Phase 0 environment/parse diagnostics |

Progressive enhancement: list, summary, activity, XML and the fields form
render without JavaScript; save, create, duplicate, delete, restore,
deletebackup, purgedeleted, apply, preview and field reordering require it
(and CSRF).
Successful mutations return to the list with a notice banner
(`?view=list&notice=saved|applied|restored`) instead of reloading in place.
The plugin installs a 128×128 PNG icon that both `.page` headers and the
`.plg` reference, so the Plugins row and Tools card are branded.

## Phase 3 workflows

- The template list supports batch delete and Category-label
  replacement/addition for editable user templates on the current page. The
  confirmation names the selected templates; results show success or failure
  per file.
- Advanced Validation settings expose XML Syntax, Schema, Unraid Compatibility
  and Best Practices as separate layers. Each finding shows severity and the
  affected field; Best Practices are advisory by default and can be set to block
  writes. The editor can compare the current template with another template by
  its filename; masked Config values are redacted.
- Backup settings choose count, age, mixed or keep-forever retention. Mixed
  keeps the newest N versions or versions within D days. Backup history offers
  manual snapshot, restore, lock/unlock and integrity status. Locked versions
  and the unique recovery version are excluded from automatic pruning.

The list shows a **display name** derived from the filename: the `my-` prefix
and `.xml` suffix are dropped, so `my-mi-gpt-copy.xml` reads "mi-gpt-copy".
This is independent of the `<Container><Name>` inside the file (which the
editor title still shows verbatim), so a duplicate that forgot to update its
name is still recognisable in the list. Duplicate opens an in-page dialog
where the copy's container name can be set before it is written; the filename
then follows as `my-<name>.xml` (sanitised), so naming a copy `mi-gpt-copy222`
lands on `my-mi-gpt-copy222.xml`. Without a name, the copy keeps a `-copy`
filename and re-derives its `<Name>` from it.

Source XML has a **Preview** button that parses the textarea and shows the
indented XML a save would write, plus the full validation result, without
writing. Save parses and validates before writing, and a malformed file is
refused there with the concrete error/warning list shown next to the buttons
(not just a one-line message).

The **Deleted templates** panel has both Restore and a Delete action; the
latter (`purgedeleted`) drops every backup of a deleted template so flash
space can be reclaimed once a restore is no longer wanted.

Each backup row can compare that snapshot with the current template. The
read-only dialog shows added and removed XML lines, preserves unknown XML for
inspection, and redacts Config defaults and text when either version contains
a masked Config entry.

Not built: the read-only form approximation in §7 and CodeMirror-class
source editing (the shipped editor has line numbers, XML highlighting and
line-targeted findings, but no code folding, bracket matching or multi-cursor).
Archive (ZIP) import and export are out of scope by design — XML is the only
template format and it moves one file at a time. Sections 4+ describe the
target design; where the implementation is narrower it is noted at the
section.

Two implementation notes that are easy to undo by accident:

- The source editor's `<textarea>` keeps the caret, selection, undo stack and
  form submission, and its own glyphs are transparent so the painted layer
  shows through. A theme rule that fills a focused textarea (Unraid ships one)
  would hide the painted text the moment the user starts typing, so the
  transparent background is re-asserted and focus is drawn on the frame.
- Every preview that shows XML (field preview, source preview) renders a
  line-number gutter, and a finding inside a preview links to its line. A
  preview without numbers forces the reader to count lines by hand, which is
  the whole thing the number was meant to save.

Settings is four groups, not a flat list: Validation (strictness, the
additional layers, Best practices severity — one save), Templates (appdata
prefix), Backups (retention, location and move), Plugin data (forget, with the
consequences stated). Strictness and the layers sit together because they are
one decision: the first says how strict the main pass is, the second says which
extra passes run on top of it.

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

### New template: Compose import

The new-template page accepts a local `.yml` or `.yaml` file and an optional
filename prefix. Preview lists one generated XML template per service, with
warnings/errors, proposed filename and XML. Users select which convertible
services to create and confirm once. The UI never uploads a filesystem path;
the YAML text is sent to the POST API and is limited to 1 MiB. Dependencies,
service networking and unsupported Compose options are called out in the
preview because they are not represented in independent Unraid templates.

## 4. Template list

Columns, left to right: select checkbox, Template (display name + filename),
Origin, Repository, Category, Status (word plus an "N warn" badge), Modified,
Actions. There is no Config-count column: the count cost width without telling
the reader anything the row did not already show, and it was removed on user
feedback after the Actions buttons started being clipped.

Actions, in a 2×2 grid so the column stays narrow: Edit, Duplicate, Download,
Delete. Read-only (system) templates offered Duplicate and Download only —
Edit and Delete are not rendered at all for them.

**The list must fit its panel.** The panel is capped at 1180 px, and the table
uses `table-layout: fixed` so a long repository string truncates instead of
stretching a column. Two rules make that work, and breaking either one
silently clips the Actions column:

- Table cells are `box-sizing: border-box`. Under `table-layout: fixed` a
  cell's `width` is its *content* width, so content-box cells add their 20 px
  of horizontal padding on top of every declared width. That is exactly what
  used to happen: eight columns summed to 1222 px inside a 1180 px panel, the
  table overflowed its scroll box and the Actions buttons were cut in half.
- The declared widths must total less than the panel: 36 (select) + 180
  (template) + 72 (origin) + 200 (repository) + 180 (category) + 102 (status)
  + 132 (modified) + 190 (actions) = 1092 px. Each one is sized to its widest
  real content — the actions column must stay at 190 px because "Duplicate" is
  the widest label and two of them plus the 6 px grid gap and 20 px of padding
  need it.

`tests/suites/phase4ui.php` asserts the border-box rule and the width budget,
so a future column change that overflows the panel fails the suite instead of
only showing up as a clipped button on a device.

Search matches filename, template name and repository. Filters are validation
status and origin; both are sized to their content rather than to a shared
track, because Origin only has two real values and looked absurdly wide next
to a three-option status filter.

That override must be scoped to `.ts-toolbar .ts-filter` (two classes), not to
`.ts-filter` alone. The selects also carry `.ts-input`, which is declared
later in the stylesheet with `flex: 1 1 320px` and `max-width: 520px`; at
equal specificity the later single class won, so the filters rendered 333 px
each and squeezed the search box to 273 px. Two classes beat one regardless of
source order, so the intent no longer depends on where the rule sits in the
file. Measured after the fix: Status 212 px, Origin 118 px, search 420 px.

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

Implemented as one collapsible card per entry: the summary shows a drag
handle, name, type, target and the copy / move up / move down / remove
controls; the body holds the eight documented attributes. Dragging reorders
saved entries, and the move buttons remain the keyboard and touch path — drag
is never the only way (see §10).

### Field editor

Common properties: - Name - Target - Default - Mode - Description -
Type - Display - Required - Mask

All eight are editable, with Type, Display, Required and Mask as selects
restricted to documented values. A stored value outside that set is offered
as "(unchanged)" rather than rewritten, so merely opening the page cannot
change a file. Only show properties relevant to the selected field type, but
preserve hidden/unknown attributes — unknown attributes are preserved because
the DOM is edited in place, not rebuilt from the model.

The implemented type-specific presentation shows `Mode` for Path, Port and
Device entries, and `Mask` for Variable entries. Other documented controls
remain visible where they apply across types. Hidden controls stay in the DOM;
switching types does not clear their values, and the server only changes an
attribute explicitly included in the change set. Unknown types show all
documented controls so a legacy entry remains inspectable.

The field editor has Undo and Redo for its unsaved draft, including value
edits, add/remove, ordering and type changes. History is local to the current
page and bounded to 50 states. Apply remains the only field-editor action that
writes the template; the source XML textarea uses the browser's native edit
history.

### Adding an entry

"Add an entry" is not a form of its own. It clones a server-rendered
`<template>` into the entry list, so the new card is the *same* card as every
existing one — same markup, same three-column grid, same width — and it lands
after the last existing entry. Its `Name` field is editable there (an existing
entry shows its Name in the row because the parser derives the id from
Name + Target). The card starts with `Type=Path` and `Mode=rw`; changing Type
to `Port` switches Mode to `tcp`. New cards are sent in the `add` group and are
never part of the `order` group: the server appends them, and after Apply they
are ordinary entries. `×` on a new card discards it; nothing is written until
Apply.

### Ordering

Implemented with per-entry move up/down buttons, which reorder the cards
locally; the resulting sequence is sent with Apply. Drag-and-drop is not
built, and is not the only way to reorder (see §10). Serialized order matches
what the cards show, and only `<Config>` elements move — comments and unknown
elements stay in the document.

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

Implemented so far: the field editor's Preview button asks the server for the
XML `apply` would write (dry run, no backup, no write) and opens it in a
native `<dialog>` rendered at the page shell — it cannot sit inside the
editor's own `<form>`. The dialog is capped at 920 px, shows the indented XML
with its validation status and warnings, and offers Apply and Close. Both
Preview and Apply use the same pretty-printed serialisation, so the file
shown is exactly the file written; the form approximation above is not built.

## 8. Save behavior

States: - Clean - Dirty - Saving - Saved - Failed - Conflict

Save must not proceed if XML is malformed. Semantic warnings may be
allowed according to the selected validation profile. Show a diff or
summary before overwriting when useful.

Implemented: the state is a badge beside the editor's file metadata. It reads
Saved on load (the file on flash is clean by definition), turns to **Dirty**
on the first edit of either the source textarea or a field, **Saving** while
the request is in flight, then **Saved** or **Failed**. Unsaved edits arm
`beforeunload`, so navigating away asks first. **Conflict**
(`REVISION_CONFLICT`) is not folded into Failed: the draft is kept, nothing is
retried, a note explains the file changed on flash, and one explicit button
reloads it. `Validating` is not a separate state — Save validates inside the
same request and reports through Failed with the concrete issues, so a user
never sees a state that has no way out.

A successful Save navigates back to the template list with a "saved" notice;
Apply, Restore and backup deletion use the same notice banner (`applied`,
`restored`). Preview (§7) is the dry-run summary before an Apply — it reports
`changed` against the normalised, indented serialisation, so a file that was
only re-indented is not reported as a change.

## 9. Masked fields

Masked values must be obscured in UI summaries and logs. Reveal
controls, if ever provided, must be explicit and permission-checked.
Mask does not imply encryption.

## 10. Responsive behavior

Prioritize desktop layouts used by Unraid administrators. On narrower
viewports, stack the builder and properties panel. Do not make
drag-and-drop the only way to reorder fields.
