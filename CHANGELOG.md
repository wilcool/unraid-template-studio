# Changelog

All notable changes are documented here. Versions are the build time in
`Asia/Shanghai`: `YYYY.MM.DD.HHMMSS`, e.g. `2026.12.06.142629`.

## [Unreleased]

## [2026.12.07.091721]
### Fixed — the Actions column was clipped on the template list
- **The right edge of the list was cut off, so the Actions buttons were only
  half visible.** Under `table-layout: fixed` a cell's `width` is its *content*
  width, and the cells were content-box, so the 20 px of horizontal padding was
  added on top of every declared column width. Eight columns summed to
  1222 px inside a 1180 px panel; the table overflowed its own scroll box and
  the last column fell outside it. Cells are now `box-sizing: border-box`, so
  the declared widths are the real footprint, and the widths were re-budgeted
  to 1092 px — Actions grows from 170 px to 190 px because "Duplicate" is the
  widest label and two of them plus the grid gap and padding need it.
- **The list cannot silently overflow again.** `tests/suites/phase4ui.php` now
  asserts both halves of the contract: that table cells are border-box, and
  that the declared widths plus the select and actions columns stay within the
  1180 px panel.
- **The status and origin filters were still 333 px wide.** The previous round
  gave them a content-sized width via `.ts-filter`, but those selects also
  carry `.ts-input`, and `.ts-input` is declared later in the file with
  `flex: 1 1 320px` and `max-width: 520px`. Both selectors are a single class,
  so the later one won: the selects reverted to 333 px each and squeezed the
  search box down to 273 px. The override is now scoped to
  `.ts-toolbar .ts-filter` — two classes beat one regardless of source order —
  and the measured result is Status 212 px, Origin 118 px, search 420 px.
Tests: 848 assertions, 0 failures. Verified on a 7.4.1 device: the table
measures 1180 px inside a 1180 px panel with no horizontal scroll and no
clipped button, and all 170 on-device harness assertions pass.

### Added
- implement the last PRD requirements and withdraw ZIP export

### Fixed
- repair the editor, previews, list layout and settings hierarchy
- **ui:** stop the list table from overflowing its panel
- **ui:** make Compare dialog scrollable with line numbers and keep Source XML caret visible

## [2026.12.07.084757]
### Added
- **settings:** let the user clear the flash state uninstall keeps

### Fixed
- **ca:** keep test fixtures out of the submission scan

### Documentation
- **readme:** drop compatibility, testing, docs index and layout sections

## [2026.12.06.214213]
### Fixed — the editor, previews, the list and the settings page
- **The source editor looked empty while being edited.** Unraid's theme paints
  a focused `textarea` with the focus colour, and that rule is more specific
  than the plugin's transparent background, so the textarea's own fill covered
  the painted text behind it. The transparency is now re-asserted with the
  specificity to win, and the focus ring moved to the frame.
- **Format XML appeared to do nothing.** The formatted text was assigned to the
  textarea's `value`, which fires no `input` event, so the painted layer kept
  the old text — and because the textarea's glyphs are transparent, the editor
  showed no change. Programmatic writes now go through the editor so the layer
  and the gutter are repainted, and the message says what changed.
- **Previews had no line numbers.** The field preview and the source preview
  showed raw XML in a `<pre>`; a finding like "duplicate-config-name on line 7"
  had to be counted by hand. Both now render a gutter, and a finding inside a
  preview jumps to its line in the dialog.
- **A copied Config entry moved to the end of the file.** The browser placed the
  copy below its source, but the payload could only describe existing entries,
  so the server appended it and the preview disagreed with the screen. The
  order list now carries `new:<n>` tokens, and one token addresses each entry
  the same payload adds.
- **The list was visually broken.** `.ts-ellipsis` was applied directly to
  `<td>` elements, and its `display: block` took those cells out of the table
  box — the rows lost their top border and the Repository and Category cells
  drifted out of their columns. The clamp now wraps the content instead. The
  Configs column is removed by request, and the toolbar's status and origin
  selects size to their content instead of a shared 170px track.
- **The settings page was eight flat sections.** It is now four titled groups
  (Validation, Templates, Backups, Plugin data) with one-line purposes, and the
  fields inside each group state their role.
- **"Validation strictness" and "Advanced validation" read as a duplicate.**
  They were two sections, two stores and two save buttons with no stated
  relationship: one picks how strict the main pass is, the other which extra
  passes run. They are one group with one save. The profile no longer appears
  under the template defaults.
- **Every profile error was reported twice.** The compatibility layer called
  `validate()` again, so a finding appeared once from the profile and once
  restated under "Unraid Compatibility" — and with a strict profile it was
  judged by compatibility rules. The layer now adds only the checks the profile
  does not make.

Tests: 842 assertions, 0 failures. The new ones pin the copy's position
(`order` with `new:<n>`), the single-report rule for validation, the absence of
a Configs column, the ellipsis never sitting on a `<td>`, and the settings
grouping.

## [2026.12.06.202955]
### Changed — the last PRD requirements are implemented, ZIP export withdrawn
- **ZIP export and import are withdrawn from the spec, not postponed.** A
  template is a single `.xml` file and the plugin now says so everywhere:
  PRD FR-013, `API_SPEC` (the `POST /export/zip` endpoint is gone),
  `SECURITY.md` §6, `ROADMAP`, `UI_SPEC` and the README. Archive handling
  only exists to defend against archive path traversal, so removing the
  feature removes that whole threat surface rather than leaving a control
  documented for code that was never written.
- **`list` accepts `status` and `origin` filters (FR-002).** The dashboard
  cards are now links to the list they count, and the toolbar has real
  select fields. Both the catalog and the router validate against an enum:
  an unknown value widens the list instead of reaching the filter, so a
  crafted `status=…` cannot become a second behaviour to reason about.
  Filters are preserved across pagination — page 2 used to silently widen
  back to the whole catalog.
- **A Config entry can be copied (FR-007).** The copy button clones the card
  in the browser and sends it through the same `add` path "Add an entry"
  uses, so there is one write path, not two. The copy gets a `-copy` Name
  because two entries with the same Name make the derived ids ambiguous.
  A saved card has no Name control (its Name is in the summary), so the copy
  synthesises one — without it the server refused the add.
- **The source editor has line numbers and XML highlighting (FR-009).** A
  gutter and a painted `<pre>` sit behind an unchanged `<textarea>`, which
  keeps the caret, selection, undo stack, form submission and screen-reader
  behaviour; the textarea's own glyphs are transparent so the painted copy is
  what is seen. Highlighting escapes the whole document before adding spans,
  so template content can never inject elements. Without JavaScript the
  textarea is still the complete editor.
- **Validation findings carry a source line.** `DOMNode::getLineNo()` gives
  the real position libxml recorded during the parse, exposed as
  `TemplateDocument::lineFor()` and attached to every profile and layer
  finding. A finding that cannot be located reports `null` rather than a
  guessed line, and the issue list renders a button that puts the caret on
  that line.
- **The list shows Category and Configs again (FR-001).** The column was
  removed earlier for layout reasons; it is back with explicit widths and the
  table's minimum width raised, so Actions cannot be pushed off screen.
- **Save state is visible (UX §8).** clean → dirty → saving → saved →
  failed → conflict, rendered as a badge beside the file metadata. Unsaved
  edits arm `beforeunload`. `REVISION_CONFLICT` is handled on its own: the
  draft is kept, nothing is retried, and one explicit action reloads the
  current file — a generic "save failed" invite a blind retry that would
  overwrite somebody else's change.
- **Config entries can be dragged to reorder.** The up/down buttons stay and
  are the documented fallback (UI_SPEC §10 forbids drag-only ordering, and it
  is unusable by keyboard or touch). Only saved entries are draggable: a new
  card is appended by the server, so dragging one into the middle would show
  an order the write cannot honour.

### Added — settings the PRD asked for (FR-017)
- **Default appdata path.** A `/mnt/...` prefix that pre-fills a new
  template's Appdata entry. It is validated as a path (no `..`, no control
  characters, must start `/mnt/`) and then written as text — the plugin never
  opens, creates or probes it, so a typo costs a wrong default, never a
  filesystem access.
- **Backup location, as an enum.** `flash` or `appdata`, both constants. A
  dropdown of enumerated roots cannot be turned into an arbitrary write
  target, which is what a path field would allow (AGENTS rule 3).
  `BackupManager` resolves its root from the setting on construction;
  an unreadable settings file falls back to flash, the location that works
  without the array mounted.
- **Moving the history is copy → verify → switch → delete.** Each file is
  copied, re-read and hash-compared before the setting changes, and the old
  tree is removed only after the new location is persisted. A failure in any
  earlier step leaves the previous location and every restore point intact.
- **Validation strictness.** `compatibility` or `strict`, applied to every
  save/apply/validate that does not carry an explicit profile. It is surfaced
  as "Template Studio policy, not an Unraid requirement", the same wording the
  strict profile already uses.
- **`settings.json` joined `Config::SETTING_FILES`.** FilesystemAdapter and
  PluginDataPurger now read that one list, so a settings file cannot be added
  in one place and forgotten in the other — the purge would otherwise leave
  the new file behind.

### Fixed
- **A duplicate-config finding pointed at the wrong line.** The coarse field
  `config.name` was mapped to the first `<Config>` element, so a duplicate on
  the *second* entry sent the user to edit the first, valid one. Findings now
  name the entry (`config.<id>`) and a coarse `config.*` field resolves to no
  line at all — a wrong line is worse than none. Found on device; the offline
  fixture was single-line, where every answer is line 1.
- **The audit whitelist existed twice and had drifted.** `settings-save` logged
  an `appdata` key that the writer's regex allowed and the reader's separate
  array rejected, so the plugin failed its own audit assertion on a key it had
  just written. The whitelist is now `AuditLog::CONTEXT_KEYS`, used by both the
  writer and `Router::activity()`, and the writer additionally refuses any key
  not on it.
- **The backup-move preview reported appdata as not writable.** It checked only
  `dirname()`, and `template-studio/` does not exist before the first move, so
  a plainly writable share was reported unwritable. The check now walks up to
  the first existing ancestor.
- **`PageView::render()` read the global `Factory` for three settings
  panels.** It took injected services for everything else, which made the
  settings panels and the starter XML they feed untestable and let a test
  write to the real plugin directory. The filesystem adapter is now injected
  like the rest.

### Tests
- New suites `phase4` (43 assertions) and `phase4ui` (45): filter enums,
  entry copy through the `add` path, line numbers, settings validation, a
  real copy/switch/purge relocation in temporary roots, and the rendered
  markup each feature binds to. Total: **818 assertions**.

## [2026.12.06.193854]
### Added — explicit purge of the state uninstall keeps
- **Settings → Plugin data** clears what the uninstall deliberately leaves on
  flash. Because `Method="remove"` only removes code (rule 8: a deleted
  template is restorable only through its backup), a reinstall brought back a
  populated "Deleted templates" panel and "Recent activity" log with no way to
  drop them from the UI — they looked like leftovers of a plugin the user had
  already removed.
- Two scopes, because they cost the user different things. `orphans` (the
  first button) removes the backups of templates that no longer exist plus the
  operation log and local settings; templates still in the folder keep every
  version. `all` additionally removes the versions of existing templates,
  which drops every restore point, so it has its own button and confirmation.
  Neither ever touches a template file.
- **`PluginDataPurger`** owns the removal: fixed target names only, symlinked
  or out-of-root files refused, empty directories dropped with `rmdir` so a
  reinstall starts genuinely empty. The log is deleted and **not** rewritten.
  The first version kept one `purge-plugin-data` audit line so the action would
  not erase its own trail; on hardware that single line was enough for
  `AuditLog::tail()` to return a row, so "Recent activity" still reappeared
  after a reinstall. A purge that leaves a trace of itself is not a purge.
- **`purge-plugin-data` API action** (`POST`, `confirmed=1`, `scope`) returns
  the removed counts plus a fresh `summary` and the remaining recovery rows.
- **`ValidationSettingsStore::FILES`** exposes the fixed settings file name so
  the purger and the store cannot drift apart.

### Fixed — Community Applications scan findings
- **Test fixtures no longer register as Docker apps.** CA scans the repository
  recursively and treats every `*.xml` as a submittable app, so the 16-file
  corpus in `tests/fixtures/xml/` was reported as 10 unpullable `example/…`
  images, 3 `template_parse_failed` (the deliberately broken `malformed`/`xxe`
  inputs), 2 duplicate Docker apps (`airtrail-db` on `postgres:16-alpine`,
  `plex` on `ghcr.io/binhex/arch-plex`) and 1 `not_unraid_application`
  (`empty-template`, whose empty `Name`/`Repository` is the point of the test).
  All fixtures are now stored as `*.xml.fixture`: byte-identical, invisible to
  the scan, still addressed by logical name through `TsTest::fixture()` and
  `TsTest::corpus()`. Expected scan result is now 1 plugin, 0 Docker apps.
- **Repository icon follows the CA starter layout.** `ca_profile.xml` pointed
  `<Icon>` at the plugin's installed PNG, which the scan flags as not matching
  the starter layout. Added `icon.svg` at the repository root — a vector redraw
  of the same mark, geometry measured from the shipped PNG — and pointed the
  profile at it. `plugins/template-studio.xml` keeps the PNG, because that is
  the image Unraid renders in the Plugins row, so both surfaces still agree.

### Added
- **`community_apps` guard against stray XML.** The suite now fails if any
  `*.xml` exists outside `ca_profile.xml` and `plugins/*.xml`, and asserts the
  fixture corpus is still present under its `.xml.fixture` names — the failure
  mode above cannot silently return.
- **`docs/COMMUNITY_APPS.md` §1a** maps each of the 14 findings to its cause and
  records the rule (CA has no include-list) so the next XML file is added
  deliberately.

## [2026.12.06.173415]
### Fixed
- **release:** commit the release on develop so both branches stay in step

## [2026.12.06.170221]
### Added — Community Applications submission metadata
- **`plugins/template-studio.xml`** — the CA plugin wrapper (name, author,
  overview, `PluginURL`, support, project, read-me, category, `MinVer`, icon,
  license). Every value points at this repository; no placeholder link is left.
- **`ca_profile.xml`** — the repository profile CA requires before a submission
  can be finalized, with a non-empty `<Profile>`, the same icon and the
  canonical web page.
- **`tests/suites/community_apps.php`** — 37 assertions that mirror the CA
  Validate/Scan rules: both files parse, the profile and overview are
  reviewable, the icon URL resolves to a committed PNG, `PluginURL`, `MinVer`,
  `Support` and `Project` are byte-identical to the `.plg`, the version in
  `plugin/VERSION` matches the manifest and appears in this file, and none of
  the CA starter placeholders survive. `php tests/run.php community_apps` runs
  that suite alone.
- **CI runs the suite** in the PHP 8.2/8.3/8.4 matrix, so a metadata drift fails
  the build instead of the submission.

### Build — the `.plg` changelog is generated, not written
- **`plugin/make-plg.sh` reads `<CHANGES>` from `CHANGELOG.md`.** It extracts the
  one section matching `plugin/VERSION` and nothing else: `[Unreleased]` never
  ships, history never ships, and a missing, empty or misnamed section stops the
  build with the list of sections that do exist. XML metacharacters in the
  changelog are escaped, so a sentence that mentions `<FILE Name="...">` can no
  longer break the manifest.
- **Local builds still work.** A `VERSION=` override with no CHANGELOG section
  borrows `[Unreleased]`, so a throwaway build no longer needs a changelog entry
  of its own, while a release build must match a section exactly.
- **The `.plg` is written to a temp file and renamed after it parses as XML**, so
  a failed build can never leave a half-written manifest where `plugin install`
  would pick it up.

### CI — one release pipeline, tested like code
- **`.github/scripts/date_release.py`** plans the release: it parses
  `origin/main..origin/develop`, separates release-producing commits from
  docs/test/build/ci/chore/style, archives `[Unreleased]` under the new date
  version, regenerates the `.plg`, and refuses to publish a version that is not
  strictly newer than `plugin/VERSION` or a day that already has a tag or
  Release. `--dry-run` prints the plan and writes nothing.
- **Empty-body commits are no longer invisible.** `git()` stripped whitespace,
  and Python counts `\x1f`/`\x1e` as whitespace, so the record separators were
  deleted and every commit without a body disappeared from the range - the
  automation would have found "nothing to publish" on almost every run.
- **`GITHUB_OUTPUT` uses the block form** for multi-line values; the one-line
  `key=value` form made the runner reject the file, taking the PR body with it.
- **`.github/workflows/daily-release.yml`** gains a `dry_run` input, refreshes an
  existing automation PR instead of duplicating it, and pushes with
  `--force-with-lease` so it cannot overwrite commits it did not create.
- **`.github/workflows/publish-release.yml`** only publishes when
  `plugin/VERSION` actually changed in the push. A docs-only sync that touches
  `CHANGELOG.md` is no longer mistaken for a release, and the CHANGELOG section,
  the `.plg` version and its `<CHANGES>` block are validated before a tag exists.
- **`tests/release/test_release_automation.py`** - 44 tests over commit parsing,
  CHANGELOG-to-`.plg` extraction, and `prepare` in throwaway git repositories
  with a bare `origin`: release, sync, postponed, duplicate tag, duplicate
  section and dry-run. They also check that every `steps.<id>.outputs` and
  `inputs.<name>` a workflow uses is actually declared, since a typo there
  resolves to an empty string instead of an error. CI runs them in a
  `release automation` job.

### Fixed
- **docs:** document that the GitHub App has to be installed, not just created
- **ci:** merge an already-clean release PR instead of failing the run

## [2026.12.06.142629]

### Build — the version carries its build time again
- **`plugin/VERSION` is `YYYY.MM.DD.HHMMSS`**, the form `make-plg.sh` used
  before the pure-date experiment: `2026.12.06.142629`, not `2026.12.06`.
  Unraid only offers an update when the version string changes, so the time
  part is what lets two builds on one day be distinguishable - and it is now
  the same for release and local builds.
- **`date_release.py` compares versions numerically**, part by part, so
  `2026.12.06.090000` is older than `2026.12.06.100000`; a legacy date-only
  value is still read (and warned about) instead of failing the run.
- **"One release a day" is checked against the tag set** (`v<date>*` on
  `origin`) instead of two equal date strings, and the tag is
  `vYYYY.MM.DD.HHMMSS`.
- **`make-plg.sh` keeps local builds working**: a `VERSION=` override that has
  no CHANGELOG section borrows the unreleased section for `<CHANGES>` with a
  note, while a release build (VERSION untouched) still demands its exact
  section.
  `date_release.py verify` rejects any `.plg` that is not exactly this version.

## [2026.12.07]

### Changed — the manifest is generated from one source of truth
- **`plugin/VERSION` holds the release version** and `make-plg.sh` reads it, so a
  rebuild no longer invents a new timestamped version. `VERSION=` still
  overrides it for a one-off build.
- **`min="7.4.1"`** in the `.plg` (it said `7.0.0`) and **`<MinVer>7.4.1</MinVer>`**
  in the CA wrapper now agree, and both match the only release with an on-device
  test record. `MIN_VERSION=` overrides it if older firmware is tested later.
- **The `.plg` `<CHANGES>` block describes what the release actually ships**
  (template CRUD, source and field editors, backups and retention, Compose
  import, diff, three validation layers, CSRF-guarded JSON API, CA metadata)
  instead of the Phase 1/2 list it carried since the first build.

### Fixed — actions buttons share one style, and the plugin reads "Template Studio"
- **The four list actions are now truly identical.** Unraid 7's theme styles
  bare `<button>` elements with an orange gradient, uppercase, bold text and
  letter-spacing via `button[type="button"]:where(:not(.unapi *))`, whose
  specificity beat the single-class `.ts-btn`. Every `.ts-btn*` rule now uses a
  `.ts .ts-btn` selector (specificity above Unraid's) and explicitly resets
  `text-transform`, `letter-spacing`, `min-width` and `margin`, so the `<button>`
  actions (Duplicate/Delete) render exactly like the `<a>` actions (Edit/Download).
- **The Plugins page shows "Template Studio" instead of "template-studio".**
  Unraid's plugin list renders `plugins/<name>/README.md` as the row's name, so
  the plugin now ships a short README whose first line is the friendly name in
  bold (`**Template Studio**`) — matching the `**name**` format Unraid uses when
  no README exists. The `name` slug itself is unchanged (it must stay a no-space
  identifier, since it is also the install directory and icon path).
- **The repository README is rewritten** around features, installation, roadmap
  status and the MIT license instead of the old proposal-style text.

### Fixed — duplicate naming, actions layout, source validation, and CI
- **Duplicate now keeps name and filename in step.** Naming a copy
  `mi-gpt-copy222` produces `my-mi-gpt-copy222.xml` (the `my-` convention is
  applied and the name is sanitised to one safe path segment), instead of a
  `-copy.xml` filename that no longer matched what the list showed.
- **The four list actions are now visually identical and wrap two per row.**
  Edit/Duplicate/Download/Delete share one button style (the red `ts-btn-danger`
  was dropped so none stands out) and lay out as a 2×2 grid, so the Actions
  column stays narrow instead of four buttons jamming into one line.
- **The Source XML editor now previews and reports validation properly.** A new
  Preview button parses the textarea, shows the indented XML a save would write
  and the full validation result (nothing is written). Save's validation
  failures now surface the concrete error/warning list next to the buttons,
  not just a one-line message.
- **The Deleted-templates panel can now forget a template.** A Delete action
  runs the new `purgedeleted` action, which removes every backup of a
  deleted template (and only a deleted template — a live one is refused) so
  flash space can be reclaimed once a restore is no longer wanted.
- **GitHub Actions passes again.** The `package` job counted embedded files
  with `grep '<FILE Name='`, which the base64-shipped PNG icon is not, so the
  count (29) never matched the source tree (30). The check now excludes
  `*.png`, matching how `make-plg.sh` actually embeds the icon.

### Fixed — list usability and a stale plugin status
- **Row actions wrap two per row** (2×2) so the Actions column stays narrow;
  earlier they were a single non-wrapping row.
- **Status reads "OK", not "ok", and keeps its distance from the "N warn"
  badge** — the status word is uppercased and given an 8 px gap.
- **A duplicate's container name is now editable before it is written.** Clicking
  Duplicate opens an in-page dialog (native `<dialog>`, no browser `prompt()`)
  pre-filled with the current name; the chosen name is sent with the request.
  Without an explicit name, the copy re-derives its `<Name>` from the new
  filename, so `my-mi-gpt-copy.xml` no longer keeps the source's `mi-gpt`.
- **The template list shows a de-prefixed display name.** `my-mi-gpt-copy.xml`
  now reads "mi-gpt-copy" in the list (drops the `my-` convention and `.xml`),
  independent of any stale `<Name>` left in the file.
- **The WebUI field suggests `http://[IP]:[PORT:8080]`** as its placeholder.
- **The Source XML "Validate" button is gone.** Save already parses and
  validates before writing, so the separate step only invited a dead click; a
  malformed file is refused by Save and the error surfaces next to the buttons.
- **The template list and Recent activity are paginated.** Both panels page at
  20 rows with Previous / "Page x of y" / Next, driven by URL parameters, so a
  large library no longer renders one enormous page.
- **"Not available" in the Plugins status column.** The `.plg` had no
  `pluginURL`, so Unraid could not compare versions or check for updates. It
  now points at the published raw GitHub PLG.

### Added — backup deletion and a plugin icon
- A single backup version can now be deleted from the editor's backup list.
  The new `deletebackup` action is POST-only, requires `confirmed=1` and a
  safe backup name, and only works while the template still exists — the
  newest backup of a deleted template (the thing that makes it recoverable)
  cannot be dropped. The template file is never touched, and the response
  echoes the remaining versions.
- The plugin ships its own 128×128 icon. `make-plg.sh` installs the PNG into
  `plugins/template-studio/images/`, the `.plg` names it with `icon=`, and
  both `.page` headers use it, so the Plugins row and the Tools card show a
  real icon instead of the generic puzzle piece.

### Changed — preview dialog, formatted XML and a save that goes home
- Preview opens in a native `<dialog>` rendered at the page shell (it cannot
  live inside the editor's `<form>`), capped at 920 px, showing the XML Apply
  would write, its validation status, and Apply/Close actions.
- `TemplateSerializer::toXml()` pretty-prints with `DOMDocument`'s
  `formatOutput`, so Apply and Preview produce indented, readable XML instead
  of one long line. `preview.changed` is compared against that same
  normalised serialisation — otherwise a file that was merely re-indented
  would report a change that never happened.
- A successful Save returns to the template list with a "saved" notice;
  Apply, Restore and backup deletion report through the same notice banner
  instead of reloading. Download / New Template / Edit / Cancel now share one
  button box, and the table, card, badge, breadcrumb and responsive styles
  were tightened (720 px / 520 px breakpoints).

### Fixed — adding an entry and then previewing
- A newly added entry made Preview fail with "A new Config needs a Name and a
  Target. [INVALID_REQUEST]": the browser sent the `add` group as bare
  attribute objects while the server expects `{attributes:{…}}`. New cards
  now wrap their attributes, so several entries preview and apply in order.
- Two follow-on defects found while verifying: the wide-dialog rule was
  overridden by the later base `.ts-dialog` rule of equal specificity (fixed
  with `.ts-dialog.ts-dialog-wide`), and the duplicate audit entry used a key
  outside the activity whitelist (`from_origin` → `origin`).

### Verified — final pass of this round
- Local: `php tests/run.php` — **514/514 assertions**; `php -l` clean on all
  25 PHP files and both `.page` files; `node --check assets/js/app.js` clean;
  regenerating `template-studio.plg` produces byte-identical content (only the
  build timestamp differs).
- Device (Unraid 7.4.1): **173 assertions, 0 failures** across the six
  harnesses (68 + 30 + 52 + 14 + 5 + 4). Real HTTP with a short-lived session
  confirmed `api.php` `list`/`export` and `preview`/`apply` with the
  browser-shaped payload returning indented XML. A headless-Chrome probe of
  the rendered edit page exercised two new entries, the payload, the preview
  dialog, backup-delete confirmation, button geometry and the dialog width.
  All 20 pre-existing user templates were left untouched and every test
  artifact (probe template, backups, session, `/tmp` files) was removed.

### Fixed — every button in the browser ("Network or server error")
The UI posted every request to the page URL with `format=json`. nginx routes
`/[A-Z]…` through `try_files $uri /webGui/template.php`, and `template.php`
includes the page layout, which writes the chrome and only then evals the body.
The JSON envelope therefore arrived inside a 213 KB HTML document and
`response.json()` threw on every call: Create, Save, Validate, Preview, Apply
fields and the buttons under Source XML all failed the same way.
`Config::API_PATH` (`/plugins/template-studio/api.php`) is a real PHP file, so
php-fpm serves it with no layout around it. The page no longer pretends to be
an endpoint, and the download link uses the API as well (the page URL could not
even set `Content-Disposition`, because the layout had already sent headers).

A second, independent failure sat behind it: `local_prepend.php` validates
`csrf_token` on POST and then **unsets** the field and `X-CSRF-Token`, so the
plugin's own re-verification found nothing and answered `401 UNAUTHORIZED`. The
UI now sends the token twice — the field Unraid requires, plus `X-TS-CSRF`,
which `Csrf::provided()` reads. Verified over real HTTP: field only → 401,
field + header → 200.

### Changed — adding an entry is a card, not a form
"Add an entry" clones a server-rendered `<template>` into the entry list: the
new card is the same card as the existing ones (same markup, same three-column
grid, same width) and it appears after the last entry instead of inside an
"Add entries" panel. Its Name is editable there, Type starts at `Path` with
`Mode=rw` (`Port` switches it to `tcp`), `×` discards it, and `add` is now read
from the cards, so several entries can be added in one go. The accent marking a
new row is an inset shadow rather than a thicker border, which would have made
its inner grid 2 px narrower than its neighbours'.

### Fixed — small things the browser pass found
- Download, Edit and Cancel are `<a class="ts-btn">`; anchors were inline,
  content-box and baseline-aligned, so their height and text position did not
  match a `<button>`. They are now inline-flex with a fixed 28 px box.
- Timestamps were printed as the stored UTC string with a literal " UTC"
  suffix. They are now rendered with `date()`, i.e. in the server's own
  timezone (Asia/Shanghai in this case), and the "(UTC)" column labels are
  gone.
- The Source XML buttons had no visible feedback: the only flash was at the
  top of the page. They now paint a local `#ts-flash-editor` as well, and the
  transport error says what happened instead of only "Network or server error".

### Added — Phase 2 field editor
- `apply` action: the browser sends a change set (`fields` JSON), never XML.
  The server edits the retained DOM, so unknown elements, comments, processing
  instructions and namespaces still survive, and the write goes through the
  same validate → backup → temp → rename pipeline with a revision check.
- Field editor on the edit page: metadata inputs plus one collapsible card per
  Config entry with Type, Target, Mode, Default, Description, Display,
  Required and Mask. A value outside the documented set is offered as
  "(unchanged)" so opening the page cannot rewrite a file by accident.
- Field ordering: move up/down on each entry, sent as an `order` group. Only
  `<Config>` elements move; a duplicate id is refused, an unknown id is
  `NOT_FOUND`, and an id removed in the same payload is skipped.
- Add and remove entries through the same change set.
- `preview` action: a dry run that returns the XML `apply` would write plus its
  validation (from a fresh parse, exactly like `save`), writing nothing and
  creating no backup. The editor's Preview button renders it.
- `TemplateEditor` service with whitelisted container fields, Config
  attributes and documented values for Mode, Type, Display, Required and Mask.

### Fixed
- A full-width field could not fill its row: the base `.ts-input` carries
  `max-width: 520px` for the toolbar, which also capped inputs inside the field
  stack.
- Container inputs rendered empty in the field editor: the model keys are
  lower-case (`webui`) while the form uses XML element names.
- Internal links opened a popup window. Every href was query-only
  (`?view=list`); Unraid's global click handler runs `new URL(href)`, which
  throws for that form, so the link failed the `startsWith('/')` escape and was
  offered as a third-party link — sweet-alert, then `window.open`. All links
  now go through `Config::PAGE_PATH` and are absolute. The `.plg` `launch`
  value had the same problem plus a space (`Tools/Template Studio`).
- Delete and Restore used `window.confirm`. Replaced with a native `<dialog>`
  in the page shell, styled by the theme and closed by `<form method="dialog">`
  so no result plumbing is needed.
- "Add an entry" could only add one entry: the four inputs were read once at
  Apply time, so a second entry overwrote the first. Entries are now queued
  ("Add to list") with a removable list, and the four fields sit on one row.
- A working button could look dead: the only feedback target was the header
  flash, often scrolled out of view. Field actions also paint
  `#ts-flash-local`, next to the buttons, and Preview scrolls its panel into
  view.

### Fixed — the plugin had no entry in Tools
A Tools page only gets a card when its header says `Type="menu"`:
`MainContent::generatePanels()` returns an empty string otherwise, and fills
the grid from `find_pages($page['name'])`. A single `Menu="Tools"` page draws
no card; Unraid instead evaluates its body at the bottom of the Tools
overview, so the whole editor was rendered under the card grid and the menu
looked empty.

The plugin is now split the way Unraid's own Tools pages are:

| File | Header | Role |
| --- | --- | --- |
| `TemplateStudioGroup.page` | `Menu="Tools" Type="menu"` | draws the card group |
| `TemplateStudio.page` | `Menu="TemplateStudioGroup"` | the editor |

`generatePanel()` builds the href as `"/{path}/{name}"`, so the card still
points at `/Tools/TemplateStudio` and existing links keep working. The group
body stays non-empty: `build_pages()` drops a page with an empty body, and a
dropped group renders no cards.

### Verified on hardware — Unraid 7.4.1 (earlier pass)
159 assertions executed on a real server against the installed plugin, 0
failures: install, import, list, save, stale-save rejection, restore, delete,
recovery of a delete, hostile input, audit redaction, page rendering through
Unraid's own pipeline, both JSON entry points, CSRF with the live token,
uninstall, the Phase 2 field editor (apply, preview, ordering, add), and the
Tools card group. See
`docs/DEVICE_TEST_7.4.1.md`.

### Fixed on hardware — Phase 2
- Adding a Port entry, or applying any edit to a template containing one,
  failed with `INVALID_REQUEST`: `Mode` was validated against `rw`/`ro` only,
  while Port entries carry `Mode="tcp"`. The same check also refused the empty
  `Mode` that Variable and Device entries normally have. `MODES` now holds the
  documented union (`rw`, `ro`, `tcp`, `udp`, empty) and a new entry takes its
  Mode from its type.

### Fixed (found only on hardware)
- A deleted template was unrecoverable: `restore`/`backups` returned
  `NOT_FOUND` once the catalog row was gone. Backups now encode the original
  filename (`<stamp>-<seq>-<hash>-<filename>`), `restore` rebuilds the
  destination from the ID prefix plus that filename and writes create-only, and
  a new `recoverable` action plus a "Deleted templates" panel on the list view
  surface them. Violated AGENTS rule 8.
- "Newest backup" could be the oldest: names were compared with `strcmp`, so
  versions created in the same second tied on content hash. Ordering now
  compares the parsed (timestamp, sequence) pair, and the sequence is allocated
  per second rather than only on name collision.
- The page rendered as escaped source in a browser: Unraid passes `.page`
  bodies through Markdown before `eval`, which HTML-escaped the opening
  `<?php` of a body that never closes `?>`. The header now sets
  `Markdown="false"`.
- `__DIR__` in the page pointed at `dynamix/include/DefaultPageLayout/`, where
  the WebGUI evals the body, so the bootstrap require would fail. The page now
  resolves the plugin through `$docroot`.
- `plugin remove` left the code directory behind because the `.plg` had no
  `Method="remove"` block. Added; uninstall now removes code and keeps the
  flash state directory.
- Build versions were minute-resolution, so `plugin install` skipped a rebuild
  made in the same minute ("not reinstalling same version"). Now seconds.

### Added — Phase 1 completion
- Malformed templates now open in the editor as raw source instead of an
  error page: `TemplateCatalog::open()` tolerates parse failures only,
  the UI flags `malformed-xml`, and Save stays available so the file can
  be repaired. `get` returns `model: null` plus `parseError`.
- `activity` API action (`AuditLog::tail()`) and a "Recent activity" panel
  on the list view. Entries are re-whitelisted on read; Config values are
  never written to the log.
- New-template view accepts an `.xml` file picker. The browser reads the
  file into the editor, and `create` validates and writes it — no upload
  endpoint, no temporary server file.
- Validate is disabled when no CSRF token is available (it is a POST).
- `create`/`duplicate` repeat the filename-uniqueness check inside the
  pre-rename verifier, narrowing the overwrite race on a concurrent
  create.

### Fixed (review pass 3)
- `AuditLog::tail()` reads the last cap-sized window instead of returning
  nothing when rotation has left the file a single line above the cap
  (the rotation check runs before the append). A partially read first
  line is skipped. Both `record()` and `tail()` clear the stat cache so a
  same-request rotation is visible.
- Imported filenames are derived without cutting the `.xml` suffix and
  are trimmed to the server's length/leading-character rules.
- Create calls `reportValidity()`, so the filename `pattern`/`required`
  rules give immediate browser feedback despite Create being a button.

### Verified locally (review pass 3)
- `php tests/run.php` — 316/316 assertions, exit 0 (PHP 8.4.1).
- Headless Chrome: list + activity panel, malformed-source editor, import
  picker — no overlap, no notices.
- `node --check assets/js/app.js` passes.

### Added — Phase 1 API and UI
- `src/Api/Router.php` — 10 actions: `list`, `get`, `export`, `validate`,
  `backups`, `create`, `save`, `duplicate`, `delete`, `restore`. Plain
  arrays in, data arrays out, so endpoints are tested without a server.
- `src/Api/Endpoint.php` — HTTP shell: POST-only mutations, CSRF form
  field (fails closed), 4 MiB body cap, error-code→status mapping, no
  traces in responses.
- `src/Api/Csrf.php` — token from `$var` or `var.ini`; header-only tokens
  deliberately rejected (Unraid only checks the form field).
- `src/Ui/PageView.php` — dashboard/list, source editor, new-template and
  diagnostics views, server-rendered and escaped.
- `assets/css/app.css`, `assets/js/app.js` — inlined into the page so the
  UI does not depend on asset routing inside the plugin directory.
- `TemplateStudio.page` now serves the UI and, with `format=json`, the
  API; `api.php` is an equivalent direct entry point.
- Tests: new `tests/suites/api.php`; 289 assertions (was 217).

### Fixed (found in review)
- Save/DELETE TOCTOU: the destination revision is re-checked inside the
  pre-rename verifier (save/restore) and immediately before unlink
  (delete), not only before parsing.
- `create`/`duplicate` uniqueness now considers the *user* root only, so
  a user template may intentionally shadow a system template filename.
- Malformed XML on `validate` returns a validation result instead of a
  422/500, so the editor can show the parse error.

### Verified locally
- `php tests/run.php` — 289/289 assertions, exit 0 (PHP 8.4.1).
- Headless Chrome render of list, editor and new-template views: no
  overlap, no PHP notices, textarea sized to content.
- `node --check assets/js/app.js` passes.
- CLI endpoint smoke: `action=list` returns a valid JSON envelope.

## [2026.12.05] — Phase 1 service layer

### Added
- `src/Fs/PathPolicy.php` — single-segment `.xml` filename policy,
  backup-name and catalog-ID patterns, separator-normalised containment.
- `src/Fs/FilesystemAdapter.php` — the only filesystem entry point:
  allowlisted roots, `realpath` containment, symlink refusal, size cap
  before read, temp-file + verify + atomic rename.
- `src/Fs/BackupManager.php` — backups under
  `backups/<template-id>/<UTC>-<hash>.xml`, version-count and global
  byte-cap retention that never deletes the newest copy of a template.
- `src/Domain/` — parser retaining the DOM (`preserveWhiteSpace`, no
  entity substitution), document/model with dual-form Config
  (`default` + `value` + `hasTextValue`), serializer with targeted field
  edits, validator with basic/compatibility/strict profiles.
- `src/Catalog/TemplateCatalog.php` — stable `u-`/`s-` IDs, SHA-256
  revision, origin tagging, shadowed-collision reporting, search.
- `src/Service/TemplateWriter.php` — create/save/delete/duplicate/restore
  with revision checks, backup-before-write and reparse-before-rename.
- `src/Service/AuditLog.php` — capped, rotated JSONL with key denylist so
  values and secrets cannot be logged.
- `src/bootstrap.php`, `src/Factory.php` — explicit requires and the
  per-request composition root.
- Tests split into `tests/suites/` with `tests/support.php`; 217
  assertions (was 48).

### Changed
- `src/Config.php` now owns the fixed roots and limits; `Diagnostics.php`
  requires it instead of redeclaring constants.
- `create` rejects a taken filename instead of silently renaming;
  `duplicate` allocates `-copy`, `-copy-2`, ….
- Round-trip normalisation is documented: `&#13;` → `&#xD;`, `&quot;` →
  literal quote in text, XML declaration spacing. Semantics are unchanged
  and reparse yields an identical model.

### Verified locally
- `php tests/run.php` — 217/217 assertions, exit 0 (PHP 8.4.1).
- `make-plg.sh` embeds all 18 source files; PLG is valid XML; `build.sh`
  produces a real xz archive (magic `fd377a585a00`).

### Deferred
- Visual builder, XML import, ZIP export, diff, batch operations, settings.
  All on-device Unraid verification from Phase 0 still pending.

## [2026.12.05]

### Fixed
- Zero-byte template crashed the page with an uncaught `ValueError`
  from `DOMDocument::loadXML()`. Now reported as `empty`.
- `build.sh` produced a gzip stream named `.txz`; Unraid extracts `.txz`
  with `tar -xJf`, so the package was unusable. Now real xz, with a magic
  check that fails the build instead of shipping a bad archive.
- Same-day PLG rebuilds reused the version, so Unraid never saw an update.
- Oversized templates were read fully into memory; parsing now rejects
  anything above 2 MiB before reading.

### Changed
- Split the diagnostics page: `src/Diagnostics.php` is logic only,
  `src/DiagnosticsView.php` renders. `src/` no longer emits HTML.
- UTF-8 BOM is stripped before parsing (Windows editors add one) and flagged.
- `tests/run.php` added as the committed test entry point (48 assertions).

### Added
- `.gitattributes` forcing LF for shell, PLG, page, PHP and XML files.
- GitHub Actions CI (`.github/workflows/ci.yml`): PHP 8.2/8.3/8.4 lint and
  tests, artifact build, xz/PLG/CDATA/CRLF guards.
- `LICENSE` normalized from CRLF to LF.

## [2026.12.04]

### Added
- Phase 0 discovery report (`docs/PHASE0_REPORT.md`).
- XML fixture corpus: 13 synthetic + 3 real-world templates.
- Minimal PLG and read-only diagnostics page.
- `plugin/make-plg.sh` (self-contained local install) and `plugin/build.sh` (tarball).
- MIT license, development guide.
