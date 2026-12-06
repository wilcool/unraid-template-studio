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

## 6. Archive formats (out of scope)

There is no ZIP or other archive packaging or extraction, for import or
export. A template moves in and out of the plugin as exactly one `.xml` file
(read in the browser for import, streamed by the API for export), so archive
path traversal ("ZIP slip") cannot occur. Any future archive support must add
that control before it ships, not after.

## 7. Secret handling

-   Mask is UI presentation only.
-   Do not log values for fields marked Mask.
-   Avoid storing runtime secrets in plugin metadata.
-   Warn when exporting templates that contain non-empty masked values.
-   Offer redaction during export.
-   Never include secrets in diagnostics or error messages.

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
-   Malicious ZIP path rejected. *(Not applicable: no archive support exists;
    a template is always a single `.xml` file. See §6.)*
-   Concurrent stale save rejected.
-   Failed write preserves original file.
-   Masked values absent from logs.
