# Template Studio

**A visual Docker template designer and manager for Unraid OS.**

Template Studio is a native Unraid plugin for creating, editing, validating,
importing, exporting, backing up, and comparing Docker container templates —
the `.xml` files Unraid's Docker Manager uses to define how a container is
installed and configured.

It is a management tool, not a container manager: it does not start, stop, or
update containers, and it never touches the Docker socket or Unraid's core
files.

---

## Features

- **Template list** with search, origin tagging (user vs. system), per-template
  status, and a de-prefixed display name (`my-mi-gpt-copy.xml` → "mi-gpt-copy").
  Both the list and Recent activity are paginated.
- **Create, edit, duplicate, and delete** templates. Delete keeps a recoverable
  backup; a "Deleted templates" panel restores it — or forgets it for good once
  a restore is no longer wanted.
- **Source XML editor** with safe round-trip parsing and serialization.
  Malformed files open as raw source for repair, and Save validates the whole
  document before writing.
- **Field editor** (metadata plus one card per Config entry) that sends a change
  set — never raw XML — so the server edits the retained document and unknown
  content survives.
- **Preview and Apply** with indented, readable XML. Preview opens in a
  width-capped dialog and shows exactly what Apply would write, without writing
  it.
- **Automatic backup** before every modifying operation, with per-version
  deletion, restore, manual snapshots, integrity checks and keep locks. Count,
  age, mixed and keep-forever retention policies protect the newest recovery
  version and locked backups.
- **Validation** at three levels — syntax, basic semantics, and compatibility —
  with clear error and warning reporting.
- **Import / export** single `.xml` files, with an operation log that redacts
  masked values.

## Compatibility

| | |
| --- | --- |
| **Tested on** | Unraid OS **7.4.1** (PHP 8.4.28): install, upgrade, uninstall, page rendering through Unraid's own WebGUI pipeline, the JSON API and CSRF against the live token. See [`docs/DEVICE_TEST_7.4.1.md`](docs/DEVICE_TEST_7.4.1.md). |
| **Minimum supported** | Unraid OS **7.4.1** — declared as `min` in `plugin/template-studio.plg` and `<MinVer>` in `plugins/template-studio.xml`. |
| **Not claimed** | 7.0 – 7.3. Nothing in the plugin is deliberately version-specific, but there is no on-device record for those releases, so no support is claimed for them. |

The minimum lives in one place (`MIN_VERSION` in `plugin/make-plg.sh`) and is
mirrored by the CA wrapper; `tests/suites/community_apps.php` fails the build
if the two disagree. Lower it only together with an on-device test record for
the older release.

## Installation

### Via Community Applications

Template Studio is prepared for a Community Applications submission (see
[`docs/COMMUNITY_APPS.md`](docs/COMMUNITY_APPS.md)). Once the listing is live:

1. WebGUI → **Apps**.
2. Search for **Template Studio**.
3. Select it and click **Install**.

Until then, install manually with one of the methods below.

### Via URL (manual install)

1. WebGUI → **Plugins → Install Plugin**.
2. Paste this URL into the "Enter URL of remote plugin file" field:

   ``` text
   https://raw.githubusercontent.com/wilcool/unraid-template-studio/main/plugin/template-studio.plg
   ```

3. Click **Install**.
4. Open **Tools → Template Studio**.

### From a local file

1. Download `plugin/template-studio.plg` and copy it to `/boot/`.
2. WebGUI → **Plugins → Install Plugin** → select the local file.
3. Open **Tools → Template Studio**.

> **Note:** use the `raw.githubusercontent.com` URL above, not the GitHub
> `.../blob/...` page URL — the `blob` URL returns an HTML page, while the
> `raw` URL returns the plugin file itself.

Uninstall removes plugin code only; your templates and backups under
`/boot/config/plugins/template-studio/` are preserved.

Because that state survives, reinstalling brings back the "Deleted
templates" panel and the "Recent activity" log exactly as they were. To
start clean, use **Settings → Plugin data**: one button clears backups of
deleted templates together with the log and local settings, another also
clears the versions of templates that still exist (which drops every
restore point). Templates in dockerMan are never touched by either, and a
cleared install shows neither panel after a reinstall.

### Build from source

``` bash
bash plugin/make-plg.sh    # self-contained .plg (files embedded as INLINE)
bash plugin/build.sh       # .txz tarball for distribution
```

The release version comes from `plugin/VERSION`; `MIN_VERSION` in
`plugin/make-plg.sh` sets the declared minimum Unraid version. Rebuild and
commit `plugin/template-studio.plg` after changing either — CI fails when the
committed manifest is stale.

## Repository layout

``` text
plugin/                    .plg builder, version file, plugin sources
plugins/template-studio.xml  Community Applications plugin wrapper
ca_profile.xml             Community Applications repository profile
tests/                     zero-dependency PHP suite (php tests/run.php)
docs/                      product, architecture, security and test records
```

## Roadmap

| Phase | Scope | Status |
| --- | --- | --- |
| 0 | Discovery and compatibility spike | ✅ done |
| 1 | Template manager (list, create, edit, duplicate, delete, backup, restore, import/export) | ✅ done |
| 2 | Field editor (metadata + Config entries, preview/apply, undo/redo, type-specific controls) | ✅ done |
| 3 | Advanced workflows (Compose import, diff, batch operations, validation and retention settings) | ✅ implemented |
| 4 | Ecosystem (Git integration, update checks, share bundles, Community Apps publishing) | 🚧 CA metadata ready, submission pending |

Verified on Unraid 7.4.1: install, upgrade, uninstall, page rendering through
Unraid's own pipeline, the JSON API, and CSRF against the live WebGUI token.
See [`docs/ROADMAP.md`](docs/ROADMAP.md) for acceptance criteria and the full
test matrix, and [`docs/DEVICE_TEST_7.4.1.md`](docs/DEVICE_TEST_7.4.1.md) for
the on-device verification record.

Still **not** implemented: drag-and-drop ordering and ZIP import/export.

## Testing

``` bash
php tests/run.php                  # every suite (no PHPUnit, no dependencies)
php tests/run.php community_apps   # Community Applications metadata only
```

Assertion counts are **per suite and never additive**: each run covers a
different scope, and the on-device figures come from a snapshot of the suite, so
they differ slightly from a local run.

| Suite | Where it ran | Latest result |
| --- | --- | --- |
| `tests/run.php` | local, PHP 8.4.1 | **689 assertions, 0 failures** |
| `tests/run.php` | on the 7.4.1 server | 638 assertions, 0 failures (2026-12-05) |
| `ts-devtest`, `ts-webgui`, `ts-webgui-json`, `ts-csrf`, `ts-phase2` | on the 7.4.1 server | 169 assertions, 0 failures (2026-12-05) |

`php tests/run.php` needs the PHP `dom`, `xml` and `libxml` extensions — Unraid
ships them, and the CI matrix installs them explicitly.

## Documentation

| Document | Purpose |
| --- | --- |
| [PRD](docs/PRD.md) | Product scope, user stories, requirements |
| [Architecture](docs/ARCHITECTURE.md) | Runtime architecture and module boundaries |
| [Data Model](docs/DATA_MODEL.md) | Internal template representation |
| [XML Specification](docs/XML_SPEC.md) | XML mapping, compatibility, round-trip rules |
| [API Specification](docs/API_SPEC.md) | Backend endpoints and contracts |
| [UI Specification](docs/UI_SPEC.md) | Pages, interactions, UX |
| [Security](docs/SECURITY.md) | Threat model and implementation rules |
| [Roadmap](docs/ROADMAP.md) | Milestones, acceptance criteria, test plan |
| [Development](docs/DEVELOPMENT.md) | Build, install, checks, layout |

## License

[MIT](LICENSE). Copyright © 2026 wilcool.
