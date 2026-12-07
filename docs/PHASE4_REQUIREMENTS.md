# Phase 4 — Template Import and Export

**Project:** Unraid Template Studio
**Phase:** 4
**Revision:** 3.0 — rewritten after the 2.0 build was withdrawn
**Status:** Implemented
**Supersedes:** revision 2.0 ("Repository Integration, Update Checks and Share
Bundles") and the 1.0 draft before it

---

## 0. What changed from revision 2.0, and why

Revision 2.0 shipped. It was then withdrawn in full, because it built two
*destinations* — a Share page and a Repository page — for what are really two
*importers*, and a third of the code existed to keep a Git repository around
between requests when nothing in the product needed it to persist.

| # | Rev 2.0 | Rev 3.0 | Why |
| --- | --- | --- | --- |
| 1 | A `Share` page with a template-selection table and a bundle import panel | **Removed.** Bulk export is a button in the template list. Import from ZIP is a mode of Add Template. | The page duplicated the template list's selection UI to do the same job. Two lists that must agree are a bug report waiting to happen. |
| 2 | A `Repository` page: one primary repository, token in `repository.json`, tree cache with a 10-minute window | **Removed.** A Git import clones, lists, copies and deletes. Nothing persists. | All of it existed to keep a repository. With no persistence there is no token on flash, no cache to invalidate, no quota arithmetic to explain, and no configuration to get wrong. |
| 3 | GitHub REST API only (`trees?recursive=1`, one request per scan) | **System `git` CLI**, any https host | The quota-driven design was a consequence of using the API. A shallow clone has no hourly quota and works against GitLab, Gitea and Forgejo. The 60-requests-per-hour ceiling was a constraint of the *implementation*, not of the requirement. |
| 4 | Update checks, download, upload and sync (M3–M5) | **Removed.** A Git import does none of them. | They are remote writes and change tracking. The requirement was "get templates from a repository", and this is not an Ansible. |
| 5 | Add Template mixed Compose, `.xml` and a raw source box in one page | **Five-way chooser**, one panel per mode | The page read as one long form and made the actual choice invisible. |
| 6 | Manual creation was a filename box plus a raw XML textarea | **The Edit page's editor**, unchanged | A second form would have drifted: a field added to Edit and not to Create is a template that can be edited but not created. |
| 7 | An archive had a manifest | **XML files only.** No manifest, README, images or JSON. | The archive is a transport for templates, not a package format. It is also what lets the import side treat every entry as either a template or a refusal. |

Two constraints from 2.0 survive unchanged and are load-bearing: no remote
write of any kind, and the Unraid XML template is the only template format.

**Not carried forward, deliberately:** repository tracking, update checks,
upload/sync, a stored credential, a REST client, the API rate-limit machinery,
and the two withdrawn pages.

---

## 1. Goal

One entry point for adding a template, and one path it takes once it is chosen.

1. **Add Template** asks *how* first: Compose, an existing `.xml`, a ZIP, a Git
   repository, or manually. Each answer is one panel, not a section of a form.
2. **Every source ends in the same place**: a validated `.xml` file in
   `/boot/config/plugins/dockerMan/templates-user/`.
3. **The template list** can export a selection as a plain ZIP of `.xml` files.
4. **Create and Edit share one form**, so a field that can be edited can also be
   created.

The success condition is that a user does not need to know what a clone
workspace, a cache or an import pipeline is. They choose a way in, review what
was found, and get templates.

### 1.1 Non-negotiable constraints

From `AGENTS.md`, not up for negotiation:

- The Unraid XML template format is the only template format. No sidecar
  manifest, no JSON template representation, no wrapper.
- The template directory stays
  `/boot/config/plugins/dockerMan/templates-user/`.
- No Docker socket, no container lifecycle operations. An import never touches a
  running container.
- No database, no long-running daemon, no Composer.
- Every destructive action is recoverable from a backup.
- Unknown XML nodes, attributes, comments and namespaces are preserved.
- XXE and network entity resolution stay disabled.
- No remote write of any kind.

### 1.2 Runtime facts this build relies on

Measured on the 7.4.1 device unless stated otherwise:

| Fact | Value | Consequence |
| --- | --- | --- |
| PHP extensions | `zip`, `dom`, `SimpleXML`, `mbstring`, `hash` | `ZipArchive` is available; no new dependency |
| `/boot` filesystem | `vfat`, `fmask=0177,dmask=0077` | No POSIX permissions → nothing may store a credential there |
| `git` binary | `/usr/bin/git` | The Git import uses it; the other four modes do not |
| Off-device PHP | a stock Windows build ships `php_zip.dll` **disabled** | The archive half of the suite skips rather than failing, or it would take every later suite with it |

---

## 2. Module map

```
Add Template
  ├─ Import Docker Compose ──┐
  ├─ Import .xml ───────────┤
  ├─ Import from ZIP ───────┼──> TemplateImportPipeline ──> classify
  ├─ Import from Git ───────┘         │                       │
  └─ Create Manually ─────────────> (writes directly)    decisions
                                                             │
                                                             ▼
                                            writeAtomic + backup on replace
                                                             │
                                                             ▼
                                                    templates-user/

Template list ──> selection ──> ZipCodec ──> download
```

| Module | Network? | Writes locally? | Writes remotely? |
| --- | --- | --- | --- |
| Add Template / Compose | no | yes (on confirm) | no |
| Add Template / `.xml` | no | yes (on Create) | no |
| Add Template / ZIP | no | yes (on import) | no |
| Add Template / Git | yes (clone, read-only) | yes (on import) | **never** |
| Add Template / Manually | no | yes (on Create) | no |
| List / bulk export | no | no | no |

---

## 3. Add Template

`?view=new` renders a chooser and nothing else. Five cards, each an icon, a
title, one sentence and a link. Each links to `?view=new&mode=…`, which renders
one bordered panel with a breadcrumb back to the chooser.

| Mode | Panel |
| --- | --- |
| `compose` | YAML file + filename prefix + **Preview services** → per-service choice |
| `xml` | `.xml` file picker → the editor below, prefilled |
| `zip` | ZIP picker + **Analyse** → import plan → **Import selected** |
| `git` | URL / branch / folder / token + **Clone and scan** → import plan → **Import selected** |
| `manual` | filename + the Edit page's field editor + source area + **Create** |

A card is an anchor, so navigation works without JavaScript. Only the mutations
need the script.

### 3.1 Compose

Unchanged from Phase 3. Each service becomes its own template, generated from
the Compose model rather than imported. It deliberately does **not** go through
`TemplateImportPipeline`: there is no incoming file to classify, and routing it
through the import path would mean inventing a filename for each service twice.

---

## 4. Import from ZIP

1. Choose a file. 2. Analyse. 3. Review. 4. Import the chosen entries.

Analyse writes nothing. It parses and validates every XML entry and compares
each name against the local folder.

| Situation | Class | Default | Allowed |
| --- | --- | --- | --- |
| Not present locally | `new` | Import | Import, Skip |
| Present and byte-identical | `identical` | Skip | — |
| Present and different | `conflict` | Skip | Skip, **Replace**, **Compare** |
| Fails validation | `invalid` | — | nothing, with the reason shown |
| Two entries reduce to one basename | `duplicate` | — | nothing, for **both** |
| Unsafe name or symlink | `unsafe` | — | nothing |
| Over a size cap | `oversized` | — | nothing |
| Unreadable or empty | `unreadable` | — | nothing |

Replace is the only destructive path, and it writes a backup of the file it
replaces before writing. Compare opens the same diff dialog the backup
comparison uses.

**The archive holds XML and nothing else.** No manifest, no README, no images,
no JSON. Anything else in an incoming archive is reported as rejected rather
than silently dropped.

### 4.1 Archive security

Enforced in `ZipCodec`, each with a test:

- The destination name of an entry is its **basename**, policy-checked. No path
  is ever built from archive content, so Zip Slip is impossible by construction.
- Absolute paths, backslash paths and `..` segments are refused.
- Symlink entries are detected through the external attributes and refused.
- Caps: 200 entries, 2 MiB per entry, 8 MiB unpacked, 4 MiB archive.
- A declared compression ratio above 200:1 is refused as a bomb.
- Declared sizes are verified against the bytes actually read.
- Non-`.xml` entries are never extracted.

---

## 5. Import from Git Repository

Four fields: URL (required), Branch, Folder, Access token — plus the clone's
status. First version supports https only. Read access only.

### 5.1 Flow

1. Validate the URL (`GitUrlPolicy`).
2. Create a private workspace.
3. Shallow-clone (`--depth 1 --single-branch --no-tags`).
4. Scan the root and up to three folder levels.
5. Validate each candidate and classify it — the same pipeline as ZIP.
6. Show the list. **The workspace is kept**, because the user has not chosen.
7. Import the chosen entries, reading their bytes from that same workspace.
8. **Then** delete the workspace, in a `finally`.

### 5.2 What is deliberately absent

No repository list, no primary repository, no branch cache, no fetch/refresh, no
update check, no upload, no PR, no sync, no import-tracking record. A repository
is a way to obtain files once.

### 5.3 Clone security

- `GitUrlPolicy` first: https only; refuses userinfo, query, fragment, non-443
  port, `ext::`, a leading dash and a `..` segment.
- `argv` is an array — no shell — and `--` terminates options.
- The environment is allowlisted, not inherited; `GIT_TERMINAL_PROMPT=0`.
- The token is passed through a one-shot `credential.helper` reading the child's
  environment. Never in the URL, never in `argv`, never in `.git/config`, never
  logged, scrubbed from git's stderr.
- `core.hooksPath` → an empty directory; `--no-recurse-submodules`;
  `core.symlinks=false`.
- `protocol.allow=never` + `protocol.https.allow=always`, so an `insteadOf`
  rewrite into `ext::sh -c` cannot run.
- 120 s timeout, 256 KiB output cap, both enforced through `proc_open`.
- Scan depth 3, 2000 files, 2 MiB per file.

### 5.4 Temporary directory hygiene

- One `0700` directory per import, named with 16 random bytes below one fixed
  root under the system temp dir — never on flash.
- Opaque id, validated against the generated shape on every use.
- Removal refuses to follow a symlink and never removes the root.
- `git-import` and `git-discard` both remove it; both are safe to call twice.
- A sweep on page load removes anything whose marker is older than two hours,
  covering a hard kill and a reboot without a daemon.

---

## 6. Create Manually

The Edit page's editor, opened on a blank template. One implementation:

- `PageView::fieldEditor(['mode' => 'create', …])` renders the same fields, the
  same Config cards, the same add-entry skeleton and the same source area.
- The change-set payload is the same shape, so `TemplateEditor` applies it.
- `TemplateWriter::create()` validates, writes and audits through the same path
  a manual save uses.

The differences are identity, not editing:

| | Edit | Create |
| --- | --- | --- |
| Filename | a heading | an input |
| Revision | hidden field, checked on save | absent |
| Primary action | Apply fields / Save | Create |
| Preview | `preview` (dry run of apply) | `create-preview` |

---

## 7. Unified import pipeline

```
candidates {name, bytes, origin}
        │
        ▼
  analyse()  ── parse ── validate ── duplicate-name check ── compare with local
        │
        ▼
  {class, reason, templateName, localSize, localName, action}
        │
        ▼
  execute(decisions)  ── re-analyse ── re-validate ── backup on replace ──
                     ── writeAtomic (byte-exact, hash-verified)
        │
        ▼
  {results, summary}
```

Both ZIP and Git call this. Neither re-implements validation, duplicate
detection, conflict handling or the write. Compose does not use it, for the
reason in §3.1.

---

## 8. Template list: bulk export

A button in the existing batch toolbar, acting on the existing selection.
Multi-select and select-all already existed for delete and category edits;
export extends that mechanism rather than adding a second one.

The archive contains the selected `.xml` files and nothing else. The download is
a native form POST so the browser handles the filename and the body.

---

## 9. Test coverage

`tests/suites/phase4import.php`, 206 assertions:

| Area | What is asserted |
| --- | --- |
| `ZipCodec` | build/read round trip, traversal, absolute path, backslash, symlink, non-XML, empty, oversized, bomb ratio, basename reduction |
| `PathScanner` | depth 0–3 accepted, 4 refused, extension, type, size, duplicate path, skip reporting |
| `GitUrlPolicy` | https accepted (GitHub, GitLab, Gitea); http/ssh/git/file/ext, userinfo, query, fragment, bare host, `..`, leading dash, port refused |
| `ImportWorkspace` | uniqueness, id resolution and traversal refusal, symlink-safe removal, TTL sweep |
| `TemplateImportPipeline` | every class, defaults, byte-exact round trip, replace-with-backup, refused actions, stale-revision export |
| `GitCli` | availability, clone of a real local repository, hook not executed, shallow (1 commit), no credential in `.git/config` |
| `GitImportService` | refused URL, no workspace left by a failed clone, unknown-id handling, discard |
| Router | every new action present, every withdrawn action gone, POST-only and mutation flags |
| Views | chooser, all five modes, back links, hidden import buttons, token field empty and `type=password` |
| Assets | the script binds to every new action and to none of the withdrawn ones |

The archive half **skips** when `ZipArchive` is absent, which is the honest
outcome on a PHP build without the extension: a fake pass would claim coverage
the plugin does not have, and a fatal error would take every later suite with it.

---

## 10. Assumptions that need on-device validation

These are implementation decisions that automated tests cannot prove:

- That `git` on the device accepts the argv built here (`-c` before the
  subcommand, `--` before the URL). Verified locally against git 2.55; the
  device's git version is not recorded in this document.
- That a clone of a real https repository (GitHub, GitLab, Gitea) works through
  Unraid's PHP, including TLS. No off-device test can establish it.
- That `sys_get_temp_dir()` on the device is a tmpfs and not the flash drive.
- That a WebGUI session's `git` subprocess inherits a working `HOME`, and that
  no proxy configuration on the device interferes.
