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

- **Template list** with search, status and origin filters, origin tagging
  (user vs. system), per-template status, Category and Config count, and a
  de-prefixed display name. The dashboard counts are also filter links, and
  both the list and Recent activity are paginated.
- **Create, edit, duplicate, and delete** templates. Delete keeps a recoverable
  backup; a "Deleted templates" panel restores it — or forgets it for good once
  a restore is no longer wanted.
- **Source XML editor** with a line-number gutter, XML highlighting and safe
  round-trip parsing and serialization. Malformed files open as raw source for
  repair, Save validates the whole document before writing, and a validation
  finding links to the line it names.
- **Field editor** (metadata plus one card per Config entry) that sends a change
  set — never raw XML — so the server edits the retained document and unknown
  content survives. Entries can be copied, removed, and reordered by drag or by
  the keyboard-accessible up/down buttons.
- **Preview and Apply** with indented, readable XML. Preview opens in a
  width-capped dialog and shows exactly what Apply would write, without writing
  it.
- **Automatic backup** before every modifying operation, with per-version
  deletion, restore, manual snapshots, integrity checks and keep locks. Count,
  age, mixed and keep-forever retention policies protect the newest recovery
  version and locked backups.
- **Add Template asks how first.** Five ways in — Docker Compose, an existing
  `.xml`, a ZIP archive, a Git repository, or manual creation — each on its own
  page with a way back. The old page showed every input at once, which made the
  actual choice invisible.
- **Import from ZIP.** An archive is read for its `.xml` files and nothing else.
  Every entry is analysed before anything is written: new, identical, conflict,
  invalid, duplicate name, or refused as unsafe. Only a new file defaults to
  importing; an existing one needs Replace, and Replace keeps a backup.
- **Import from Git.** A repository is cloned read-only over https into a
  temporary folder, scanned three levels deep, and deleted once you have chosen.
  Nothing is pushed, no configuration is saved, and no token is stored.
- **Bulk export.** Select templates in the list and download them as one ZIP of
  XML files — no manifest, no README, nothing to read but the templates.
- **Validation** at three levels — syntax, basic semantics, and compatibility —
  with clear error and warning reporting, plus a four-layer advanced view
  (syntax, schema, compatibility, best practices).
- An **operation log** that redacts masked values, secrets and tokens.
- **Settings** for backup retention, the default appdata prefix a new template
  starts from, validation strictness, and where backups are stored (flash or
  appdata, with a verified move of the existing history).
- **Save state** is always visible (saved, unsaved, saving, failed, or changed
  elsewhere), and navigating away with unsaved edits asks first.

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

## Roadmap

| Phase | Scope | Status |
| --- | --- | --- |
| 0 | Discovery and compatibility spike | ✅ done |
| 1 | Template manager (list, create, edit, duplicate, delete, backup, restore, import/export) | ✅ done |
| 2 | Field editor (metadata + Config entries, preview/apply, undo/redo, type-specific controls) | ✅ done |
| 3 | Advanced workflows (Compose import, diff, batch operations, validation and retention settings) | ✅ done |
| 4 | Import and export (Add Template chooser: Compose, `.xml`, ZIP, Git clone; bulk export from the list) | ✅ done |

All functional requirements in the PRD (§7 FR-001 … FR-018) are implemented;
`docs/PRD.md` §10.1 maps each one to where it lives.

Verified on Unraid 7.4.1: install, upgrade, uninstall, page rendering through
Unraid's own pipeline, the JSON API, and CSRF against the live WebGUI token.
The Phase 4 import workflow was verified end to end on the same box: a real
`git clone` over https, a real ZIP streamed through nginx, and the chooser
measured in a browser. See [`docs/ROADMAP.md`](docs/ROADMAP.md) for acceptance
criteria and the full test matrix, and
[`docs/DEVICE_TEST_7.4.1.md`](docs/DEVICE_TEST_7.4.1.md) for the on-device
verification record, which separates what was run from what still needs a human.

Still **not** implemented: drag-and-drop ordering.

## License

[MIT](LICENSE). Copyright © 2026 wilcool.
