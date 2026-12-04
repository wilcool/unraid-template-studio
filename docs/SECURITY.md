# Security Specification

## 1. Threat model

The plugin handles files that influence container configuration and may
contain sensitive values. Threats include malicious uploaded XML, path
traversal, CSRF, XSS, unauthorized file modification, ZIP Slip,
concurrent writes, accidental deletion and secret leakage.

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

## 6. ZIP import controls

-   Inspect archive entries before extraction.
-   Reject absolute paths, `..` traversal, symlinks and unexpected file
    types.
-   Enforce entry count and expanded-size limits.
-   Extract only XML files into a controlled staging directory.
-   Validate all files before importing any, or clearly report
    partial-import semantics.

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

## 10. Security acceptance tests

-   Traversal filename rejected.
-   Symlink escape rejected.
-   XXE payload cannot read local files or access network.
-   CSRF request rejected.
-   Unauthenticated modification rejected.
-   XSS payload rendered as text.
-   Malicious ZIP path rejected.
-   Concurrent stale save rejected.
-   Failed write preserves original file.
-   Masked values absent from logs.
