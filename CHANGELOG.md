# Changelog

All notable changes are documented here. Versions are the build time in
`Asia/Shanghai`: `YYYY.MM.DD.HHMMSS`, e.g. `2026.12.06.142629`.

## [2026.12.08.043442]
### Added — the CA listing shows the four workflows
`plugins/template-studio.xml` now carries four `<Screenshot>` elements, in the
order a new user meets them: the template list, the editor, the Add Template
chooser, and manual creation. They point at GitHub Raw URLs for the images
already committed under `assets/screenshots/` on `main`, so the listing renders
without an upload step that could drift from the repository. `assets/ca/README.md`
records the authoring rules — the originals are committed as captured, real
interfaces only, sensitive values masked, and filenames kept stable when an
image is replaced so the XML references stay valid.

The plugin install URL, minimum version and every other metadata field are
unchanged; this release touches the listing and the documentation only.

### Changed
- **release:** plugin version bumped to `2026.12.08.043442` and the `.plg`
  rebuilt from `plugin/VERSION` so the manifest and the changelog agree
- **docs:** the README roadmap section is gone — heading, phase table and the
  prose that followed it. Every section before it is untouched

### Fixed — the dashboard cards compared the wrong thing
Picking **User (editable)** marked both origin cards active, because the
highlight tested "is any origin filter set" instead of "is this card's own
value the one in force". Clicking through to System then showed a list of user
templates under a card that had also claimed to be selected. Each card is now
active only for its own value, so exactly one is highlighted.

A filter that matched nothing also handed out the empty-installation advice —
"create one in Docker → Add Container" — for a catalog that had templates, just
not that kind. It now says nothing matches the filter and how to clear it.

## [2026.12.07.210013]
### Changed — a release that develop already prepared is not re-stamped
`develop` owns the version, so a release can be finished by hand: stamp
`plugin/VERSION` with the build time, write the `## [version]` section, rebuild
the `.plg`. The job now recognises that and publishes **that** version instead
of minting a new build time on top of it.

The check is the one `verify` already applies: the value must be strictly newer
than the newest tag, its CHANGELOG section must exist and be non-empty, and the
committed `.plg` must declare it with a `<CHANGES>` block starting at
`### version`. All three or none: a bare hand edit to `plugin/VERSION` still
gets a fresh build time, because a version with no notes must not ship.

Without this, the next run would have stamped a second version for the same
batch of commits and left the prose written for the first one orphaned in a
section that could never be released.

## [2026.12.07.205607]
### Changed — the release notes are generated, not curated
`CHANGELOG.md` no longer carries a `## [Unreleased]` staging section. A release
is now one automated commit on `develop` that stamps `plugin/VERSION` with the
Shanghai build time and **prepends** a `## [YYYY.MM.DD.HHMMSS]` section built
from the pending Conventional Commits, then rebuilds the `.plg`. The PR into
`main` stays a full merge of `develop`, so both branches carry the same version
immediately and nothing has to be back-synced.

The staging section was a second source of truth: it had to be written by hand,
merged with the parsed commits, deduplicated against them, and emptied again
after every release. Its absence is what made the previous run fail —
`CHANGELOG.md must contain a '## [Unreleased]' heading` — on a changelog that was
otherwise correct. Hand-written prose is still welcome: it belongs in the
section for the version it ships with, which is exactly where the `.plg`
`<CHANGES>` reads it from.

`make-plg.sh` lost its `[Unreleased]` fallback for local `VERSION=...` builds for
the same reason: an override with no section now fails loudly instead of shipping
another version's notes. `date_release.py verify` no longer special-cases the
word "Unreleased", because nothing can leak from a section that does not exist.

### Added
- **phase4:** share bundles, GitHub repositories and one import pipeline
- **ui:** one page, one save, one XML display

### CI
- **release:** generate the CHANGELOG section from commits, drop [Unreleased]

### Fixed — found on the device, in the ZIP panel
Ticking a row whose Decision was `Skip` left the decision at `Skip`, so
"tick the row, press Import" wrote nothing. A conflicting row defaults to `Skip`
because overwriting is not something to do by accident, but once the user ticks
it the tick is the instruction: the row's writable action is selected for it.

The refusal for a zero-write import also collapsed two different situations into
one sentence. "Select at least one template to import" was shown to a user who
had one selected and set to `Skip` — an instruction that cannot be followed, on
a button that looked dead. The two causes now get their own message, and the
`Skip` one names the control that changes it. The Git panel had the same code
and the same fix.

## [2026.12.07.195500]
### Changed — one page, one save, one XML display
- **The Add Template chooser leads with the two everyday actions.** Create
  Manually is first and "Import an existing template" second; Compose, ZIP and
  Git follow. The `.xml` in the second title is gone — the page it opens is an
  XML editor, so naming the format twice said nothing.
- **The editor's two format-named buttons are just Format and Preview.** "Format
  XML" and "Preview source XML" both live inside an XML editor.
- **"Add an entry" and the Apply/Preview row are gone; Save is the only write.**
  The field panel is now a *view of the document*: every control sends its change
  to a new `fields-sync` action, which applies it with the same `TemplateEditor`
  a save uses and returns the resulting XML plus the panel re-rendered from it.
  The XML goes into the textarea and the panel replaces itself, so a name typed
  in the panel appears in `<Name>` and a line edited in the textarea appears in
  the panel — neither can hold a value the other lacks. Undo/Redo now stores the
  XML each step produced, so undoing writes that document back.
  Config entries are addressed by position (`#0`, `#1`, …) instead of the
  parser's derived `cfg-…` hash. The hash covers Name, Target and order, so
  renaming one entry changed the id of every entry after it — which is why a
  Name could not be edited in the panel at all.
- **A new entry is a copy of an existing one.** There is no blank skeleton to
  fill in: `Copy` sends the entry's attributes as `add` and the server writes it
  directly below its source. A skeleton card was a second description of an
  entry that did not exist yet — the duplicate a rename later desynchronised.
- **The list is sortable by Template and Modified, newest change first by
  default.** The headings are links, so a sort is a URL that works without a
  script and can be bookmarked; the arrow is in the label and `aria-sort` carries
  the direction. Sorting keeps the active search and filters, and the search form
  keeps the current sort.

### Fixed — the XML was clipped and could not be scrolled
The source editor painted its highlighted copy inside a box that could not
scroll horizontally and translated the copy with a CSS transform, so a long line
simply ran out from under the right edge — there was nothing to scroll to and no
part of the text beyond the frame could be read. Measured: `scrollWidth` equalled
`clientWidth`, so the frame reported "not scrollable" for a 208-character line.

Every XML display now comes from one emitter (`src/Ui/XmlView.php`) with one
structure: a frame, **one** scroll box, a `position: sticky` gutter and a `<pre>`
as wide as its longest line. The editor's textarea is an absolute overlay of the
painted copy — that way the `<pre>` decides the width (a textarea cannot size
itself to its content) and the textarea inherits it exactly. The same block
renders both preview dialogs and the diff, which used to have their own paddings
and their own gutter.

### Fixed — the import plan's Decision column was cut off
The last column holds a `<select>` and a `Compare` button. Under auto table
layout the widest cell decided the column widths and the table grew past its
scroll box, so the only column with a control in it was clipped — and the
"Import selected" button below it looked dead because the row it acted on could
not be set. The table now has a fixed layout with an explicit per-column budget
and the decision cell lays its two controls out in a wrapping row.

### Fixed — a finished ZIP import left the archive in the page
The archive was held as a base64 string and the plan table stayed on screen
after the write, with the file picker still holding the same file. A successful
import now releases the archive, clears the picker and returns to the list with
the count (`?view=list&notice=imported&count=N`), where the new templates are.
A request that fails keeps the archive so the import can be retried; an import
that writes nothing reports why instead of looking successful.

### Fixed — four defects found on a 7.4.1 device, after the structural tests passed
- **The Add Template chooser was 4+1, not 5.** The grid used `auto-fit`; at the
  panel's 1180 px the fifth card wrapped onto a second row. Five explicit
  columns now, with breakpoints at 1020 px (three across) and 720 px (one).
- **A button marked `hidden` was still visible.** `.ts .ts-btn{display:inline-flex}`
  out-specified the `[hidden]` UA rule, so "Import selected" and "Discard clone"
  showed before there was anything to import.
- **The import plan's filter box was unusable.** It rendered as an 84 px stub
  beside "Select all importable", because the input's `flex: 1 1 260px` applied
  to an unsized wrapper rather than to the input; it carried no visible hint,
  and its `aria-label` was assigned twice so the shorter text silently won. The
  wrapper is now sized, the field has a placeholder, the label is assigned once,
  and the filter matches the filename explicitly instead of re-reading the row
  identity.
- **`zip-export-preview` left a ZIP behind on every call.** It built a complete
  archive to report its size and discarded the path, so the temp directory grew
  by one archive per preview — measured, three 2204-byte files from one
  acceptance run. The archive is now deleted in a `finally`.

Each one is pinned by an assertion: the first two in the browser probes and in
`tests/suites/phase4ui.php`, the third in the live browser run and in
`phase4ui`, the fourth in `phase4import` and in `ts-import-http.sh` — with the
streamed export and the dry run asserted in **separate** windows, because one
window is what hid the cause.

### Fixed — the offline suite failed about one run in eight

Not a product defect, and not in the plugin: `TsTest::tempDir()` named its
directories `<pid>-<counter>`, PIDs are reused, and a run could therefore inherit
the files of an earlier run that had crashed before cleanup. On Windows it
surfaced as `create my-alpha.xml` failing with "already exists" in a suite that
had just created an empty directory. 385 such directories had accumulated.

Directories now carry a random suffix and are cleared if they exist; cleanup
retries after `chmod` because git writes loose objects read-only and `unlink()`
refuses them on Windows (the `phase4git` directory survived every run because of
this); and a sweep removes directories whose pid is no longer alive. Measured
after the fix: 12 consecutive full runs, 0 failures, 0 leftover directories.


## [2026.12.07.171658]
### Changed — Phase 4 rebuilt as template import and export
- **The Share page and the Repository page are gone.** Both were destinations a
  user had to learn for what are really two importers. Bulk export is now a
  button in the template list's batch toolbar, next to Delete selected; every
  import is a mode of Add Template. The nav is Templates / Diagnostics /
  Settings again.
- **Add Template asks how first.** `?view=new` is a chooser of five cards —
  Docker Compose, an existing `.xml`, a ZIP archive, a Git repository, or manual
  creation — and each one links to a page showing only that. Previously one page
  stacked a Compose picker, an `.xml` picker, a filename box and a raw XML
  textarea, so the actual choice was invisible.
- **One import pipeline for ZIP and Git.** Validation, duplicate-name detection,
  conflict classification and the atomic write are one implementation
  (`Import/TemplateImportPipeline`), so "a name that exists is never overwritten
  silently" and "a replace keeps a backup" cannot drift between sources. Compose
  keeps its own fan-out: it generates templates rather than carrying files.
- **Create Manually is the editor's own form.** The same field panel, Config
  cards and source area as the Edit page, from the same builder and the same
  change-set payload. Only the identity differs: a filename input instead of a
  heading, no revision, and Create instead of Apply fields.

### Added — ZIP
- **Import from ZIP** in Add Template: choose, analyse, review, import. Every
  XML entry is validated and compared with the local folder before anything is
  written; non-XML entries and unsafe names are reported rather than dropped.
- **Bulk export** from the template list: select, Export ZIP, one archive of the
  selected `.xml` files. No manifest, no README, no images, no JSON — the
  archive is a transport for templates, not a package format.
- Archive safety unchanged from the previous bundle codec and now exercised by
  the import suite: basename reduction (Zip Slip is impossible by construction),
  absolute/backslash/`..` refusal, symlink detection, 200 entries, 2 MiB per
  entry, 8 MiB unpacked, 4 MiB archive, 200:1 bomb ratio, declared sizes
  verified against bytes actually read.

### Added — Git
- **Import from Git Repository**: an https clone URL, an optional branch, an
  optional folder and an optional read-only token. Clone, scan up to three
  folder levels, choose, import, forget.
- **`git` is invoked as a subprocess with an argv array** — no shell. Only
  https reaches it; userinfo, a query string, a non-443 port, `ext::` and a
  leading dash are refused before argv. The environment is allowlisted rather
  than inherited, `core.hooksPath` points at an empty directory, submodules are
  not recursed, and `protocol.allow=never` refuses an `insteadOf` rewrite into
  `ext::sh`.
- **The token is never stored.** It rides in the child's environment through a
  one-shot `credential.helper`: not in the URL, not in argv, not in
  `.git/config`, not in a log line, and scrubbed from git's stderr.
- **The clone is temporary and cannot outlive its import.** One `0700`
  workspace under the system temp dir, an opaque validated id, removal in a
  `finally` by both import and discard, and a two-hour TTL sweep on page load
  for a process that died before either.

### Removed
- The `Share` page, the `Repository` page and their nav entries.
- `repo-get`, `repo-save`, `repo-test`, `repo-scan`, `repo-file`,
  `share-export`, `share-import-preview` and `share-import`.
- The GitHub REST client, the tree cache, the 10-minute refresh window, the
  quota arithmetic and `repository.json` — there is no stored credential left to
  protect. A server upgraded from the previous build keeps that file until
  "Clear plugin data" removes it.
- Primary-repository management, update checks, upload, sync and any remote
  write.

### Tests
- New suite `tests/suites/phase4import.php` (206 assertions): hostile archives
  built byte by byte, path scanning depth 0–3, URL policy, workspace traversal
  and TTL sweep, every import class, byte-exact round trip, replace-with-backup,
  and a real local `git clone` proving shallow depth, no hook execution and no
  credential in `.git/config`.
- The withdrawn `phase4share` and `phase4repo` suites and their six device
  harnesses are removed; the archive and import assertions they carried now live
  in `phase4import`.


## [2026.12.07.183000]
### Added — Phase 4.2 repository foundation (M1)
- **A primary GitHub repository can be configured, probed and listed.** One
  repository, one branch, an optional template folder. The configuration lives
  in `repository.json`; with no such file the plugin makes no outbound request
  at all, which is the rule the phase is built around rather than a switch.
- **One tree request lists the whole repository.** `GET /git/trees/{branch}?recursive=1`
  accepts a branch name directly, so a scan is one request instead of the
  resolve-branch → resolve-commit → fetch-tree chain. Files are filtered by
  depth (0–3), extension, entry type and size; every rejection is reported with
  its reason instead of being silently dropped.
- **Recognition is two-stage.** A candidate costs nothing to list; confirming a
  file is a template costs one blob request. The page spends at most
  `VERIFY_BUDGET` (8) of those per visit, so a 500-file repository degrades
  instead of exhausting the quota in one page view. Verdicts are cached by blob
  sha, so an unchanged file is never re-read.
- **A 10-minute cache with an ETag.** A cache hit costs zero requests; an
  expired one costs one conditional request and a `304` costs no quota. There
  is no background refresh and no timer anywhere.
- **Rate limiting keeps the list.** A `403` with `X-RateLimit-Remaining: 0`
  serves the stale snapshot with GitHub's reset time instead of an error, and
  blob shas stay usable for the download step.
- **Permission is probed, never inferred.** Only `permissions.push === true`
  reports `write`; anonymous access is `read` and can never be `write`; a
  rejected token keeps the configuration, disables writing and says so.
- **Outbound requests go through one policy.** `https` only, no userinfo, no
  query string on a user-typed address, ≤ 2048 characters, every resolved
  address checked against an explicit private-range list, and up to three
  redirects re-validated on every hop. The address is pinned with
  `CURLOPT_RESOLVE` so the check and the connection cannot disagree.
- **The token is never rendered, logged or echoed.** The page shows `hasToken`
  and the last four characters; `repository.json` joins
  `Config::SETTING_FILES`, so clearing plugin data also clears the credential.
- Measured on 7.4.1 while building this: api.github.com answers `403 Request
  forbidden by administrative rules` without a `User-Agent`, TLS verification
  works with the shipped CA bundle, a `304` needs no token refresh, and
  `FILTER_FLAG_NO_PRIV_RANGE` allows `100.64.0.0/10` and multicast — which is
  why the refused ranges are listed explicitly.
- **The repository status strip was invisible on the dark theme.** It set
  `background: #fafbfc` while inheriting the theme's `#f2f2f2` text: contrast
  ratio ≈ 1.1:1, so the line rendered as pale grey on near-white. Measured with
  `getComputedStyle` in a browser, and visible only in a screenshot — every
  server-side assertion passed. The strip now uses the same translucent grey as
  the rest of the stylesheet, and the state colours reuse its palette
  (`#2e9e5b` / `#d08b1f`) instead of a second set. This is the file's own first
  rule ("colours are neutral and use currentColor / translucent greys"), which
  the new block had broken.
- **BBCode in a template's `<Overview>` showed as literal brackets.** Community
  Applications descriptions use it and the native UIs render it, so
  `[b]Agent-Zero[/b]` appeared beside the name and read as a fault in this
  plugin. Markup is now stripped to plain text through an allowlist of known
  tags — a generic pattern also ate ordinary bracketed words
  (`[brackets]` lost its brackets) — and stripped *before* clipping, so a
  truncated summary is not cut inside a tag.
- **The verify budget was a fixed 8, so 132 candidates took 17 visits.** The
  budget now follows the quota the scan reported: everything the hour can hold,
  minus a 5-request reserve (verification must never consume the one request
  needed to notice the repository changed; 20 was a third of the anonymous
  budget and left seven affordable reads unused), capped at 60 so one page does not become a
  sixty-request operation. There is a floor the formula cannot hide — anonymous
  access is 60 requests an hour against 132 candidates — so the page now states
  how many files are unchecked, what one costs and what would raise the limit.
  An unexplained count of "not checked" rows reads as a bug; with the reason it
  reads as the quota it is.
- **"Clear plugin data" now clears the repository cache.** The snapshot is
  disposable by design, but a button that says "everything this plugin keeps"
  should not leave a copy of someone else's repository listing behind — and its
  file names are key hashes a purger cannot recompute, so the directory is
  walked with every entry still going through the same containment check as any
  other target. `repository.json` was already on `Config::SETTING_FILES`, so the
  credential went with it.
- **The repository table was 248 px wider than its panel.** Measured in a
  browser on the device: with auto layout the widest cell decided the Template
  column, one long `<Overview>` line made it 913 px, and the table ran 248 px
  past the 1180 px panel. Same defect and same fix as the template list in the
  previous phase — fixed layout, an explicit width for all four columns
  (460/380/92/116), and the column class on both the head and the body so the
  declared widths actually bind.
- **An omitted branch means the repository's default, not `main`.** Measured
  on 7.4.1: the linked repository's default branch is `master`, the store
  defaulted the branch to `main`, and every scan answered `404` — reported as
  "the repository may not exist, may be private, or the token may not have
  access", none of which was true. Three changes, each with a test: the branch
  field is stored empty rather than guessed, the first scan asks the API for the
  default and saves the answer so later scans cost one request, and a tree `404`
  now reports `BRANCH_NOT_FOUND` naming the branch while a repository `404`
  keeps its own meaning.
- **A LAN address is refused when it is saved, not when it is first used.**
  Measured on 7.4.1: `https://192.168.2.1/tpl` passed the save path (its syntax
  is valid), the page said "Saved", and the first scan then refused it. The rule
  is "internal addresses are refused with no override", and refusing later reads
  as an override to whoever just saved it. The save path now rejects a private
  IP literal without resolving anything, so a save still works with the network
  down; hostnames are resolved immediately before each request, where the check
  can actually prevent a connection.
- 231 new offline assertions (`tests/suites/phase4repo.php`), run against a
  scripted transport so "zero requests" is an assertion rather than a claim.

## [2026.12.07.115146]
### Fixed — the export form could not authenticate (second attempt, correct)
- **The first attempt was wrong and is reverted.** It made the guard accept
  "the prepend must already have verified this", detected with
  `function_exists('csrf_terminate')`. That proves the prepend was *loaded*,
  not that it *ran*: the CLI harness loads it and never checks, so a token-less
  POST was waved through — 7 on-device assertions that had passed went red.
  A guard must never be satisfied by an inference about another component.
- **The fix now hands our own comparison a token it can actually read.**
  The export form sends the token twice: `csrf_token` for the prepend, which
  consumes it, and `ts_csrf_token` for us, which the prepend does not know.
  Verification stays strict and local; nothing is inferred.
- Export delivery is unchanged (native form, so the browser owns filename,
  progress and large bodies). The `fetch()` path still uses `X-TS-CSRF`.

## [2026.12.07.114500]
### Fixed — ZIP export failed with 401 UNAUTHORIZED
- **Exporting a bundle always answered `401 Invalid or missing CSRF token`,
  while every other button worked.** Unraid's `local_prepend.php` compares
  `csrf_token` on every POST and then `unset()`s it, so the plugin's own second
  comparison had nothing left to read. Every `fetch()` call sends the token a
  second time in `X-TS-CSRF`, but export is a native `<form>` submit — a form
  cannot set a request header, so the header was absent and the check failed
  by construction. Measured on a 7.4.1 device: field only → 401, field plus
  header → passes and returns the archive.
- The second comparison now also accepts the prepend's verdict. That verdict
  is not an assumption: the prepend terminates the request with 403 for any
  POST whose token is missing or wrong, so a request that reaches the plugin
  has already been compared. Detection uses `function_exists('csrf_terminate')`
  (the prepend's own function) so it fails closed if Unraid ever renames it.
  Header-bearing requests still go through the plugin's own comparison, which
  keeps CLI and header-less JSON callers honest.
- No change to how export is delivered: still a native form so the browser
  handles filename, progress and large archives itself.

## [2026.12.07.113259]
### Added — Phase 4.1: share bundles (ZIP export and import)
- **A bundle is a plain ZIP of XML files.** No manifest, no README, no images,
  no checksum file, no directory nesting. Everything a manifest would say is
  already in the XML (`<Name>`, and the validator's verdict), so a sidecar
  would be a second source of truth. A fourth nav item, **Share**, exports a
  selection and imports an archive.
- **Import is a two-step plan, not a blind extract.** Analyse classifies each
  entry as New / Identical / Conflict / Invalid / Duplicate name / not XML, and
  shows the local file it would collide with. Then Import applies per-entry
  decisions. Only New defaults to importing; an overwrite is never a default.
- **Zip Slip is removed by construction, not filtered.** An entry's destination
  is its **basename**; the directories inside the archive are never
  concatenated into a path, so no encoding of `..` or absolute path can produce
  a write outside the template root. A basename collision across directories is
  an error for both entries, not a silent winner.
- **Every limit is enforced against real bytes, never the directory's claim.**
  4 MiB archive, 200 entries, 2 MiB per entry, 8 MiB unpacked, 200:1
  compression ratio. The read loop counts what it actually gets and aborts, so
  a lying central directory cannot stream an unbounded amount into memory.
  The 4 MiB figure comes from the device's `upload_max_filesize` of 2 MiB: the
  archive travels base64-encoded in a form field (~5.7 MiB on the wire), which
  fits inside `post_max_size` (8 MiB) where a file upload would not.
- **Imports are byte-exact.** No reserialisation: export then import yields an
  identical file, and the write's verify callback compares SHA-256 rather than
  re-parsing, because parsing would not prove the bytes matched.
- **Replace backs up first**, using the same `BackupManager` path deletion and
  save use, so the replaced version stays restorable from the existing Backups
  UI. `import` on a conflict and `replace` on a new entry are both refused
  rather than downgraded to the nearest legal action.

Two bugs found by the suite during implementation, both fixed:

- A Conflict entry carried no bytes: they were attached only in the New branch,
  so `replace` failed at write time with "the entry could not be read". A
  conflict is importable as Replace, so it needs the incoming bytes too.
- Classification used the class field as its own failure signal, but
  `recognise()` only *demotes* to Invalid and leaves the class alone on success
  — every valid template was rejected while still holding the initial Invalid
  value. The reason string is the signal.

Also: symlink detection now reads the Unix mode through
`getExternalAttributesIndex()`. `statIndex()` does not expose `external_attr` on
this libzip build, and a check that silently reads nothing is worse than none.
The test constructs such an archive byte by byte, because PHP's `ZipArchive`
cannot produce one (`setExternalAttributesIndex()` is accepted but does not
survive `close()` here — measured).

Tests: 975 assertions (125 new). Verified on a 7.4.1 device below.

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
