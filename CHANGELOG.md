# Changelog

All notable changes are documented here. Versions follow `YYYY.MM.DD`.

## [Unreleased]

### Planned — Phase 1
- Template catalog, listing and search.
- Create, edit, duplicate, delete with backup and revision checks.
- XML import/export and syntax validation.
- Operation log.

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
