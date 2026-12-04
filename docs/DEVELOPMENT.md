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
    src/bootstrap.php           explicit require list (no autoloader)
    src/Config.php              fixed roots and limits
    src/Error/                  single exception type + API error codes
    src/Fs/                     path policy, adapter, backup manager
    src/Domain/                 parser, document, serializer, validator
    src/Catalog/                template catalog (ID -> file resolution)
    src/Service/                write transaction, audit log
    src/Factory.php             per-request composition root
    src/DiagnosticsView.php     Phase 0 page (presentation only)
    api/                        POST/GET endpoints (JSON) — not built yet
    assets/css|js|vendor/       bundled frontend assets
tests/
  run.php                       test entry point (runs every suite)
  support.php                   assertion harness (no PHPUnit)
  suites/                       phase0, filesystem, parser, catalog, writer
  fixtures/xml/                 corpus (synthetic + real-world)
```

`src/Diagnostics.php` holds the Phase 0 scanning helpers; `src/DiagnosticsView.php`
renders HTML. Keep that split — it is what makes the parser testable without
capturing output. Phase 1 services never emit output and never read
`$_GET`/`$_POST`.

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
find plugin/source -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/run.php                  # 217 assertions; exit 1 on any failure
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
