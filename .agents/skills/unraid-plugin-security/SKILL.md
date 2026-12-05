---
name: unraid-plugin-security
description: Perform security-focused reviews of Unraid plugins and PHP applications, especially XML parsing, filesystem operations, uploads, archives, backups, CSRF, XSS, command execution and CI supply chain.
---

# Unraid Plugin Security Review

## Mission

审查 Template Studio 的攻击面和数据安全，重点关注模板 XML、文件导入导出、归档包、Git 同步、备份恢复、WebGUI 请求和插件安装更新。

Use a threat-model-first approach. Do not make a security claim based only on a grep or a single static scan.

## Threat model

Identify:
- attacker capabilities (unauthenticated remote user, authenticated low-privilege user, malicious template/Compose file, compromised remote repository, local host user);
- trust boundaries (browser → PHP, uploaded file → parser, archive → filesystem, Git remote → local files, installer → system paths);
- assets (Unraid host, Docker templates, plugin settings, backup archives, Git credentials, tokens and private values);
- impact (arbitrary file write/read, command execution, credential disclosure, denial of service, data loss).

State assumptions and out-of-scope threats.

## PHP/WebGUI controls

Review:
- authentication and authorization for every state-changing endpoint;
- CSRF token validation and origin/request-method handling;
- output encoding by context to prevent XSS;
- strict input validation and allowlists;
- safe handling of redirects and URLs;
- no secrets or full exception traces in responses/logs;
- secure session/cookie assumptions consistent with Unraid WebGUI;
- rate/size/time limits for expensive operations.

Do not assume a request is safe because it originates from the WebGUI.

## XML and Compose parsing

- Disable external entity expansion and external network resolution (XXE).
- Prevent entity expansion/resource-exhaustion attacks.
- Enforce input byte limits and parser limits.
- Treat all imported XML/Compose values as untrusted.
- Never execute interpolation, shell fragments or Compose `command` values during parsing or preview.
- Do not fetch arbitrary remote references while validating unless explicitly designed, constrained and approved.
- Validate encoding and reject malformed documents cleanly.

## Filesystem and archive safety

For every path derived from user input or archive entry:
- canonicalize and validate the destination;
- prevent traversal (`../`, absolute paths, drive prefixes, NUL bytes and platform-specific separators);
- prevent symlink/hardlink escape where applicable;
- ensure extraction remains within the intended staging directory;
- reject duplicate/conflicting archive paths;
- enforce archive entry count, total expanded size and compression-ratio limits;
- avoid following attacker-controlled symlinks;
- use restrictive permissions for secrets and backups;
- write to staging and validate before replacing live data;
- never recursively delete a path that has not been proven to be plugin-owned and constrained.

Test ZIP Slip, symlink traversal, overwrite attempts, malformed archives and partial extraction failures.

## Shell and process execution

- Avoid shell execution where a PHP/library API is sufficient.
- If a process is necessary, use argument arrays/process APIs where available; do not concatenate untrusted input into shell commands.
- Validate executable paths and arguments.
- Bound execution time and output.
- Check exit status and handle partial failure.
- Do not log tokens, passwords, private keys, full subscription URLs or other credentials.

## Backup, restore and Git sync

- Treat backups and Git repositories as untrusted inputs.
- Validate manifests, file types, paths and versions before restore.
- Preview restore impact and detect conflicts.
- Never silently overwrite current templates/configuration.
- Keep secrets out of Git by default; inspect staged diffs and generated files.
- Use least-privilege credentials and avoid embedding tokens in remote URLs.
- Define rollback and recovery behavior.
- Require explicit user confirmation for destructive restore, overwrite, push or delete operations.

## Installer and supply chain

Review:
- HTTPS sources and pinned versions/hashes where applicable;
- integrity verification for downloaded artifacts;
- least-privilege filesystem writes;
- safe temporary directories and cleanup;
- no untrusted remote script piped directly to shell;
- dependency pinning and CI action pinning where practical;
- release artifact provenance and reproducible packaging where feasible.

## Severity and report format

Classify findings:
- Critical: likely host compromise or broad data loss.
- High: unauthorized file write/read, command execution, credential exposure, destructive restore.
- Medium: meaningful privilege-boundary weakness, exploitable XSS/CSRF, denial of service.
- Low: defense-in-depth or limited-impact issue.
- Informational: hardening or maintainability observation.

Each finding must include:
1. Severity and confidence.
2. File/function/line reference.
3. Preconditions and attack path.
4. Concrete impact.
5. Minimal remediation.
6. Regression test.

Do not label a theoretical concern as a confirmed vulnerability. Distinguish confirmed issue, plausible risk and hardening suggestion.
