# Architecture Specification

## 1. Principles

-   Native plugin, not a separate Docker service.
-   Keep the MVP dependency footprint small.
-   Treat the XML file as the persisted source of truth.
-   Use a typed internal document model for editing.
-   Preserve unknown XML nodes and attributes.
-   Separate UI, application services, filesystem access and XML
    processing.
-   Never execute commands or container actions from template content.

## 2. Runtime components

### WebGUI frontend

HTML, CSS and JavaScript served through the Unraid plugin page. It
provides navigation, template list, visual builder, XML editor,
validation and dialogs.

### PHP application layer

Handles authorization, request validation, application workflows, error
mapping and response serialization.

### Domain services

-   TemplateCatalog: list and locate managed templates.
-   TemplateParser: parse XML into a model plus preservation metadata.
-   TemplateSerializer: serialize the model while preserving unknown
    content.
-   TemplateValidator: syntax and semantic validation.
-   TemplateWriter: safe writes and conflict checks.
-   BackupManager: snapshots, retention and restore.
-   ImportExportService: XML import and single-file export.
-   DiffService: compare versions.

### Filesystem adapter

The only module allowed to read or write managed template and backup
files. It enforces allowlisted roots and canonical paths.

### 2.1 Implementation map (Phase 1)

| Component | File | Status |
| --- | --- | --- |
| Path / filename policy | `src/Fs/PathPolicy.php` | implemented |
| Filesystem adapter | `src/Fs/FilesystemAdapter.php` | implemented |
| Backup manager | `src/Fs/BackupManager.php` | implemented |
| Parser (DOM retained) | `src/Domain/TemplateParser.php` | implemented |
| Serializer | `src/Domain/TemplateSerializer.php` | implemented |
| Validator (3 profiles) | `src/Domain/TemplateValidator.php` | implemented |
| Catalog | `src/Catalog/TemplateCatalog.php` | implemented |
| Write transaction | `src/Service/TemplateWriter.php` | implemented |
| Audit log | `src/Service/AuditLog.php` | implemented |
| JSON API (router) | `src/Api/Router.php` | implemented |
| HTTP shell / CSRF | `src/Api/Endpoint.php`, `src/Api/Csrf.php` | implemented |
| Template list / source editor | `src/Ui/PageView.php` + `assets/` | implemented |

`src/bootstrap.php` is the explicit require list (no Composer/autoloader on
Unraid) and `src/Factory.php` is the per-request composition root.

### 2.2 Transport and asset delivery

The page URL doubles as the JSON endpoint when `format=json` is present, and
`api.php` is available for direct calls. This avoids depending on the WebGUI
executing PHP inside the plugin directory — an on-device assumption not yet
verified.

CSS and JavaScript are served from same-origin plugin asset URLs. This was
verified against the supported Unraid 7.4.1 device: nginx serves `.css` and
`.js` files from the plugin tree, compresses them, and gives URLs with a `v=`
query parameter long-lived caching. The page uses each asset's content hash
as that parameter, so edits create a new URL while list and editor navigation
reuse the browser cache. The assets remain bundled locally and core workflows
stay offline-capable.

The catalog intentionally keeps **no** catalog cache: a few dozen small files
are cheap to scan, and a stale cache on flash is a correctness risk. Backup
retention settings live in `backups/retention.json`; each backup's adjacent
metadata file stores a full SHA-256 checksum and its optional keep lock. XML
snapshots remain immutable. Legacy snapshots without metadata are checked
against the short digest in their filename when read or restored.

Backup retention scans use backup names and file sizes only. SHA-256 values
are verified when listing a template's history and before reading a snapshot
for restore or comparison; global cleanup does not hash backup contents.

Structured field apply carries its retained `TemplateDocument` through the
writer instead of serializing it and parsing the same XML again. The final
temporary-file parse before atomic replacement is reused to build the response
model, so the exact bytes that passed validation supply the response without a
second parse. The initial in-memory document validation and temporary-file
verification remain separate checks.

## 3. Proposed filesystem layout

``` text
/boot/config/plugins/dockerMan/templates-user/
    user-template-1.xml
    user-template-2.xml

/boot/config/plugins/template-studio/
    backups/
        retention.json
        <template-id>/
            <timestamp>-<hash>-<template>.xml
            <timestamp>-<hash>-<template>.xml.meta.json
    logs/
        operations.jsonl
```

The plugin must verify actual paths and permissions on the target Unraid
version. Do not assume a directory exists; create it only after
validating the installation environment.

### 3.1 Source-to-install mapping

The repository tree mirrors the install target one-to-one:

``` text
plugin/source/usr/local/emhttp/plugins/template-studio/
    TemplateStudio.page     entry page; *.page must stay at the root
    src/                    PHP classes, no HTML output
    api/                    request handlers returning JSON
    assets/css|js|vendor/   bundled, version-pinned frontend assets
```

Build scripts must copy this tree verbatim. Do not flatten paths.

### 3.2 Storage constraints on the flash device

`/boot` is a FAT32 USB flash device: limited space, limited write
endurance, no POSIX permissions. Therefore:

- Backups hold small XML files only (a few KB each). Default retention
  must cap both **version count per template** and **total bytes**.
- The backup root is configurable (PRD FR-017). If it points outside
  `/boot`, that path must be a second allowlisted root, resolved and
  containment-checked like the template directory.
- `logs/operations.jsonl` must be size-capped and rotated; never append
  unbounded.
- Do not write caches, temp files or bundled assets to `/boot` at
  runtime. Runtime code lives in `/usr/local/emhttp/plugins/...` (RAM).

### 3.3 Secondary read-only root

`/boot/config/plugins/dockerMan/templates/` (dockerMan's downloaded and
default templates) is listed **read-only**. It is a second allowlisted
root:

- Never written, never deleted, never renamed — enforced by policy, not
  by filesystem permissions.
- Symlinked entries are skipped, not followed.
- Every catalog entry carries `origin: user | system`; the UI must show
  it and must not offer write actions for `system`.
- Filename collisions across roots are allowed. When resolving a
  template ID, the `user` entry wins and the UI reports the collision.
- System templates may be used as a source for "duplicate into user
  templates", which is the only supported write path involving them.


## 4. Request flow

Example save flow:

1.  Frontend submits template ID, document revision/hash and serialized
    model or XML.
2.  Backend authenticates the request and validates CSRF protection.
3.  Backend resolves the template ID through the catalog; it does not
    accept an arbitrary filesystem path.
4.  Backend checks the current file hash against the revision supplied
    by the client.
5.  Parser/validator checks the proposed document.
6.  BackupManager snapshots the original file.
7.  TemplateWriter writes a temporary file in the same filesystem
    directory.
8.  The temporary file is parsed again and validated, and the destination
    hash is compared with the revision **again** immediately before the
    rename (closes the window opened by step 4).
9.  The writer atomically renames the temporary file over the
    destination.
10. Audit log records success without secret values.
11. Backend returns the new revision/hash.

## 5. Internal document model

The model contains: - schemaVersion - stable internal ID - source
filename - known Container properties - ordered Config entries - unknown
XML preservation representation - source hash and source format metadata

The model is an editing representation, not a replacement for the native
XML format.

## 6. Unknown XML preservation

A parser that converts XML into a simplified JSON object and discards
unrecognized nodes is not acceptable.

Preferred approach: - Retain the original DOM document. - Associate
editable model fields with corresponding DOM nodes. - Apply changes to
known nodes in the retained DOM. - Preserve unknown elements,
attributes, namespaces, comments and ordering where possible. - If a
structure cannot be safely mapped, mark the document as source-only or
require explicit confirmation before any lossy transformation.

## 7. Frontend state

The editor should track: - current document model - original
revision/hash - dirty state - validation results - active mode
(visual/source/preview) - undo/redo history - save state -
unsupported-feature warnings

Mode switching must not implicitly save. Unsaved changes must remain in
the shared editor state.

## 8. Plugin integration

Use documented Unraid plugin mechanisms and page conventions for the
supported target version. Do not patch Docker Manager core files or
depend on undocumented internal JavaScript APIs.

The plugin should be installable and removable through a PLG package.
Uninstall must not delete user templates or backups unless the user
explicitly requests a separate data purge.

That purge is implemented in-plugin (`PluginDataPurger`,
`POST purge-plugin-data`), not in the `.plg` remove block: a shell script
running during `plugin remove` cannot ask a question, and deleting every
backup silently would destroy the only recovery path for deleted
templates. Because uninstall keeps `backups/`, `logs/` and the local
settings, a reinstall shows a populated "Deleted templates" panel and
"Recent activity" log; clearing them is a deliberate action from
Settings → Plugin data.

## 9. Dependency policy

MVP dependencies: - PHP runtime provided by Unraid - PHP DOM extension,
verify availability - JavaScript editor library bundled locally - No
runtime package download required - No database, Redis, Node.js server
or Docker Socket

`ZipArchive` (the `zip` extension) is used by the archive import and export and
is present on the target Unraid build (`--enable-zip`, measured). The suite skips
the archive half rather than failing when it is absent off-device, because a
stock Windows PHP build ships `php_zip.dll` disabled and a fatal error there
would take every later suite with it.

`git` is invoked as a subprocess for a repository import and is **not** a
dependency of anything else: no page, no list, no editor touches it. When it is
missing the Git import reports that plainly and the other four ways in still
work.

Third-party assets must be version-pinned and their licenses included.

## 10. Import layer (Phase 4)

Four sources feed one destination. The sources differ only in how they produce
candidate bytes; everything after that is one implementation, because the
classification rule and the write rule are the storage contract and a second
copy would drift from the first.

```
Git repository ──┐
                 │
ZIP archive ─────┤
                 │      ┌──────────────────────────┐
Existing .xml ───┼─────>│ TemplateImportPipeline    │
                 │      │  classify → decisions     │
Docker Compose ──┘      │  → write → result         │
                        └──────────────────────────┘
                                   │
                                   ▼
                        FilesystemAdapter::writeAtomic
                        (shared with the editor)
```

### 10.1 Why a repository is not a resource

An earlier build configured one primary GitHub repository, cached its tree,
stored a token in `repository.json` and offered update checks. It was withdrawn
entirely, and the reason is worth recording: all of it existed to keep a
repository around between requests, and nothing in the product needs a
repository to persist. A Git import clones, lists, copies the chosen XML and
deletes the clone. There is no configuration to get wrong, no token on flash, no
cache with a TTL and no quota arithmetic — a large amount of machinery whose
only justification was a feature nobody asked for.

What survived is the part that does the work: an HTTPS-only URL policy, a `git
clone` invoked with an argv array, a depth-limited scan, and the pipeline.

### 10.2 Components as implemented

The names below are the real files under `src/Import/`.

| File | Responsibility | Does not |
| --- | --- | --- |
| `ZipCodec` | read and write archives; Zip Slip defence by basename reduction, entry/size/ratio caps, symlink detection | touch the template folder |
| `PathScanner` | depth, extension, type and size filters; the skip report | read a file |
| `GitUrlPolicy` | https only; refuses userinfo, query, non-443 port, `ext::`, leading dash | resolve DNS |
| `GitCli` | the only file that runs `git`: argv array, allowlisted environment, empty hooks path, protocol allowlist, token in the environment only, timeout, capped output | decide policy |
| `ImportWorkspace` | a private 0700 directory per import, opaque id, symlink-safe removal, TTL sweep | choose a path from a browser value |
| `TemplateImportPipeline` | classify (validate + duplicate check), apply decisions, atomic write with backup on replace, export | parse XML itself |
| `GitImportService` | clone → scan → classify, keep the workspace until the user decides, re-read, discard | write a template |

`ZipCodec` and `PathScanner` are pure, so every hostile case is a constructed
input rather than a fixture on disk. `GitCli` takes no policy decision: it runs
what it is given, and `GitUrlPolicy` is the gate in front of it.

### 10.3 The clone's lifetime, which is the delicate part

```
git-clone    creates a workspace, clones, scans, classifies → returns the plan
             the workspace is KEPT: the user has not chosen anything yet
git-import   re-reads the chosen bytes from that workspace, writes them, and
             deletes the workspace in a finally
git-discard  deletes it without importing
sweep()      removes anything whose marker is older than the TTL (2 h); runs on
             page load, so a hard kill or a reboot leaves nothing behind
```

Deleting the clone at the end of `git-clone` would be the obvious mistake: the
user has seen a list and not yet acted on it. The bytes are therefore read twice
— once to classify, once to write — and both reads are bounded by the same caps.

### 10.4 What is never trusted

A cloned repository is someone else's content, and so is an archive. Both reach
disk only through the same `TemplateParser`, `TemplateValidator` and
`FilesystemAdapter::writeAtomic` the editor uses. There is no path from a remote
file to the template folder that bypasses the existing write transaction (§4,
and `SECURITY.md` §8).

No repository script can run: `core.hooksPath` points at an empty directory,
`--no-recurse-submodules` is set, `protocol.allow=never` refuses an `insteadOf`
rewrite into `ext::sh`, and the child environment is built from an allowlist
rather than inherited.
