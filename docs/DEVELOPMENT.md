# Development Guide

## Prerequisites

- An Unraid **7.2 / 7.3 / 7.4** test system (see `docs/PHASE0_REPORT.md`).
- A local PHP **8.2+** CLI for syntax checks (`php -l`). Unraid 7.3.4+
  ships PHP 8.4; do not use 8.3+-only language features without checking
  the support matrix.
- No Node.js, database or Docker Socket is required by the plugin.

## Repository layout

``` text
plugin/
  template-studio.plg           generated, self-contained (local install)
  make-plg.sh                   regenerate the PLG from plugin/source
  build.sh                      build plugin/archive/template-studio.txz (real xz)
  source/usr/local/emhttp/plugins/template-studio/
    TemplateStudio.page         entry page (menu: Tools); must stay at root
    src/                        PHP logic; no HTML output
    api/                        POST/GET endpoints (JSON)
    assets/css|js|vendor/       bundled frontend assets
tests/
  run.php                       committed test runner (fixtures + edge cases)
  fixtures/xml/                 corpus (synthetic + real-world)
```

`src/Diagnostics.php` holds parsing and filesystem helpers only;
`src/DiagnosticsView.php` renders HTML. Keep that split — it is what makes
the parser testable without capturing output.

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
contain `]]>` (CDATA terminator).

## Install on a test system

1. Copy `plugin/template-studio.plg` to `/boot/`.
2. WebGUI → Plugins → Install Plugin → select the local file.
3. Open **Tools → Template Studio**.

Uninstall removes plugin code only. Data under
`/boot/config/plugins/template-studio/` is preserved.

## Checks before committing

``` bash
php -l plugin/source/usr/local/emhttp/plugins/template-studio/src/Diagnostics.php
php -l plugin/source/usr/local/emhttp/plugins/template-studio/src/DiagnosticsView.php
php tests/run.php                  # 48 assertions; exit 1 on any failure
bash plugin/make-plg.sh
php -r '$d=new DOMDocument(); exit($d->load("plugin/template-studio.plg") ? 0 : 1);'
bash plugin/build.sh               # verifies the archive really is xz
```

`tests/run.php` covers the whole fixture corpus, XXE non-resolution, and the
edge cases that previously crashed the page (empty file, oversized file,
BOM, directory named `*.xml`). Extend it whenever parser behaviour changes
(`AGENTS.md` rule 15).

### Line endings and versions

`.gitattributes` forces LF for `*.sh`, `*.plg`, `*.page`, `*.php`, `*.xml`.
Do not commit CRLF — a CRLF shell script or PLG fails on Unraid.

`make-plg.sh` derives the version from `YYYY.MM.DD.HHMM` so repeated local
rebuilds are still seen as updates. Override with `VERSION=2026.12.05` for a
release. `pluginURL` (needed for Plugins → Check for Updates) stays commented
out until the PLG is actually published at that URL.

## CI

`.github/workflows/ci.yml` runs on push to `main`/`master`, on pull requests
and on manual dispatch:

| Job | What it enforces |
| --- | --- |
| `verify` (PHP 8.2 / 8.3 / 8.4) | `php -l` on every PHP file and the `.page`, `Menu=` header present, `php tests/run.php`, `bash -n` on build scripts, ShellCheck at error severity |
| `package` | `make-plg.sh` + `build.sh` succeed, PLG is valid XML, `.txz` really is xz, embedded file count equals source file count, no CRLF and no `]]>` in the source tree; uploads both artifacts |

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
