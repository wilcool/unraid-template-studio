# On-device verification — Unraid 7.4.1

Date: 2026-12-05
Server: `192.168.2.6` (hostname `Tower`), Unraid `7.4.1`, PHP `8.4.28` (cli)
Plugin build: local `.plg`, 29 files embedded, installed with `plugin install`

This document replaces the earlier "pending on-device checks" placeholders. It
records only what was actually executed on the server, and separates it from
what still needs a human at a browser.

## 1. What was run

Five harnesses were uploaded to `/tmp` and executed on the server against the
**installed** plugin (`/usr/local/emhttp/plugins/template-studio/`), not against
a working copy:

| Harness | Scope | Result |
| --- | --- | --- |
| `ts-devtest.php` | services + UI render on real `/boot` paths | 68 / 68 |
| `ts-webgui.php` | Unraid's own `build_pages()` + Markdown + `eval` pipeline, plus the Tools card group | 28 / 28 |
| `ts-webgui-json.php` | JSON branch of the page and of `api.php` | 5 + 5 |
| `ts-csrf.php` | `Api\Endpoint` with the real `var.ini` token | 14 / 14 |
| `ts-phase2.php` | field editor: apply, preview, ordering, add, UI render | 33 / 33 |

Total: **153 assertions, 0 failures.**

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
  `Menu="Tools"`, `Title="Template Studio"`, `Icon="cog"`.
- The body survives Unraid's Markdown pass and evals into real HTML with the
  live `$var['csrf_token']` embedded, inline CSS/JS present, no PHP notice.
- `?format=json` and `api.php` both return a valid envelope from a clean
  process; neither exposes a filesystem path.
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

Fixes: backups now encode the original filename
(`<stamp>-<seq>-<hash>-<filename>`), `Restore` reconstructs a deleted template
from the ID prefix plus that filename and writes create-only, a
`RecoveryIndex` powers a "Deleted templates" panel and a `recoverable` action,
the page header sets `Markdown="false"` and resolves the plugin through
`$docroot`, the `.plg` gained a remove block, and the build version now
includes seconds. `TemplateEditor::MODES` now accepts the documented union
(`rw`, `ro`, `tcp`, `udp`, empty), a new entry defaults its Mode from its type
(`rw` for Path, `tcp` for Port), and the editor suite covers every value.

`tests/suites/package.php` and the writer/API/editor suites guard all seven.

## 3. Still not verified

- A logged-in browser click-through: buttons, `confirm()` dialogs, flash
  messages, reload behaviour after restore/delete.
- CSP: whether the inlined `<script>` is accepted in every browser profile.
  Unraid sets `Content-Security-Policy: block-all-mixed-content`, which does
  not block inline script, but this was not exercised in a browser.
- The template appearing in Docker → Add Container (dockerMan reads the same
  directory; the file is valid XML with `<Name>`, `<Repository>`, `<Network>`,
  but the selector itself was not opened).
- The field editor's browser interactions: move up/down, remove, Add and
  Preview were rendered and exercised server-side, but not clicked in a
  browser. `app.js` was syntax-checked with `node --check`, not executed
  against the DOM.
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
interrupted earlier run before it starts.
