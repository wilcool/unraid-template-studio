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
  deletion, restore, and revision checks to prevent overwriting newer changes.
- **Validation** at three levels — syntax, basic semantics, and compatibility —
  with clear error and warning reporting.
- **Import / export** single `.xml` files and versioned `.json` packages. JSON
  packages retain the exact source XML, including unknown constructs; imports
  are read locally and pass through the same server validation as Create.

## Installation

### Via URL (recommended)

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

### Build from source

``` bash
bash plugin/make-plg.sh    # self-contained .plg (files embedded as INLINE)
bash plugin/build.sh       # .txz tarball for distribution
```

## Roadmap

| Phase | Scope | Status |
| --- | --- | --- |
| 0 | Discovery and compatibility spike | ✅ done |
| 1 | Template manager (list, create, edit, duplicate, delete, backup, restore, import/export) | ✅ done |
| 2 | Field editor (metadata + Config entries, preview/apply, undo/redo, type-specific controls) | ✅ done |
| 3 | Advanced workflows (Compose import, diff, batch operations, retention settings) | 🟨 in progress (backup diff, JSON packages) |
| 4 | Ecosystem (Git integration, update checks, share bundles, Community Apps publishing) | ⬜ planned |

Verified on Unraid 7.4.1: install, upgrade, uninstall, page rendering through
Unraid's own pipeline, the JSON API, and CSRF against the live WebGUI token.
Backed by 547 automated assertions plus 173 run on the server itself. See
[`docs/ROADMAP.md`](docs/ROADMAP.md) for acceptance criteria and the full test
matrix, and [`docs/DEVICE_TEST_7.4.1.md`](docs/DEVICE_TEST_7.4.1.md) for the
on-device verification record.

Still **not** implemented: drag-and-drop ordering, ZIP import/export,
Compose import, template-to-template diff, batch operations, and settings.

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
