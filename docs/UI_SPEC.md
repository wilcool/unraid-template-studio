# UI and Interaction Specification

## 0. Implementation status (2026-12-07)

Single menu entry, five server-rendered views:

| View | URL | Contents |
| --- | --- | --- |
| Templates (dashboard + list) | `?view=list` | counts (each card also links to the filter it counts), search, content-sized status and origin filters, origin/status badges, Category column, per-row Edit/Duplicate/Download/Delete (one style, wrapping two per row inside a column sized so the panel never overflows), recent activity; the list and activity panel are paged at 20 rows with Previous/Next, and the active filters survive paging |
| Editor (source mode) | `?view=edit&id=…` | read-only summary, save-state badge, XML editor with a line-number gutter and highlighting, Save / Format / Preview / Advanced validation / Compare, backup list with Compare/Restore/Delete-one-version; malformed files open as raw source for repair |
| Editor (fields mode) | same page | container fields, one collapsible card per Config entry (Name/Type/Target/Mode/Default/Description/Display/Required/Mask), drag or move up/down, copy (placed below its source), remove — every change is written into the source XML immediately, and **Save** is the only write |
| Add Template (chooser) | `?view=new` | five cards: Compose, `.xml`, ZIP, Git, manual. Each links to its own mode page and nothing else is rendered |
| Add Template (mode) | `?view=new&mode=compose\|xml\|zip\|git\|manual` | one panel per mode: Compose preview, single-file editor, ZIP analyse/import, Git clone/import, or the edit page's field editor on a blank template |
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
Sections 4+ describe the target design; where the implementation is narrower it
is noted at the section.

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

As implemented (the header renders these in this order):

1.  Templates — list, editor, Add Template
2.  Diagnostics — the Phase 0 environment report, kept as a link, not a workflow
3.  Settings — validation, template defaults, backups, plugin data

Export and import live where the work is, not in their own nav entry: bulk
export is a button in the template list's batch toolbar, and every import is a
mode of Add Template. An earlier build had a Share page and a Repository page;
both were withdrawn because they turned two importers into two destinations a
user had to learn.

Builder and XML Editor are two modes of one workspace, reached from a template
row rather than from the nav.

## 3. Dashboard

Show: - Total managed templates - Valid templates - Invalid templates -
Recent modifications - Recent operations - Quick actions: New Template,
Import XML, Validate All, Backup All

Do not show misleading health metrics; only report facts derived from
local files.

### Add Template: Compose import

The Compose mode accepts a local `.yml` or `.yaml` file and an optional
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

The field editor has Undo and Redo, including value edits, copy/remove,
ordering and type changes. History is local to the current page and bounded to
50 states, and each step stores the XML it produced — undoing writes that
document back into the editor and re-renders the panel from it, so the history
is a history of the document rather than of the form. **Save** is the only
action that writes the template; the panel itself only edits the draft in the
textarea.

### The panel is a view of the XML

There is one document on this page, and the panel is a rendering of it. Every
control in the panel sends its change to `fields-sync`, which applies it to the
parsed draft with the same `TemplateEditor` a save uses and returns both the
resulting XML and the panel re-rendered from those bytes. The XML goes into the
textarea and the panel replaces itself, so:

- a name typed in the panel appears in `<Name>` and a line edited in the
  textarea appears in the panel — neither can hold a value the other lacks;
- a change the editor would refuse (an unknown attribute, an empty Target) is
  refused in the request that made it, not at Save time;
- unknown nodes, comments and namespaces survive, because nothing is
  re-generated from the form.

This is why there is no "Apply fields" button: the panel had already written
what Apply would have written.

### Adding and copying an entry

There is no "Add an entry" button and no skeleton card. A new entry is a **copy**
of an existing one (`Copy` on the card), which the server writes into the
document and the panel is re-rendered from. Two reasons: a blank entry has to
invent a Name and a Target, which the panel cannot do for the user, and a
skeleton card was a second description of an entry that did not exist yet —
exactly the kind of duplicate a rename later desynchronised.

The copy is named `<name>-copy`, then `-copy-2`, `-copy-3`, … so the derived ids
stay distinct and the duplicate-name rule is not tripped. It lands directly
below its source (the panel sends the full sequence in `order`, including a
`new:0` token for the copy). Changing a card's Type to `Port` switches its Mode
to `tcp`, as Unraid's own Add Container form does.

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

## 11. Add Template (Phase 4)

One entry point for every way a template can be created. The page is a
**chooser** first: five cards, each an icon, a title, one sentence, and a link.
Nothing else is on it.

| Card | Mode | What it does |
| --- | --- | --- |
| Import Docker Compose | `?view=new&mode=compose` | One or more services from a Compose file. Unchanged from Phase 3. |
| Import an existing template (.xml) | `?view=new&mode=xml` | A single `.xml` file, read in the browser into the editor. |
| Import from ZIP | `?view=new&mode=zip` | Analysing an archive, then importing the chosen entries. |
| Import from Git Repository | `?view=new&mode=git` | Clone, scan, choose, import, forget. |
| Create Manually | `?view=new&mode=manual` | The edit page's editor, opened on a blank template. |

A card is a link, not a script target, so the page navigates and degrades
without JavaScript. Every mode page starts with a breadcrumb back to the
chooser. A mode page shows exactly one bordered panel — a collapsible
`<details>` there would offer to hide the only content on the page.

### 11.1 Import from ZIP

Choose a file, **Analyse**, then review. Analyse writes nothing: it parses and
validates every XML entry and checks each name against the local folder.

| Column | Content |
| --- | --- |
| (checkbox) | Pre-ticked for a new file; disabled for anything unimportable |
| Template | `<Name>` from the template, file size beneath |
| File | the entry's filename |
| Status | `New` / `Already identical` / `Differs from local` / `Invalid XML` / `Duplicate name` / `Refused` / `Too large` / `Unreadable` |
| Local | `absent`, `exists (size)`, `same content`, or `—` |
| Decision | `Import`/`Skip` for a new file, `Skip`/`Replace` plus **Compare** for a conflict |

A rejected entry keeps its reason in the Decision cell rather than vanishing: a
file the user packed must be accounted for. **Compare** opens the same diff
dialog the backup comparison uses, with the local file on one side and the
incoming entry on the other.

### 11.2 Import from Git Repository

Four fields: Repository URL, Branch, Folder, Access token. Every field carries
its own help line, because each one has a rule a user cannot guess — https
only, empty means the default branch, empty means the repository root, and the
token is used once and never stored.

The token input is `type="password"`, `autocomplete="off"`, and empty on every
render. There is no "stored token" state to display because nothing is stored:
the value exists for the duration of one clone. It is cleared from the field
once the clone succeeds.

**Clone and scan** becomes **Discard clone** once a workspace exists, and
**Import selected** appears only when at least one row is ticked. The list is
the ZIP list, with `Path` in place of `Local` when the clone has no local
counterpart — the same component, because the decision a user makes is the same.

### 11.3 Create Manually

The Edit page's editor, opened on a blank template. That is not a resemblance:
it is `PageView::fieldEditor()` with `mode => 'create'`, so the fields, the
Config cards, the add-entry skeleton and the change-set payload are the same
code. The differences are all about identity:

| | Edit | Create |
| --- | --- | --- |
| Filename | a heading | an input |
| Revision | hidden field, checked on save | absent — nothing to protect |
| Primary button | **Save** | **Create** |
| Rest of the page | backups, compare, advanced validation | none |

The same panel and the same `fields-sync` path serve this page, so a field edit
here is written into the starter XML exactly as it is on the Edit page, and the
panel keeps its Undo/Redo. **Preview** shows exactly what Create would write.

## 12. Bulk export from the template list

Export is a button in the existing batch toolbar, next to Add labels, Replace
labels and Delete selected. It acts on the same selection those do, so there is
no second selection mechanism to explain.

The archive holds the selected `.xml` files and nothing else: no manifest, no
README, no images, no JSON. That is a product decision — the archive is a
transport for templates, not a package format — and it is what lets the import
side treat every entry as either a template or a refusal.

The download is a native `<form>` POST, not `fetch`: the browser handles the
filename, the progress and a large body, and the archive never has to survive a
JSON envelope. The CSRF token is sent under both field names for the reason
described in `API_SPEC.md` §2.
