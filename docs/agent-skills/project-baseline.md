# Template Studio Project Baseline

This file captures the project context used when this Skill Pack was prepared. It is not a substitute for inspecting the current repository.

## Repository

- GitHub: https://github.com/wilcool/unraid-template-studio
- Expected PLG entry: `plugin/template-studio.plg`
- Expected source root: `plugin/source/usr/local/emhttp/plugins/template-studio/`
- Expected build scripts: `build.sh`, `make-plg.sh` (verify actual locations before use)

## Runtime paths

- Plugin program path: `/usr/local/emhttp/plugins/template-studio/`
- Persistent plugin data path: `/boot/config/plugins/template-studio/`

Keep program files and persistent data separate. Confirm the actual paths in the current PLG before modifying installer behavior.

## Known development environment

- Local PHP: 8.4
- Known Unraid test baseline: 7.4.1
- Project preference: local validation and test first, then controlled Unraid device validation.
- Do not treat these as a complete compatibility matrix.

## Product decisions captured

- Unraid Docker template XML is the canonical format for template import/export.
- JSON import/export is not required merely for format symmetry.
- Git repository synchronization can be used for cross-instance migration when implemented safely.
- Compose import must account for multiple services and service relationships; it must not pretend a multi-service Compose project is a single container template.
- Existing Unraid templates and persistent data must not be overwritten silently.
