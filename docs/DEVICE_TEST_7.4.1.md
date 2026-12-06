# On-device verification — Unraid 7.4.1

Date: 2026-12-05
Server: `192.168.2.6` (hostname `Tower`), Unraid `7.4.1`, PHP `8.4.28` (cli)
Plugin build: local `.plg`, 29 files embedded plus a base64-installed PNG
icon, installed with `plugin install`

This document replaces the earlier "pending on-device checks" placeholders. It
records only what was actually executed on the server, and separates it from
what still needs a human at a browser.

### How to read the numbers

Each round below quotes the counts its own run produced; the suite grew between
rounds, so figures from different sections are **not** comparable and must never
be added together. Three separate things are counted:

| Label | What it counts |
| --- | --- |
| offline suite | assertions from `php tests/run.php` (parser, catalog, writer, API, editor, packaging) |
| dev harnesses | assertions from `ts-devtest`, `ts-webgui`, `ts-webgui-json`, `ts-csrf`, `ts-phase2` — they exercise the real WebGUI render and the HTTP layer |
| PHP assertions (single check) | a one-off `php -l`/targeted run quoted in that section only |

The `README.md` table always shows the **latest** local run and the latest
on-device round; historical rounds stay here, unchanged.

### Asset delivery check (P8, 2026-12-05)

Over SSH on the same 7.4.1 device, `/etc/nginx/conf.d/locations.conf` was
checked: the static `.js`/`.css` location enables gzip and applies `expires
max` when the URL contains `v=`. The installed plugin tree contains both
assets. An unauthenticated HTTP request redirects to `/login`; in the existing
authenticated Chrome session, opening the installed `app.js?v=p8-check` URL
showed the script body. PageView now emits same-origin URLs carrying each
asset's SHA-256 prefix, allowing browser reuse across list/editor navigation
and invalidating the URL when source contents change.

### Phase 2 field editor check (2026-12-05)

The current local package was installed with `plugin install` on the same
7.4.1 device. The complete PHP suite ran from a staged source/test tree on the
device (561 assertions, all passing), and the installed `PageView.php` passed
`php -l`. In the authenticated Chrome session, Variable entries hid `Mode`
while keeping `Mask` visible. Changing a Variable's Display value in the
unsaved field draft enabled Undo; Undo and Redo toggled the draft state and
Redo restored the changed value. No Apply action was used, so this browser
check did not write a template.

## 1. What was run

Five harnesses were uploaded to `/tmp` and executed on the server against the
**installed** plugin (`/usr/local/emhttp/plugins/template-studio/`), not against
a working copy:

| Harness | Scope | Result |
| --- | --- | --- |
| `ts-devtest.php` | services + UI render on real `/boot` paths | 68 / 68 |
| `ts-webgui.php` | Unraid's own `build_pages()` + Markdown + `eval` pipeline, plus the Tools card group and the installed icon | 30 / 30 |
| `ts-webgui-json.php` | `api.php` returns JSON; the page does not, and points the script at the API | 5 + 4 |
| `ts-csrf.php` | `Api\Endpoint` with the real `var.ini` token | 14 / 14 |
| `ts-phase2.php` | field editor: apply, preview, ordering, add, indented XML, backup deletion, UI render | 52 / 52 |

Total: **173 assertions, 0 failures** (68 + 30 + 52 + 14 + 5 + 4). An
earlier pass in the same day recorded 159; the extra 14 are this round's
checks for the dialog, formatted XML, `deletebackup` and the icon.

### Fourth round (list usability, duplicate rename, paging, plugin status)

After the list/duplicate/paging/status changes, the full harness set was
re-run against the freshly installed plugin and every suite stayed green
(68 + 30 + 52 + 14 + 5 + 4 = 173, 0 failures). The only harness edit was
`ts-devtest.php`, whose "page lists a real user template" assertion switched
from `name` to `displayName` (the list now shows the de-prefixed filename
stem, not the `<Container><Name>`). In-process checks on the live catalog
confirmed the intent:

- `my-mi-gpt-copy.xml` and the stray `my-mi-gpt-copy111.xml` both resolve to
  `displayName` `mi-gpt-copy` / `mi-gpt-copy111` (previously the list showed
  the stale `<Name>` `mi-gpt`).
- The rendered list page contains the pager ("Previous"), an uppercase `OK`
  status, the `ts-rename-dialog`, the WebUI `http://[IP]:[PORT:8080]`
  placeholder, and no `data-action="validate"` button.
- `/boot/config/plugins/template-studio.plg` now carries a `pluginURL` so the
  Plugins status column can resolve instead of showing "not available".

### Over-the-wire check (the part harnesses cannot see)

The harnesses call the router in-process; they never exercise nginx, php-fpm,
`auth_request` or Unraid's auto-prepended `local_prepend.php`. This pass also
ran real HTTP requests with a short-lived session created for the test and
deleted afterwards:

- `GET /plugins/template-studio/api.php?action=list` → `200 application/json`.
- `GET /Tools/TemplateStudio?format=json&action=list` → `200 text/html`, 213 KB
  of page layout: the old transport could never have worked.
- `GET .../api.php?action=export&id=…` → `200 application/xml` with
  `Content-Disposition: attachment; filename="…"` and the byte-exact file.
- `POST .../api.php?action=preview` with the `csrf_token` field only → `401
  UNAUTHORIZED` (Unraid's prepend consumed the field). With the field **and**
  `X-TS-CSRF` → `200`, valid payload. Without any token → `403` from the
  prepend.
- `POST create`, `preview` and `apply` over HTTP: a template with one `<Config>`
  plus two entries in the `add` group ended up with all three in file order
  (`Data`, `WebUI`, `Config`), then was deleted again.
- This round repeated the wire check against the browser-shaped payload:
  `preview` with two new entries wrapped as
  `[{attributes:{…}},{attributes:{…}}]` returned `200` with indented XML
  (no more `INVALID_REQUEST`), and `apply` wrote the same formatted bytes.
  `list` answered `200 application/json` and `export` still carried
  `Content-Disposition: attachment`. The session and the probe template were
  deleted afterwards; the 20 pre-existing user templates stayed untouched.

### Browser probe (headless Chrome on the rendered edit page)

The full WebGUI page cannot be loaded headlessly (its own scripts terminate
the renderer), so the `#ts-app` fragment with its inlined CSS/JS was extracted
from a real authenticated `GET` and driven with `chrome --headless
--virtual-time-budget --dump-dom`. All 20 checks passed:

- two "Add an entry" clicks produce two ordinary cards appended after the
  last existing entry;
- Preview opens a `<dialog>` (not an inline panel), shows the returned XML and
  a valid status, and is width-capped (measured 716 px in an 800 px viewport,
  i.e. `min(920px, 100vw - 40px)`);
- Preview posts to `api.php` and the captured payload carries both new
  entries as `{attributes:{…}}` objects — the exact shape that had failed;
- the backup list exposes two `deletebackup` buttons with an in-page
  confirmation;
- Download / New Template / Edit / Cancel share the same 28 px button box and
  the primary action is filled.

This closes the "field editor never clicked in a browser" gap from the
previous pass for these interactions; it is still a scripted probe, not a
human click-through in a logged-in session.

### Functional coverage (`ts-devtest.php`)

- **Install**: 27 files land, `php -l` clean on PHP 8.4.28, menu page registered.
- **Import**: a real-world template (`plex.xml`) is created in
  `templates-user`, keeps its `<Name>`, `<Repository>` and XML declaration.
- **List / get / export**: 20 pre-existing templates are listed, no filesystem
  path is ever serialized, `export` is byte-identical to the file on flash.
- **Save**: revision changes, flash content updated, previous bytes backed up
  before the overwrite.
- **Stale save**: `REVISION_CONFLICT`, file untouched.
- **Restore**: previous name restored; replaced version snapshotted.
- **Delete**: refused without confirmation; with confirmation the file leaves
  `templates-user` and its bytes survive in a backup.
- **Recovery**: `backups` and `recoverable` still answer for the deleted
  template, `restore` puts it back with the original filename, the list shows
  it again, and the recovered file can be deleted again.
- **Hostile input**: `../../etc/ts-evil.xml` refused, nothing written outside
  the root; malformed XML refused and not written; an existing filename is
  refused instead of overwritten.
- **Audit log**: create/save/delete recorded, no template content, no Config
  values, whitelisted keys only.
- **Existing data**: all 20 pre-existing user templates are byte-identical
  afterwards.

### Platform coverage (`ts-webgui.php`, `ts-webgui-json.php`, `ts-csrf.php`)

- `build_pages('plugins/template-studio/*.page')` registers the page with
  `Menu="Tools"`, `Title="Template Studio"`, `Icon="template-studio.png"`;
  the base64-installed PNG is present at
  `plugins/template-studio/images/template-studio.png`.
- The body survives Unraid's Markdown pass and evals into real HTML with the
  live `$var['csrf_token']` embedded, inline CSS/JS present, no PHP notice.
- `api.php` returns a valid JSON envelope from a clean process; the page URL
  is HTML-only and hands `Config::API_PATH` to the script. Neither exposes a
  filesystem path.
- CSRF: missing token → `401`, wrong token → `401`, header-only token → `401`,
  no file written in any of those cases; the real form-field token → `200` and
  the file is created. A mutation over `GET` is refused. Reads work without a
  token.

### Phase 2 coverage (`ts-phase2.php`)

- **Apply**: a field change set (container fields + Config attributes) is
  written on the real flash path; the unknown `<VendorThing>` element survives
  and a backup of the previous version is created.
- **Refusals**: a stale revision is `REVISION_CONFLICT` and leaves the file
  alone; an unknown field is `INVALID_REQUEST`.
- **Preview**: returns the pending XML, reports `changed` and `valid`, writes
  nothing to flash and creates no backup.
- **Ordering**: a new Port entry is added through the change set, then moved
  ahead of the existing Path entry; the file order matches, both entries
  remain, and the unknown element is still there.
- **UI render**: the edit page contains the field form, Preview and Apply,
  `data-config-entry` per entry, move up/down controls, all eight documented
  attributes (Type, Target, Mode, Default, Description, Display, Required,
  Mask) and the add-an-entry block, with no PHP notice.

Added in this round (`ts-phase2.php` 40 → 52, `ts-webgui.php` 28 → 30):

- **Formatted XML**: `apply` and `preview` return indented serialisation;
  `preview.changed` compares against that same normalised form, so a
  re-indent-only file is not reported as a change.
- **Backup deletion**: `deletebackup` refuses a missing `confirmed`, a
  path-like backup name and a deleted template; with confirmation it removes
  exactly one version, leaves the template file byte-identical, and returns
  the remaining list.
- **Preview dialog**: the shell renders `id="ts-preview-dialog"` with its own
  `method="dialog"` form, the wide rule wins over the base `.ts-dialog`, and
  `save` returns to `?view=list&notice=saved`.
- **New-entry payload**: `add` entries are `{attributes:{…}}`, so two new
  cards no longer trigger `INVALID_REQUEST` on Preview.
- **Icon**: the `.plg`, both `.page` headers and the installed PNG agree on
  `template-studio.png`, and the file is a real 128×128 PNG.

### Lifecycle

- `plugin install` twice from the same build: the second is skipped with
  "not reinstalling same version" (see defect 4).
- `plugin remove template-studio.plg`: code directory removed, `.plg` moved to
  `plugins-removed/`, flash state (`logs/`, `backups/`) kept, all 20 user
  templates intact.
- Reinstall after removal succeeds.

## 2. Defects this run found (all fixed)

| # | Defect | Why off-device tests missed it |
| --- | --- | --- |
| 1 | Deleting a template made it unrecoverable: `restore` and `backups` both returned `NOT_FOUND` because the catalog row was gone. Backups sat on flash with no path back. | Unit tests asserted the backup existed, not that it could be used. Violates AGENTS rule 8. |
| 2 | "Newest backup" could be the *oldest*: within one second, ordering by name compared content hashes before sequence numbers. | Backups in tests were created milliseconds apart with distinct names; the tie only appears when the same content is snapshotted twice in one second. |
| 3 | The page rendered as escaped source text in a browser: Unraid runs `.page` bodies through Markdown, and a body opening with `<?php` that never closes `?>` has its opening tag HTML-escaped. | `php TemplateStudio.page` on the command line never applies the Markdown pass. |
| 4 | `__DIR__` in the page resolves to `DefaultPageLayout/` (that is where the WebGUI evals the body), so `require_once __DIR__ . '/src/bootstrap.php'` would be a fatal error. | Same reason: a direct include makes `__DIR__` correct. |
| 5 | `plugin remove` left the code directory behind: the `.plg` had no `Method="remove"` block. | Not observable without actually uninstalling. |
| 6 | Adding a Port entry failed with `INVALID_REQUEST`: `Mode` was validated against `rw`/`ro` only, while real Port entries carry `Mode="tcp"`. Since the form sends every attribute back, this also blocked edits on any template containing a Port. | Every fixture used `rw`/`ro`; no test had a Port with a documented `tcp` mode. |
| 7 | A `Variable`/`Device` entry with `Mode=""` (the common case) failed the same check for the same reason. | Same: fixtures only covered Path/Variable entries with an explicit mode. |
| 8 | **The plugin had no entry in Tools.** A Tools page only gets a card when its own header says `Type="menu"` (`MainContent::generatePanels()` returns `''` otherwise), and the grid is filled from `find_pages($page['name'])`. A single `Menu="Tools"` page draws no card; instead Unraid evaluates its body at the bottom of the Tools overview, so the entire editor was rendered underneath the card grid and the menu looked empty. | `build_pages()` happily registers the page and `$site['TemplateStudio']` exists, so every page-level assertion passed. Nothing in the service layer sees the menu grid. Fixed by splitting into `TemplateStudioGroup.page` (`Menu="Tools" Type="menu"`) + `TemplateStudio.page` (`Menu="TemplateStudioGroup"`); `generatePanel()` still builds the href as `/Tools/TemplateStudio`, so the URL did not change. |
| 9 | **Templates / Diagnostics opened a popup window.** Every internal link was query-only (`?view=list`). Unraid's global click handler (`BodyInlineJS.php`) runs `new URL(href)`; that throws for a query-only href, which then fails the `startsWith('/')` escape and is treated as a third-party link: a sweet-alert, then `window.open`. | A static HTML diff shows a perfectly ordinary `<a href="?view=list">`; the interception only exists in the WebGUI's own JS, which no PHP test loads. Fixed by emitting `Config::PAGE_PATH . '?…'` — one constant, nine call sites. |
| 10 | **The `.plg` launch target was stale.** `<!ENTITY launch "Tools/Template Studio">` kept a space and an old path, so the Plugins page "launch" link pointed at a URL that does not exist. | Nothing parses `launch` in tests; the plugin still worked because the card link is built from the filename. |
| 11 | **Delete/Restore used `window.confirm`.** A browser modal ignores the WebGUI theme, blocks the page, and cannot be styled. | Works correctly, so no automated check fails — a design violation, not a defect. Replaced with a native `<dialog>` in the page shell; `<form method="dialog">` supplies the result without any plumbing. |
| 12 | **"Add an entry" could only ever add one entry, and its grid was misaligned.** The four inputs were read once at Apply time, so a second entry overwrote the first; the block also inherited the three-column Config grid while having four fields. | Both are visual/interaction properties: the API accepts an `add` array and the tests send arrays with 1–2 elements, so the server side was never wrong. |
| 13 | **Every POST failed in the browser: "Network or server error".** Create, Save, Validate, Preview, Apply fields and the buttons under Source XML all hit the same wall. The UI posted to the page URL with `format=json`; nginx routes `/Tools/…` to `webGui/template.php`, which writes the page layout before evaluating the body, so the JSON envelope arrived inside a 213 KB HTML document and `response.json()` threw. | `ts-webgui-json.php` evaluated the page body in-process with `ob_start()`, where no layout exists — a simulation that cannot fail. Only a real request shows the wrapper. |
| 14 | **A second, independent reason every mutation would have failed:** `local_prepend.php` validates `csrf_token` on POST and then `unset()`s it (both the field and `X-CSRF-Token`), so `Csrf::provided()` found nothing and answered `401 UNAUTHORIZED`. | `ts-csrf.php` calls `Endpoint::run()` directly in CLI, where `REQUEST_METHOD` is unset and the prepend skips its check. The double consumption is invisible off the wire. |
| 15 | **Download returned a web page, not the file.** The link pointed at the page URL, which (a) wraps output in HTML and (b) cannot set `Content-Disposition` because the layout already sent headers. | The export action itself was byte-identical in tests; only the link target was wrong. |
| 16 | **A new entry did not look like the others and stayed inside "Add entries".** Its four-field block was a separate four-column grid, while existing entries use a three-column card, and the staged entry lived in a queue list instead of the entry list. | Width/grid/placement are layout properties; the payload was already correct, so no API test could fail. |
| 17 | **Download / Edit / Cancel looked wrong.** They are `<a class="ts-btn">` and the anchor's own box (inline, content-box, baseline-aligned) did not match a `<button>`'s, so heights and text position differed. | A screenshot-free DOM test sees the same classes on both; only computed layout shows the difference. |
| 18 | **Every displayed time was labelled UTC.** The stored ISO string was printed verbatim with a " UTC" suffix, so on a server set to Asia/Shanghai every row was 8 hours off. | Unit tests ran on a host whose timezone made the output look plausible; the audit log is stored in UTC by design, and storing was confused with displaying. |
| 19 | **"Add to list" then Apply added only the last entry** (follow-on of 12): the queue was rendered but the payload read the four draft inputs instead of the queue. | Same as 12. Replaced by the clone-a-card design: `add` is read from the cards, so N cards mean N entries. |
| 20 | **Backups had no delete.** The backup list offered Restore only; a version once created could never be removed from the UI. | A functional gap, not a rendering bug: no off-device test asks for a delete affordance. Added the POST-only `deletebackup` action with `confirmed`, a safe backup name and a "template must still exist" rule, so the newest backup of a deleted template stays recoverable. |
| 21 | **Preview after adding an entry failed** with "A new Config needs a Name and a Target. [INVALID_REQUEST]". The browser pushed bare attribute objects into the `add` group, while the server reads `{attributes:{…}}`. | The API tests build the payload server-side in the correct shape; only the browser's `newEntries()` produced the wrong one. Fixed by wrapping attributes, and pinned with a headless-browser payload assertion. |
| 22 | **Apply wrote one long XML line.** `saveXML()` output was not indented, and `preview.changed` compared against the raw flash bytes, so a mere re-indentation looked like a change. | Fixtures are already formatted, so the serializer's raw output looked identical in tests. Added a `DOMDocument` pass with `preserveWhiteSpace=false` / `formatOutput=true`, and normalised the `changed` comparison to the same pretty-printed form. |
| 23 | **Preview was an inline panel and its width cap did not apply.** A dialog cannot be nested in the editor `<form>`, and `.ts-dialog-wide` was declared before the later, equal-specificity `.ts-dialog` rule, so the base 460 px width won. | A static CSS diff shows both rules present; only computed layout (or a browser) reveals which one wins. Moved the dialog to the page shell and raised specificity to `.ts-dialog.ts-dialog-wide`. |
| 24 | **Save did not return to the list; Download / New Template / Edit / Cancel had mismatched boxes; overall styling was loose.** | All visual/polish properties invisible to service-layer assertions. Save now navigates to `?view=list&notice=saved`, anchors share a 28 px inline-flex button box, and the table/card/badge/breadcrumb/responsive rules were tightened. |
| 25 | **The plugin had no icon in the Plugins row.** Naming `icon="template-studio.png"` in the `.plg` is not enough — the PNG must exist at `plugins/<name>/images/`. Shipping it through the normal `<INLINE><![CDATA[…]]></INLINE>` block made the whole `.plg` unparseable: XML 1.0 forbids the control bytes in a PNG header, so `plugin install` silently kept the previous version. | `make-plg.sh`'s `]]>` guard does not catch arbitrary control bytes, and a text-only packaging test never tried a binary file. Fixed by skipping `*.png` in the CDATA loop and installing the icon as base64 in a `<FILE Run="/bin/bash">` block; both `.page` headers now name the PNG. Two harness assumptions had to follow: the duplicate audit key moved to the activity whitelist (`from_origin` → `origin`) and the webgui assertion stopped expecting `cog`. |

Fixes: backups now encode the original filename
(`<stamp>-<seq>-<hash>-<filename>`), `Restore` reconstructs a deleted template
from the ID prefix plus that filename and writes create-only, a
`RecoveryIndex` powers a "Deleted templates" panel and a `recoverable` action,
the page header sets `Markdown="false"` and resolves the plugin through
`$docroot`, the `.plg` gained a remove block, and the build version now
includes seconds. `TemplateEditor::MODES` now accepts the documented union
(`rw`, `ro`, `tcp`, `udp`, empty), a new entry defaults its Mode from its type
(`rw` for Path, `tcp` for Port), and the editor suite covers every value.

This round's fixes add `deletebackup` to the router / backup manager, wrap
new-entry attributes in `app.js`, pretty-print in `TemplateSerializer`,
render the preview `<dialog>` at the shell, return to the list on save, and
install the icon via base64. `tests/suites/package.php`, `api.php`,
`editor.php` and the dev harnesses guard all of the above.

## 3. Still not verified

- A logged-in browser click-through **by a human**: buttons, the native
  `<dialog>` confirmations, flash and notice banners, and the return-to-list
  after save/restore/delete. The scripted headless probe covers add → preview
  → payload → dialog and the backup-delete affordance, but not a real
  session with a person driving it.
- CSP: whether the inlined `<script>` is accepted in every browser profile.
  Unraid sets `Content-Security-Policy: block-all-mixed-content`, which does
  not block inline script, but this was not exercised in a browser.
- The template appearing in Docker → Add Container (dockerMan reads the same
  directory; the file is valid XML with `<Name>`, `<Repository>`, `<Network>`,
  but the selector itself was not opened).
- The field editor's move up/down and remove controls: Add, Preview and the
  resulting payload were exercised against the rendered DOM in headless
  Chrome (see the browser probe above), but reorder/remove clicks were not
  scripted. `app.js` also passes `node --check`.
- That reordered entries appear in that order in Add Container — verified in
  the file, not in dockerMan's form.
- Multi-network templates (7.4 fixture A4) and non-ASCII template names.
- Flash behaviour under a full `/boot` and simultaneous writes from the
  dockerMan UI.

## 4. Reproducing

```bash
scp plugin/template-studio.plg root@<server>:/tmp/
ssh root@<server> 'plugin install /tmp/template-studio.plg'
scp tests/dev-harness/*.php root@<server>:/tmp/
ssh root@<server> 'php /tmp/ts-devtest.php && php /tmp/ts-webgui.php &&
                    php /tmp/ts-webgui-json.php page && php /tmp/ts-webgui-json.php api &&
                    php /tmp/ts-csrf.php && php /tmp/ts-phase2.php'
```

The harnesses write only `ts-selftest-*` / `ts-csrf-probe*` names in the user
root and clean up after themselves; `ts-devtest.php` removes leftovers from an
interrupted earlier run before it starts. The current set totals 173
assertions, all passing on the 7.4.1 server, and a clean run leaves the user
template count unchanged (20 before and after).

## 5. List-usability round (2026-12-05, evening)

This round shipped the seven UI requests (long-text truncation, "New" button,
batch-delete confirmation list, per-request paging fixes, origin casing,
new-page hierarchy, compose→list return, XML formatting + stray-text
validation, compare-as-select, editor button consolidation). Verified on the
same 7.4.1 box after `plugin install` of a fresh 33-file `.plg`:

| Harness | Result |
| --- | --- |
| Offline suite `tests/run.php` (on-device) | **630 assertions, 0 failures** |
| `ts-devtest` / `ts-webgui` / `ts-webgui-json` / `ts-csrf` / `ts-phase2` | **169 assertions, 0 failures** |

Two on-device run pitfalls recorded for future passes:

1. Unraid's `auto_prepend_file` (`/usr/local/emhttp/webGui/include/local_prepend.php`)
   calls `chdir('/usr/local/emhttp')` on line 30, so the offline suite's
   relative `plugin/source/...` paths resolve nowhere. Run it as
   `php -d auto_prepend_file= tests/run.php` from the project root (stage
   `tests/` + `plugin/` under a common root such as `/tmp`).
2. Three assertions were stale, not regressions: `ts-webgui`'s "css/js inlined"
   pair (assets have long been same-origin content-hashed links), and the
   "download link on the editor" checks in `ts-phase2` + `api` (Duplicate /
   Download now live on the list page only, per request #7).

Browser verification (headless Chrome on the rendered pages extracted from a
live render):

- List: long repository strings truncate with an ellipsis
  (`crocodiestick/calibre-web-automated:l…`) instead of stretching the column;
  row actions stay in their 2×2 grid; the "New" button computes to an orange
  `linear-gradient(rgb(245,166,35) → rgb(217,123,26))` with white 600-weight
  text.
- New page: three `.ts-panel` cards — "Import Docker Compose", "Import an
  existing template (.xml)" (renamed from "…(.xml) (optional)"), and an
  expanded "Source XML" — with a Format XML button.
- Editor: action row is Save → Format XML → Preview source XML → Advanced
  validation → Compare, where Compare is now a `<datalist id="ts-compare-list">`
  ("Compare with") populated with the other templates (current one excluded),
  and the editor no longer renders Duplicate/Download.

Still pending: commit/push and a human click-through of the batch-delete
confirmation list and the collapsible panels in a logged-in browser.

## 6. Second polish round (2026-12-05, late evening)

Five follow-up fixes, verified on the same box:

1. **Theme-correct accent buttons.** The "New" button and the two Settings
   buttons ("Save retention policy", "Save validation settings") no longer
   hard-code an amber gradient. They now reuse Unraid's `--brand-red` /
   `--brand-orange` variables to draw the native ghost button (2 px red→orange
   gradient outline, orange uppercase text). Two traps found: the base
   `.ts .ts-btn` carries `background-image: none !important`, so the accent
   button must also use `!important`; and the composite `--button-background`
   variable cannot go into `background-image` (its position/repeat tokens make
   it invalid there), so the four gradient layers are spelled out with fixed
   `100% 2px` sizes.
2. **Centred Repository column.** `.ts-table td { text-align: left }` was
   out-specificing `.ts-center`, so the class needed `!important`. Computed
   style now reports `text-align: center`.
3. **Compare is a native `<select>`.** The `<datalist>` popup could grow to the
   page height and anchored inconsistently; replaced with
   `<select class="ts-compare-select">` (fixed 240 px), options labelled
   "displayName (filename)", default "Select template…".
4. **10-row panels.** New `Config::PANEL_PAGE_SIZE = 10`; the activity and
   recovery panels use it while the main list stays at `PAGE_SIZE` (20).
5. **Quieter advanced validation.** Layers whose state is `checked` and have no
   findings are no longer rendered; only layers with findings or a `disabled`
   layer show a heading.

On-device results: offline suite **638 assertions, 0 failures** at that point in
time (now 818 — the suite grows with every feature); the five
dev-harnesses **169 assertions, 0 failures**.

A flash-level note for future installs: `/boot/config/plugins/template-studio.plg`
had become corrupted (garbled bytes, `<?x-l fersinn=…`), so `plugin install`
failed with "XML file doesn't exist or xml parse error" while re-reading the
installed copy for a version check. The recovery was to back up the corrupt
file, overwrite `/boot/config/plugins/template-studio.plg` with the fresh
`.plg`, then `plugin install … forced`.

## Plugin-data purge — CSRF and click-path verification (2026-12-06)

Date: 2026-12-06
Server: same `192.168.2.6` (`Tower`), Unraid `7.4.1`, PHP `8.4.28`
Build: local `.plg`, 34 files embedded, installed with `plugin install`

### What this round covered

Uninstall keeps `/boot/config/plugins/template-studio` on purpose, so the
"Deleted templates · restorable from backup" and "Recent activity" panels came
back populated after a reinstall. A new **Settings → Plugin data** panel clears
that state. This round exercised it over the real HTTP path — nginx → php-fpm
→ `local_prepend.php` — not a CLI harness, using an authenticated WebGUI
session cookie read from `/var/lib/php/sess_*` and matched to its `Host`.

The device already held exactly the state being reported: 1 deleted template
with 2 backup versions, 2 live templates with 8 versions, and a 77.9 KB log.

### CSRF matrix (rejected paths change nothing)

Every request went to `POST /plugins/template-studio/api.php`. State was
re-read after each: 10 versions and 371 log lines throughout.

| Request | Result |
| --- | --- |
| no `csrf_token` at all | `403 {"error":"missing csrf_token"}` from `local_prepend` |
| wrong `csrf_token` | `403 {"error":"wrong csrf_token"}` from `local_prepend` |
| correct token, form field only | `401 UNAUTHORIZED` from the plugin |
| correct token, `X-TS-CSRF` header only | `403 {"error":"missing csrf_token"}` from `local_prepend` |
| no session cookie | `302` to `/login` |
| correct tokens but `GET` | `400 INVALID_REQUEST` ("This action requires POST.") |
| correct tokens, no `confirmed` | `400 INVALID_REQUEST` (confirmation) |
| correct tokens, `scope=nuke` | `400 INVALID_REQUEST` (Unknown purge scope.) |

Rows 3 and 4 confirm the documented double-consumption: `local_prepend.php`
validates the form field and then `unset()`s it, so the plugin's own check has
nothing left; and the prepend refuses a header-only request unless the field is
present too. A request must therefore carry both, which is what `app.js` sends.
This is the behaviour `docs/API_SPEC.md` describes, now verified on the wire
for this action rather than inferred from the shared code path.

### Success paths

| Scope | Response | Effect |
| --- | --- | --- |
| `orphans` | `templates=1 versions=2 backupBytes=2634 files=1 freedBytes=82365B` | deleted template's 2 versions gone, 8 live versions kept, log file and `logs/` directory removed |
| `all` | `templates=2 versions=8 freedBytes=10035B` | remaining 8 versions gone, `backups/` removed with `rmdir`, 0 files left under the plugin config dir |

After `orphans`, the list page rendered neither panel (`Deleted templates` 0,
`Recent activity` 0). 22 user templates in `templates-user` were untouched
throughout.

### Uninstall → reinstall acceptance

With a fully purged install: `plugin remove` → `plugin install`, then reload the
list page.

- `Deleted templates` panel: **0**
- `Recent activity` panel: **0**
- files under `/boot/config/plugins/template-studio`: **0**
- user templates: **22**, unchanged

This is the original complaint, verified end to end.

### Defects this round found

| # | Defect | Why off-device tests missed it |
| --- | --- | --- |
| 1 | The purge wrote one `purge-plugin-data` audit line after clearing the log, so "Recent activity" still reappeared after a reinstall. The action's whole contract is "remove what uninstall keeps"; leaving one row broke it. | The offline suite asserted the surviving line — it encoded the wrong requirement. `AuditLog::tail()` returns any non-empty file, and only a reinstall on a real box showed the panel. Removed: the log is deleted and not rewritten. |
| 2 | `freedBytes` reported `0 B` while removing eight backup versions, because only settings/log bytes were summed into it. | Unit tests asserted `versions` and `backupBytes`, never the combined figure the UI quotes. `freedBytes` is now `backupBytes + settingsBytes` and `settingsBytes` is reported separately. |

### Flash-level notes

`plugin remove` deletes the code directory, and a subsequent
`plugin install` of the **same version** is skipped ("not re-installing same
plugin"), which leaves the plugin installed-but-codeless. Build a fresh
`VERSION` before reinstalling, or remove the `.plg` first. This is the same
version-check behaviour recorded in `docs/DEVELOPMENT.md` rule 4.

Test artefacts were cleaned up: `/tmp/ts-*.plg` removed, the planted
`template-studio-devtest.plg`/`ts-dev2.plg`/`ts-dev3.plg` entries removed, and
the pre-test state restored from `/tmp/ts-state-backup-20261206-185128`
(10 versions, 371 log lines, both panels rendering again) so the device was
left as found apart from the installed plugin code.

## 7. Phase 4 round (2026-12-06, 20:20–20:35)

Version tested: `2026.12.06.202955` (18 files added/changed since
`2026.12.06.185703`). Box: Tower, Unraid 7.4.1, PHP 8.4.28, 21 user
templates. Pre-test state saved to
`/tmp/ts-state-backup-20261206-202451`; the 21 templates were not touched
over the whole round (count and AList's 6 Config entries re-checked after
cleanup).

### Harnesses

| Harness | Result |
| --- | --- |
| `ts-devtest.php` | 69 PASS / 0 FAIL |
| `ts-webgui.php` | 30 PASS / 0 FAIL |
| `ts-csrf.php` | 14 PASS / 0 FAIL |
| `ts-phase2.php` | 52 PASS / 0 FAIL |
| `ts-webgui-json.php page` | 4 PASS / 0 FAIL |
| `ts-webgui-json.php api` | 5 PASS / 0 FAIL |

### What was driven over real HTTP

Authenticated session reused from `/var/lib/php/sess_*`, `Host: 192.168.2.6`
matching the cookie name (the rule recorded in the 2026-12-06 memory), CSRF
double-sent as field + `X-TS-CSRF`.

- **Settings (FR-017).** `settings-save` wrote `settings.json` with
  `defaultAppdataPath`, `backupLocation`, `validationProfile`. `?view=new`
  then served `Default="/mnt/user/appdata/devtest/my-container"`, i.e. the
  configured prefix reached the starter XML. `/etc/passwd` was refused with
  `INVALID_REQUEST`.
- **Backup location move.** `backup-location` previewed 4 files / 1677 B,
  then `backup-location-move` (without `confirmed` → refused) copied and
  verified all 4 to `/mnt/user/appdata/template-studio/backups/`, switched the
  setting, and removed the flash copies (`removed.files = 4`). `backups` and
  `recoverable` kept working from the new root with `integrity: ok`, so the
  move is transparent to restore and to the Deleted-templates panel. Moving
  back to flash worked the same way (8 files, because two saves happened in
  between).
- **Filters (FR-002).** `?view=list&status=attention` rendered
  "Showing 0 of 21 template(s)"; the API echoed
  `filters: {status: "attention"}` and returned only the filtered rows. The
  Category column renders (`ts-col-category`).
- **Editor (FR-009 / UX §8).** The edit page carries the gutter, the painted
  layer, the save-state badge, the conflict region, the copy control and
  `draggable="true"` cards. A stale save returned `REVISION_CONFLICT`; saving
  the unchanged document with the current revision succeeded.
- **Entry copy (FR-007).** Copying `Data Path` through the `add` path grew the
  template from 6 to 7 Config entries with `Data Path-copy` appended, then
  removing it restored 6. AList's file was left as found.

### Defects this round found (both fixed before finishing)

| # | Defect | Why off-device tests missed it |
| --- | --- | --- |
| 1 | Duplicate-config findings pointed at the **first** `<Config>` line when the duplicate was the second, because the coarse field `config.name` was mapped to the first entry's line. | The offline suite used a single-line fixture, where every answer is line 1; the on-box multi-line probe produced `line=6` for an entry on line 7. Findings now name the entry (`config.<id>`) and a coarse `config.*` field maps to `null` rather than a guess. |
| 2 | `settings-save` logged an `appdata` context key that the reader's hard-coded whitelist rejected — the plugin failed its own audit assertion on a key it had just written. | The writer filtered with a regex and the reader with a separate array; unit tests only exercised keys both already knew. The whitelist is now one constant (`AuditLog::CONTEXT_KEYS`) used by both ends, with a suite assertion that the writer never strays outside it. |
| 3 | The move preview reported `toWritable: false` for appdata, although `/mnt/user/appdata` is `drwxrwxrwx`, because only `dirname()` was checked and `template-studio/` did not exist yet. | The offline test used a destination whose parent existed. The check now walks up to the first existing ancestor. |

### Still not verified

Unchanged from §3: a human click-through of the drag interaction, the
highlight layer's caret alignment at unusual font sizes, CSP acceptance of the
inlined page body in every browser profile, and the Add Container selector
recognising a generated template. The scripted checks above prove the payloads
and the rendered markup, not a person driving the browser.
