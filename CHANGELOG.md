# Changelog

All notable changes are documented here. Versions follow `YYYY.MM.DD`.

## [Unreleased]

### Added — Phase 1 service layer (no UI yet)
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

### Not done yet
- JSON API endpoints, template list/dashboard, visual builder, source
  editor. All on-device Unraid verification from Phase 0 still pending.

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
