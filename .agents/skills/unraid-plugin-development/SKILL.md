---
name: unraid-plugin-development
description: Develop and maintain native Unraid plugins, including PLG packaging, PHP WebGUI pages, install/upgrade/uninstall lifecycle, filesystem layout, and compatibility. Use when changing Template Studio's plugin code or installer.
---

# Unraid Plugin Development

## Mission

在不破坏 Unraid 主机、用户模板或插件持久化数据的前提下，协助开发和维护 Template Studio 原生 Unraid 插件。优先遵循仓库已有架构、命名、编码风格和测试方式；不要凭空引入框架或服务。

## Start every task with repository reconnaissance

1. Read the repository `README`, `CHANGELOG`, contribution notes and relevant design documents.
2. Inspect the current tree. Confirm the actual PLG entry point and source paths; do not assume paths from an old task.
3. Read the target implementation and its callers before editing.
4. Identify supported Unraid versions from project metadata and tested environments.
5. Inspect existing tests and fixtures. Reuse them; do not create parallel test conventions without reason.
6. Report a concise plan and classify actions as read-only or mutating.

Expected project layout (verify before use):

```text
plugin/template-studio.plg
plugin/source/usr/local/emhttp/plugins/template-studio/
```

## PLG packaging and lifecycle

Treat the `.plg` as an installation manifest, not merely a download link.

Review:
- Plugin identity, version, author, support/project URLs and plugin metadata.
- Installation paths and ownership/permissions.
- Whether the installer is self-contained (for example, INLINE payloads) or fetches release artifacts.
- Temporary/staging paths and cleanup on failure.
- Idempotency: repeated install/upgrade should not duplicate or corrupt state.
- Upgrade behavior when files are missing, partially installed or from an older version.
- Uninstall behavior and preservation of persistent user data.
- Error handling and useful diagnostics.

### Data preservation rule

Separate executable plugin files from persistent user data.

Known project convention (verify in source before changing):
- Program files: `/usr/local/emhttp/plugins/template-studio/`
- Persistent configuration/backups: `/boot/config/plugins/template-studio/`

Uninstall should remove only files owned by the plugin's program installation unless the user explicitly requests data removal and confirms the exact target. Never use broad recursive deletion against a parent directory.

### Safer update design

When modifying installation logic, evaluate this pattern:
1. Download/extract into a uniquely named temporary staging directory.
2. Validate expected files and integrity.
3. Preserve the currently working installation until validation succeeds.
4. Move/swap into place using the safest supported filesystem operation.
5. On failure, clean only the task's own temporary files and retain the previous working version.
6. Log actionable errors.

Do not claim atomicity unless the actual operations and filesystem semantics guarantee it. For INLINE payloads, adapt the staging approach to the real PLG execution model.

## WebGUI and PHP

- Follow the existing Unraid WebGUI integration patterns in this repository.
- Escape output according to context: HTML text, HTML attribute, URL, JavaScript and CSS contexts are different.
- Validate all request inputs server-side; browser validation is usability, not a security boundary.
- Use explicit request methods and CSRF protection for state-changing operations, following the project’s established Unraid-compatible approach.
- Enforce authorization/permissions server-side.
- Avoid exposing filesystem paths, secrets, raw exception traces or sensitive template values in user-facing errors.
- Keep operations bounded: file size, number of entries, recursion depth, execution time and memory.
- Use clear, accessible labels and actionable validation messages.
- Avoid introducing a database, Redis, object storage or external runtime dependency unless the user explicitly approves the architectural change.

## Unraid compatibility

- Do not assume a generic Linux distribution layout.
- Check the actual Unraid PHP version, extensions, shell utilities and filesystem behavior relevant to the feature.
- Do not rely on optional PHP extensions without checking availability and declaring the requirement.
- Treat `/boot` as flash-backed persistent storage; avoid unnecessary frequent writes.
- Do not assume Docker templates are stored at one hard-coded path unless the current implementation and supported Unraid versions establish that.
- Avoid changing Unraid core files or undocumented internal APIs.
- Prefer documented interfaces and repository-local compatibility wrappers.

## Command safety

Default to read-only on a live Unraid host. Safe examples include reading version information, listing files, inspecting logs and parsing XML in memory.

Require explicit user approval before:
- `installplg`, `removepkg`, plugin install/uninstall/update;
- service, Docker, WebGUI or host restarts;
- writes/deletes under `/boot/config`, `/boot/config/plugins`, `/mnt/user`, `/var/lib/docker` or other user-data paths;
- replacing templates, configuration, plugin binaries or backups;
- running an installer or upgrade script.

Before requesting approval, state the exact command, target paths, expected changes, possible impact and rollback plan.

## Deliverables

For code changes:
- Summarize files changed and behavior.
- Explain compatibility implications.
- Add or update tests.
- Provide exact local verification commands.
- Distinguish tests actually run from tests merely recommended.
- Do not say “tested on Unraid” unless the test was actually run on an Unraid host.

## Avoid

- Guessing Unraid API behavior.
- Replacing project architecture for stylistic reasons.
- Deleting persistent data during uninstall.
- Running mutating commands on the user's NAS without approval.
- Treating a successful PHP syntax check as proof of runtime compatibility.
