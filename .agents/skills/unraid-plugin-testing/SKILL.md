---
name: unraid-plugin-testing
description: Design and run local and Unraid-device tests for Template Studio, including PHPUnit, PHP compatibility, XML fixtures, shell/PLG validation, CI and release verification.
---

# Unraid Plugin Testing

## Mission

建立可重复、分层的验证体系，并准确报告哪些检查真正执行过。测试通过不等于 Unraid 实机兼容，也不等于 CA 接收。

## Test layers

### 1. Fast local checks

- PHP syntax check for changed PHP files.
- XML well-formedness for fixtures and metadata.
- Shell syntax check for changed scripts.
- PLG XML/manifest structure validation.
- Formatting/lint checks already used by the repository.

### 2. Unit and integration tests

- Run the repository's existing PHPUnit/Pest command.
- Test parser/serializer behavior with real fixtures.
- Test validation errors and boundary conditions.
- Test filesystem operations in temporary directories only.
- Mock external services and avoid requiring a live Unraid host.
- Test failure paths, not only happy paths.

### 3. Packaging checks

- Build the PLG using the repository's documented build script.
- Inspect the generated artifact and confirm expected source files are included.
- Verify no development-only files, credentials or local paths are packaged.
- Parse/inspect the generated PLG.
- Compare version metadata and changelog.
- Do not install the artifact on a host as part of a local build check.

### 4. Device validation

Only with user authorization for any mutating action:
- record Unraid version and relevant PHP version/extensions;
- inspect current plugin state before installation;
- install/update in a controlled test window;
- verify WebGUI page, logs, permissions and feature behavior;
- test upgrade from previous supported version;
- test uninstall and confirm persistent data remains;
- record exact commands, outputs and host version.

Default device session is read-only. Installation, removal, restart, overwrite, restore or data mutation requires explicit approval.

## PHP environment

- Check `php -v`, `php -m` and `phpunit --version`.
- If code uses `DOMDocument`, verify the `dom` extension is installed and enabled.
- Check `xml` and `libxml` where relevant.
- Do not interpret an environment-missing extension as an application test failure without reporting the distinction.
- CI should explicitly install required PHP extensions and use the intended PHP version matrix.
- Do not silently skip tests that require an extension; report them as skipped/unavailable.

## Test fixture principles

- Keep fixtures representative and sanitized.
- Include edge cases and malformed inputs.
- Avoid storing real passwords, tokens, subscription URLs, UUIDs, keys or personal data.
- Keep fixture names descriptive.
- For XML transformations, assert semantic preservation and unknown-field behavior.
- For import/export, test collision handling and no-overwrite defaults.

## CI principles

- Use deterministic dependency installation.
- Pin or constrain tool versions deliberately.
- Run syntax, unit, XML, shell and packaging checks.
- Keep secrets out of logs and test output.
- Do not make CI publish releases or push tags on ordinary pull requests.
- Separate test workflows from release/publish workflows.
- Report PHP version and extension matrix in CI.

## Accurate test reporting

Use explicit labels:
- `PASS`: executed and passed.
- `FAIL`: executed and failed.
- `SKIP`: intentionally skipped by test configuration.
- `BLOCKED`: could not run due to missing tool, extension, permission or environment.
- `NOT RUN`: not executed.

A report should state:
- exact command;
- runtime/tool versions;
- number of tests/assertions if available;
- skipped/blocked tests and reasons;
- whether it ran locally, in CI or on Unraid hardware;
- known gaps.

Never combine counts from different test suites or runs unless the aggregation is well-defined.
