# Development Guide

## Prerequisites

- An Unraid **7.4.1** test system (the declared minimum; see
  `docs/COMMUNITY_APPS.md`).
- A local PHP **8.2+** CLI for syntax checks (`php -l`). Unraid 7.3.4+
  ships PHP 8.4; do not use 8.3+-only language features without checking
  the support matrix.
- No Node.js, database or Docker Socket is required by the plugin.

## Repository layout

``` text
plugin/
  template-studio.plg           generated, self-contained (local install)
  VERSION                       release version read by make-plg.sh
  make-plg.sh                   regenerate the PLG from plugin/source
  make-icon.py                  regenerate the 128x128 PNG icon (pure Python)
  build.sh                      build plugin/archive/template-studio.txz (real xz)
  source/usr/local/emhttp/plugins/template-studio/
    TemplateStudio.page         entry page (HTML only)
    images/template-studio.png  plugin icon (installed via a base64 Run block)
    api.php                     JSON + XML-download endpoint (same dispatcher)
    src/bootstrap.php           explicit require list (no autoloader)
    src/Config.php              fixed roots and limits
    src/Error/                  single exception type + API error codes
    src/Fs/                     path policy, adapter, backup manager
    src/Domain/                 parser, document, serializer, validator
    src/Catalog/                template catalog (ID -> file resolution)
    src/Service/                write transaction, audit log
    src/Api/                    router, HTTP shell, CSRF, JSON envelope
    src/Service/RecoveryIndex.php  deleted-but-restorable templates
    src/Service/SettingsStore.php  local settings (appdata prefix, backup location, strictness)
    src/Service/BackupRelocator.php  verified copy/move of the backup history
    src/Ui/PageView.php         list / editor / new / diagnostics views
    src/Factory.php             per-request composition root
    src/DiagnosticsView.php     Phase 0 page (presentation only)
    assets/css|js/              same-origin static assets with content-hash cache keys
tests/
  run.php                       test entry point (runs every suite)
  support.php                   assertion harness (no PHPUnit)
  suites/                       phase0, filesystem, parser, catalog, writer, api,
                                diff, editor, compose, phase4, phase4ui, package,
                                community_apps
  fixtures/xml/                 corpus (synthetic + real-world), stored as *.xml.fixture
```

`src/Diagnostics.php` holds the Phase 0 scanning helpers; `src/DiagnosticsView.php`
renders HTML. Keep that split — it is what makes the parser testable without
capturing output. Phase 1 services never emit output and never read
`$_GET`/`$_POST`; only `src/Api/Endpoint.php` touches superglobals.

### Unraid page and packaging contract (verified on 7.4.1)

These rules broke the plugin on real hardware while every service-level test
passed. `tests/suites/package.php` guards them.
1. A `.page` body goes through Unraid's Markdown parser before `eval` unless
   the header sets `Markdown="false"`. A body that opens with `<?php` and
   never closes `?>` gets its opening tag HTML-escaped, so the browser
   renders source text instead of the UI.
2. The body is evaled from `dynamix/include/DefaultPageLayout/evalContent.php`,
   so `__DIR__` resolves to that directory. Resolve the plugin through
   `$docroot`, which `webGui/template.php` sets.
3. `plugin remove` only executes `<FILE>` elements tagged `Method="remove"`.
   Without one, uninstall deletes the `.plg` and leaves the code directory in
   `/usr/local/emhttp/plugins/` behind.
4. `plugin install` skips a rebuild whose version string is unchanged
   ("not reinstalling same version"). The release version therefore lives in
   `plugin/VERSION` and is reused by every build; while iterating, build with
   `VERSION=$(date +%Y.%m.%d.%H%M%S) bash plugin/make-plg.sh` to force a
   reinstall, then regenerate once more before committing.
5. A Tools page needs **two** `.page` files to get a card.
   `MainContent::generatePanels()` returns `''` unless
   `$page['Type'] == 'menu'`, and it fills the grid from
   `find_pages($page['name'])`. A single `Menu="Tools"` page therefore gets no
   card at all: Unraid evaluates its body at the bottom of the Tools overview
   instead, so the whole editor appears under the card grid (and an empty body
   looks like the plugin does not exist). Split it:

   | File | Header | Role |
   | --- | --- | --- |
   | `TemplateStudioGroup.page` | `Menu="Tools" Type="menu"` | draws the card group |
   | `TemplateStudio.page` | `Menu="TemplateStudioGroup"` | the editor itself |

   `generatePanel()` builds the href as `"/{path}/{name}"`, so the group page
   keeps the URL at `/Tools/TemplateStudio`. The group body must stay non-empty
   (a comment is enough): `build_pages()` drops a page whose body is empty, and
   a dropped group renders no cards.
6. Every internal link must be **absolute**. Unraid installs a global click
   handler on `a` in `dynamix/include/DefaultPageLayout/BodyInlineJS.php`:

   ```js
   var dom = isValidURL(href);       // new URL(href)
   if (dom == false) {
     if (href.startsWith('/')) return;                        // internal, leave it
     if (gui_pages_available.includes(href.split('/')[0])) return;
   }
   e.preventDefault(); swal({title: "External Link", ...}, function (ok) {
     if (ok) window.open(href, target);                       // new window
   });
   ```

   A query-only href such as `?view=list` throws inside `new URL()`, does not
   start with `/`, and is not a known GUI page, so the guard treats it as a
   third-party link: a sweet-alert, then `window.open`. Users see a popup
   window instead of in-page navigation. Emit `Config::PAGE_PATH . '?…'`
   (`/Tools/TemplateStudio?view=list`) and the guard returns early. The same
   applies to the `.plg` `<ENTITY launch>` value, which must not contain a
   space.
7. The JSON API cannot live on the page URL. nginx routes every `/[A-Z]…`
   request through `try_files $uri /webGui/template.php$is_args$args`, and
   `template.php` includes `DefaultPageLayout.php`, which writes the page
   chrome and only then evals the body. Anything the body echoes is therefore
   embedded in an HTML document: `GET /Tools/TemplateStudio?format=json&action=list`
   answered `200 text/html` with 213 KB of layout, so `response.json()` threw
   and every button reported "Network or server error". Use
   `Config::API_PATH` (`/plugins/template-studio/api.php`); nginx hands a real
   `.php` file straight to php-fpm and the envelope is the whole body. This
   also applies to `export`: a download link on the page URL cannot set
   `Content-Disposition` at all, because the headers are already sent.
8. A POST needs the CSRF token **twice**. `webGui/include/local_prepend.php`
   validates `csrf_token` (form field or `X-CSRF-Token`) on every POST and then
   `unset()`s both, so the plugin's own re-verification always saw nothing and
   answered `401 UNAUTHORIZED` — while CLI harnesses, which never go through
   the prepend, passed. Send the field (Unraid requires it) plus `X-TS-CSRF`
   (the plugin's copy, read by `Csrf::provided()`).
9. Store timestamps as UTC ISO-8601 (audit log, revisions) and **render** them
   with `date()`. Unraid's prepend calls
   `date_default_timezone_set(substr(readlink('/etc/localtime'), 20))`, so
   `date()` is already the timezone set in Settings → Date and Time. Printing
   the stored string with a literal " UTC" suffix showed the wrong clock on
   every server that is not on UTC.
10. **Never put a binary file (PNG) inside `<INLINE><![CDATA[…]]></INLINE>`.**
   XML 1.0 forbids the control bytes a PNG header contains, so the generated
   `.plg` stops being well-formed and `plugin install` silently keeps the
   previous version installed — the icon never appears and no error is
   obvious. `make-plg.sh` skips `*.png` in the CDATA loop and ships the icon
   as base64 inside a `<FILE Run="/bin/bash">` block:
   `echo '<base64>' | base64 -d > …/images/template-studio.png`. Name it in
   the `.plg` (`icon="template-studio.png"`) and in both `.page` headers, and
   create the `images/` directory in the install Run block. The `]]>`
   guard alone does not catch arbitrary control bytes. **CI's embedded-file
   count must therefore exclude `*.png`** (`find … ! -name '*.png'`): the icon
   is not a `<FILE Name=…>` entry, so counting it made the `package` job fail
   with 29 embedded vs 30 on disk.

Ten rules in total; `tests/suites/package.php` guards all of them.

The `source/` tree mirrors the install target one-to-one:
`plugin/source/usr/local/emhttp/plugins/template-studio/` is copied to
`/usr/local/emhttp/plugins/template-studio/` on the server. Keep the
mirror intact — do not "flatten" paths during build.

**Why pages stay at the plugin root:** Unraid's menu scanner looks for
`*.page` in the plugin directory itself. Logic belongs in `src/` and
`api/`; pages should only wire includes and render.

## Build

``` bash
bash plugin/make-plg.sh    # self-contained .plg (files embedded as INLINE)
bash plugin/build.sh       # .txz tarball for distribution
```

Both scripts are idempotent. `make-plg.sh` refuses to embed files that
contain `]]>` (CDATA terminator), skips `*.png` entirely, and installs the
plugin icon from a base64 Run block instead (see rule 10 above). Regenerating
the PLG changes only the build timestamp when the source tree is unchanged.

## Install on a test system

1. Copy `plugin/template-studio.plg` to `/boot/`.
2. WebGUI → Plugins → Install Plugin → select the local file.
3. Open **Tools → Template Studio**.

Uninstall removes plugin code only. Data under
`/boot/config/plugins/template-studio/` is preserved.

## Checks before committing

``` bash
php -l plugin/source/usr/local/emhttp/plugins/template-studio/src/Diagnostics.php
find plugin/source -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/run.php                  # 689 assertions; exit 1 on any failure
bash plugin/make-plg.sh
php -r '$d=new DOMDocument(); exit($d->load("plugin/template-studio.plg") ? 0 : 1);'
bash plugin/build.sh               # verifies the archive really is xz
```

`tests/run.php` covers the fixture corpus, XXE non-resolution, the Phase 0
edge cases, and the Phase 1 write path (revision conflicts, backup-before-write,
atomic replace, restore, unknown-node preservation, log redaction). Extend a
suite whenever parser, serializer, validator, catalog or filesystem behaviour
changes (`AGENTS.md` rule 15).

### Phase 1 invariants enforced by tests

| Invariant | Suite |
| --- | --- |
| Only `templates-user` is writable; system root is policy read-only | filesystem, writer |
| Filenames are one safe segment ending in `.xml`; no traversal | filesystem |
| Symlinked templates are skipped and refused, never followed | filesystem |
| Verify-then-rename; a failed write leaves the original byte-identical | filesystem, writer |
| Stale revision → `REVISION_CONFLICT`, file untouched, no backup | writer |
| Validation precedes backup, so a rejected save leaves no debris | writer |
| Backup exists before every overwrite/delete; restore is reversible | writer |
| Unknown XML nodes, comments, CDATA, PIs and namespaces survive a write | parser, writer |
| Parse → serialize → parse preserves the model for the whole corpus | parser |
| Masked values never reach the audit log | writer |
| Retention caps version count | writer |
| Mutations are POST-only and need a `csrf_token` form field | api |
| Path-like IDs are rejected before any lookup | api |
| Malformed XML is reported as a validation result, not a 500 | api |
| Template names/values are HTML-escaped in every view | api |
| System templates expose no save/delete, only duplicate | api, writer |

### Phase 2 invariants enforced by tests

| Invariant | Suite |
| --- | --- |
| Field edits touch only whitelisted `<Container>` children and `<Config>` attributes | editor |
| A missing field is created only when `docs/XML_SPEC.md` documents it | editor |
| Mode/Type/Display/Required/Mask accept documented values only | editor |
| Reordering moves `<Config>` elements only; comments and unknown nodes survive | editor |
| A duplicate, unknown or malformed `order` entry is refused, not coerced | editor |
| `apply` reuses `save`, so a stale revision is refused and nothing is written | editor, api |
| `preview` writes nothing, creates no backup and validates like `save` | api |
| Every mutation is in the POST-only list, and every POST-only action routes | api |

### Line endings and versions

`.gitattributes` forces LF for `*.sh`, `*.plg`, `*.page`, `*.php`, `*.xml` and
`*.xml.fixture` (the template fixtures). Do not commit CRLF — a CRLF shell
script or PLG fails on Unraid.

`make-plg.sh` reads the version from `plugin/VERSION` (`YYYY.MM.DD.HHMMSS`, the
build time in `Asia/Shanghai`) so the manifest and the changelog cannot drift,
and writes `min` from `MIN_VERSION` (default `7.4.1`, the only release with a
device record). `plugins/template-studio.xml`
must declare the same `MinVer`, which `tests/run.php community_apps` enforces.
`pluginURL` points at the published raw GitHub PLG so Plugins → Check for
Updates and the status column work; without it the row shows "not available".

## Community Applications metadata

`ca_profile.xml` and `plugins/template-studio.xml` are repository metadata, not
plugin code: they are not embedded in the `.plg`. `php tests/run.php
community_apps` mirrors the CA Validate/Scan rules (URL/version/icon
consistency, no starter placeholders) and runs as its own CI job. The manual
steps that cannot be automated — portal Validate/Scan, review, GitHub About
text — are listed in `docs/COMMUNITY_APPS.md`.

## CI

`.github/workflows/ci.yml` runs on push to `main`/`master`, on pull requests
and on manual dispatch:

| Job | What it enforces |
| --- | --- |
| `verify` (PHP 8.2 / 8.3 / 8.4) | `php -l` on every PHP file and the `.page`, `Menu=` header present, `php tests/run.php`, `bash -n` on build scripts, ShellCheck at error severity |
| `community-apps` | `php tests/run.php community_apps` — CA wrapper/profile parse, `PluginURL`/`MinVer`/`Support`/`Project` match the `.plg`, icon URL resolves to a committed PNG, version and changelog agree, no starter placeholders |
| `package` | `make-plg.sh` + `build.sh` succeed, the committed `.plg` is byte-identical to a fresh build, PLG is valid XML, `.txz` really is xz, embedded `<FILE Name=` count equals the source file count excluding `*.png`, no CRLF and no `]]>` in the source tree; uploads both artifacts |

The `package` job is the only place that proves the build works end to end.
A green `verify` alone does not mean the plugin installs.

## Coding rules (from `AGENTS.md`)

- Filesystem access only through one adapter; no browser-supplied paths.
- XML parsing/serialization isolated from UI and from filesystem code.
- Validate all input server-side; escape all output.
- Every modifying operation: backup → temp file → reparse → atomic rename.
- Tests accompany every parser, serializer, validator and filesystem change.

## Local test data

Use `tests/fixtures/xml/`. Never copy real credentials, tokens or
private registry logins into the repository.

Fixtures are stored as `*.xml.fixture`, not `*.xml`. CA scans every `*.xml` in
the repository recursively and submits each one as an app, so a fixture named
`plex.xml` is reported to CA as a duplicate of binhex's Plex and
`malformed-unclosed.xml` as a broken Docker template. The suffix keeps the bytes
identical while staying invisible to that scan.

Adding a fixture means adding `my-case.xml.fixture`; reference it in tests by its
logical name (`TsTest::fixture('my-case.xml')`), which resolves the suffix. The
`community_apps` suite fails if any bare `*.xml` appears outside
`ca_profile.xml` and `plugins/*.xml` — details in `docs/COMMUNITY_APPS.md` §1a.
