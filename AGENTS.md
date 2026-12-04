# Instructions for AI Coding Agents

## Project objective

Build Unraid Template Studio, a native Unraid plugin for managing Docker
template XML files. Follow the requirements in `docs/` before
implementing features.

## Mandatory engineering rules

1.  Do not modify Unraid core files or patch Docker Manager.
2.  Do not add Docker Socket access or container lifecycle operations to
    MVP.
3.  Do not accept arbitrary filesystem paths from the browser.
4.  Do not execute shell commands from template values.
5.  Do not assume an undocumented XML element or attribute is supported.
6.  Preserve unknown XML nodes, attributes, comments and namespaces. If
    safe preservation is not possible, use source-only mode or require
    explicit user confirmation.
7.  Never silently drop unsupported Compose or XML constructs.
8.  Every destructive or modifying operation must be recoverable through
    backup.
9.  Use revision/hash checks to prevent overwriting concurrent changes.
10. Use safe temporary-file writes and atomic replacement where
    supported.
11. Disable XML external entity processing and network resolution.
12. Do not log masked values, tokens, passwords or other secrets.
13. Keep core features offline-capable.
14. Do not introduce a database or long-running service without an
    approved architecture change.
15. Add tests for every parser, serializer, validator and filesystem
    behavior change.

## Workflow

Before coding: - Read `README.md` and all relevant documents under
`docs/`. - Inspect the repository and existing conventions. - Verify
target Unraid versions and actual plugin integration APIs. - Record
assumptions that require validation.

For each feature: - Implement the smallest cohesive change. - Add
unit/integration tests. - Run tests and static checks available in the
environment. - Update documentation. - Report changed files, test
results, limitations and any unverified assumptions.

## Code quality

-   Prefer small classes with explicit responsibilities.
-   Keep filesystem operations behind one adapter.
-   Keep XML parsing and serialization separate from UI logic.
-   Validate all external input server-side.
-   Use stable IDs for Config entries.
-   Keep frontend state explicit and deterministic.
-   Avoid unnecessary dependencies.
-   Pin bundled frontend dependencies and include license notices.

## Completion reporting

Do not claim Unraid compatibility based only on XML parsing. State which
Unraid versions and native UI workflows were actually tested. Clearly
distinguish passing automated tests from manual Unraid integration
tests.
