# Security Specification

## 1. Threat model

The plugin handles files that influence container configuration and may
contain sensitive values. Threats include malicious uploaded XML, path
traversal, CSRF, XSS, unauthorized file modification, concurrent writes,
accidental deletion and secret leakage.

## 2. Trust boundaries

-   Browser input is untrusted.
-   Imported XML and Compose files are untrusted.
-   Template files are data, not executable instructions.
-   Filesystem access is privileged and must be centralized.
-   Plugin metadata and logs must not be treated as trusted input
    without validation.

## 3. Filesystem controls

-   Use fixed allowlisted roots.
-   Two roots are allowlisted: `templates-user` (read/write) and
    `templates` (read-only). The read-only root is never written,
    renamed or deleted regardless of filesystem permissions.
-   Resolve canonical paths and verify containment under the allowlisted
    root.
-   Reject symlinks that escape the allowed root.
-   Do not accept arbitrary paths from the browser.
-   Use server-generated template IDs mapped to filenames.
-   Restrict filenames to a safe character set and `.xml` extension.
-   Do not follow symlinks during recursive listing or deletion.
-   Use temporary files in the destination filesystem and atomic rename
    where supported.
-   Preserve appropriate ownership and permissions.

## 4. XML controls

-   Disable external entity loading and network access.
-   Reject malformed XML.
-   Enforce upload size and nesting limits.
-   Never evaluate XML content.
-   Escape serialized text and attributes.
-   Preserve unknown nodes without executing or interpreting them.
-   Do not fetch remote DTDs, schemas or entities.

## 5. Web controls

-   Require authenticated Unraid session.
-   Verify CSRF token on all state-changing requests.
-   Apply server-side authorization checks.
-   Escape output in HTML contexts.
-   Avoid unsafe DOM insertion.
-   Validate content type and request size.
-   Use same-origin requests.
-   Do not expose stack traces, secrets or unrestricted filesystem
    paths.

## 6. Archive formats

Phase 1–3 have no archive support: a template moves in and out as exactly one
`.xml` file, so archive path traversal cannot occur. Phase 4 introduces two
sources that are a container of files rather than one, and they are handled in
§6.1 and §6.2.

**Phase 4 adds a ZIP archive and a Git clone**, both of which mean handling a
container of files rather than one. The controls below are part of the feature,
not a follow-up.

### 6.1 Archive import

-   **The destination is never derived from archive content.** Every entry is
    reduced to its basename, validated by `PathPolicy::assertSafeFilename`, and
    written into the flat template directory. Subdirectory structure inside the
    archive is discarded. This removes Zip Slip by construction rather than by
    filtering: there is no path expression built from an entry name that can
    escape the root.
-   Absolute paths (`/etc/x.xml`, `C://x.xml`), any path containing `..`, and
    symlink entries are rejected outright.
-   Two entries reducing to one basename are both refused — neither is imported
    — because picking a winner would silently drop a file the user packed.
-   Bounded before extraction: at most 200 entries, 2 MiB declared per entry,
    8 MiB unpacked in total. Declared sizes are verified against the bytes
    actually read, because the central directory is attacker-controlled. A
    declared compression ratio above 200:1 is refused as a bomb.
-   Non-`.xml` entries are reported and never extracted.
-   The archive is staged in a temporary file outside the template directory and
    removed after the import, successfully or not.

Export builds the archive from a temporary file and streams it; no user input
contributes to an entry name.

### 6.2 Git clone

`git` is invoked as a subprocess, which is a new class of risk and is treated as
one. Each rule below stops a specific failure that "just run `git clone`" would
allow:

| Rule | Why |
| --- | --- |
| `GitUrlPolicy` runs first | Only `https` reaches argv. `http`, `ssh`, `git://`, `file://` and `ext::` are refused, and so is a value starting with `-`. |
| argv is an array, never a string | No shell exists, so `;`, `$(...)` and quotes in a URL are inert data. |
| `--` before the URL | A URL cannot become an option. `--upload-pack=…` is the classic one. |
| Allowlisted environment | The child does not inherit `GIT_CONFIG_GLOBAL`, `GIT_DIR`, `GIT_SSH` or anything else that changes what git executes. `GIT_TERMINAL_PROMPT=0` so a prompt cannot hang the request. |
| Token in the environment only | `argv` is readable in `ps` by every user on the box. The credential rides in the child's environment through a one-shot `credential.helper`, is never in the URL, is never written to `.git/config` and is never logged. |
| `core.hooksPath` → empty directory | A repository must not run a script because we cloned it. |
| `protocol.allow=never` + `protocol.https.allow=always` | An `insteadOf` rewrite into `ext::sh -c …` is remote code execution by config. |
| `--no-recurse-submodules`, `core.symlinks=false` | A submodule is another repository on another host; a symlink is a path outside the tree. Neither is followed. |
| `--depth 1 --single-branch --no-tags` | The whole history of a template repository is noise on flash. |
| Timeout 120 s, output capped at 256 KiB | Enforced by `proc_open` + `stream_select`, not `exec()`, which cannot be interrupted. |
| Scan is depth-limited (3) and size-capped | So a repository used for docs does not flood the list, and a 100 MB file is never read. |

The clone lives in a private `0700` workspace under the system temp directory,
never on `/boot`. Its id is opaque and validated against the exact generated
shape on every use, so a request cannot name a directory of its choosing.
Removal refuses to follow a symlink and never removes the root itself. A sweep
on page load deletes anything older than two hours, which covers a hard kill
and a reboot without a daemon.

A clone resolves its own host, so the address policy that once guarded an HTTP
request does not apply here. This is a stated limitation rather than an
oversight: a Gitea instance on the LAN **is** a valid import source, because the
administrator typed its address and the server is performing the operation they
asked for. It is not a fetch of a URL supplied by someone else. The scheme,
userinfo, port and option-injection rules still apply, and they are what stop a
URL from becoming a command.

## 7. Secret handling

-   Mask is UI presentation only.
-   Do not log values for fields marked Mask.
-   Avoid storing runtime secrets in plugin metadata.
-   Warn when exporting templates that contain non-empty masked values.
-   Offer redaction during export.
-   Never include secrets in diagnostics or error messages.

### 7.1 No stored credential (Phase 4)

An earlier build stored a GitHub token in plaintext in `repository.json`, on the
argument that `/boot` is FAT32 with no permission bits, so encryption there
would be obfuscation.

That build is gone, and with it the problem. A Git import takes a token in the
form, uses it for one clone, and forgets it:

- It is never written to disk. `Config::SETTING_FILES` no longer contains a
  repository file at all.
- It is never placed in the clone URL, in `argv`, in a log line or in an error
  message. `GitCli::describeFailure()` also strips a token from git's own
  stderr, because a user may have pasted one into the address by mistake.
- It is cleared from the input field once the clone succeeds, so it does not
  sit in the DOM for the rest of the session.
- The field starts empty on every render. There is no masked `value="••••"`,
  which would be the credential in the page source.

A server upgraded from that build may still have `repository.json` on flash. The
plugin does not read it, and "Clear plugin data" deletes it, so a credential
cannot outlive the feature that collected it.

## 8. Write transaction

1.  Validate request and authorization.
2.  Resolve template ID to a managed path.
3.  Verify revision/hash.
4.  Validate proposed XML.
5.  Create backup.
6.  Write temporary file with restrictive permissions.
7.  Reparse and validate temporary file.
8.  Atomically replace destination.
9.  Record redacted audit event.
10. Return new revision.

On any failure before replacement, leave the original untouched.

## 9. Uninstall behavior

Uninstall removes plugin code only. User templates, backups and settings
must remain unless the user explicitly chooses a separate data purge
action.

That purge is **Settings → Plugin data**, and it is the only path that
removes flash state. It requires a confirmed `POST`
(`purge-plugin-data` with `confirmed=1`) and refuses symlinked targets and
any path outside the plugin directory or the backup root. Two scopes:

- `orphans` (default) — backups of templates that no longer exist, plus
  the operation log and local settings. Existing templates keep every
  version, so rule 8 still holds for everything still listed.
- `all` — additionally the versions of existing templates. This removes
  every restore point and is only reachable through its own button and
  confirmation.

The log is deleted like everything else and **not** written to afterwards.
An earlier version recorded the purge as a final audit line, on the theory
that it should leave evidence of itself. On a real 7.4.1 box that defeated
the purpose: one surviving line is enough for `AuditLog::tail()` to return
a row, so the "Recent activity" panel reappeared after a reinstall and the
plugin still looked like it had left state behind. A purge whose contract
is "remove what uninstall keeps" must remove all of it; the confirmation
dialog records the user's intent instead.

## 10. Security acceptance tests

-   Traversal filename rejected.
-   Symlink escape rejected.
-   XXE payload cannot read local files or access network.
-   CSRF request rejected.
-   Unauthenticated modification rejected.
-   XSS payload rendered as text.
-   Concurrent stale save rejected.
-   Failed write preserves original file.
-   Masked values absent from logs.

Phase 4 adds, in the order the controls appear above:

-   **ZIP** (§6.1): a `../` entry, an absolute path, a backslash path and a
    symlink entry are each refused; an entry over the per-entry cap and an
    archive over the total cap are refused before extraction; two entries
    sharing a basename are both refused; an entry whose declared size lies about
    its real size is refused mid-read; a 200:1 compression ratio is refused as a
    bomb.
-   **Git** (§6.2): `http://`, `ssh://`, `git://`, `file://`, `ext::`, a value
    starting with `-`, userinfo in the URL, a non-443 port, a query string and a
    `..` segment are each refused by `GitUrlPolicy`; a cloned repository cannot
    run a hook; the token appears in no `.git/config`, no log line and no error
    message; a workspace older than the TTL is swept; a workspace id outside the
    generated shape resolves to nothing.
-   **Credential** (§7.1): there is no stored token to leak. The field starts
    empty, the value is never echoed in a response, and a legacy
    `repository.json` is deleted by "Clear plugin data".
-   **Unified write path**: every import — ZIP, Git, a single file, Compose — is
    written by `FilesystemAdapter::writeAtomic` after the same parser and
    validator that guard a manual save, with a backup before a replace.
-   **Corrupt state**: a settings file with an unexpected `version` degrades to
    defaults with a warning and leaves every template file byte-identical.
