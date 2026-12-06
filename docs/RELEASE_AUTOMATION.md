# Release automation

Template Studio releases are cut by GitHub Actions, not by hand. A release is
"the state of `develop` on that day", so the version is always a calendar date -
never SemVer.

```
develop ──daily job──▶ automation/release-YYYY-MM-DD ──PR──▶ main ──▶ vYYYY.MM.DD
   ▲                                                          │
   └───────────── back-sync PR (main → develop) ◀──────────────┘
```

## Version rules

| Rule | Value |
| --- | --- |
| Release version | `YYYY.MM.DD` in `plugin/VERSION` |
| Tag | `vYYYY.MM.DD` |
| Release title | `YYYY.MM.DD` |
| Timezone | `Asia/Shanghai` (`date_release.py` reads it, never UTC) |
| One per day | the second attempt stops at the existing tag |
| Monotonic | `today` must be **strictly greater** than `plugin/VERSION` |
| Local dev build | `VERSION=YYYY.MM.DD.N plugin/make-plg.sh` (never committed) |

`plugin/VERSION` is written by the automation only. On `develop` it means "the
last released version", not "the next one" - do not bump it in a feature
branch: the daily job would then postpone itself until that date passes.

## What triggers a release

| Commit type | Release |
| --- | --- |
| `feat`, `fix`, `perf`, `refactor`, `revert` | yes |
| `docs`, `test`, `build`, `ci`, `chore`, `style` | no, sync PR instead |
| any type with `!` or a `BREAKING CHANGE:` / `BREAKING-CHANGE:` footer | yes |

Anything that is not a Conventional Commit is reported as a warning in the run
log and does not trigger a release. A batch that mixes release and non-release
types produces one release.

## Workflows

### `ci.yml` - every push to `main`/`develop` and every PR

PHP syntax, the test suites, ShellCheck, a `.txz`/`.plg` build, and the
`release automation` job (Python tests, workflow YAML, and a check that the
committed `.plg` matches `plugin/VERSION` and its CHANGELOG section).

### `daily-release.yml` - 19:00 UTC = 03:00 Asia/Shanghai

```text
pending commits in origin/main..origin/develop?
  none                         -> do nothing
  release-producing            -> automation/release-YYYY-MM-DD + PR into main
  docs/test/build/ci/chore     -> automation/sync-YYYY-MM-DD  + PR into main
```

Both paths enable auto-merge with a merge commit. The PR is refreshed in place
if one with the same head branch is already open. Checks still gate the merge:
a red CI leaves the PR open.

Manual run with `dry_run=true` prints the plan (commits, decision, dates) and
creates nothing - no branch, no commit, no tag, no Release.

### `publish-release.yml` - after a push to `main`

Publishing only happens when `plugin/VERSION` **changed** in that push. This is
what separates a release PR from a docs-only sync that also touches
`CHANGELOG.md`. Then:

1. validate the CHANGELOG section and that the `.plg` declares this version and
   carries a non-empty `<CHANGES>`;
2. create `vYYYY.MM.DD` if it does not exist (never overwrite);
3. create the GitHub Release, notes taken from the CHANGELOG section;
4. open (or refresh) the `main → develop` back-sync PR and enable auto-merge.

Both automation workflows authenticate with a GitHub App token, not
`GITHUB_TOKEN`: events caused by `GITHUB_TOKEN` do not start new workflows, so
the chain release PR → publish → back-sync would break.

## Manual GitHub settings

These are repository settings, not code. None of them can be applied by a
workflow run:

1. **GitHub App** `unraid-template-studio-release-bot`: install it on the
   `wilcool` account, grant it `unraid-template-studio` only, permissions
   `Contents: read and write`, `Pull requests: read and write`,
   `Metadata: read-only`, then generate a private key.
2. **Actions secrets**: `RELEASE_APP_ID` and `RELEASE_APP_PRIVATE_KEY`. Paste
   the key as-is; never put it in the repository, an issue or a chat.
3. **Allow auto-merge** in *Settings → General → Pull Requests*.
4. **Ruleset for `main`**: keep *Require a pull request*, *Require status
   checks*, *Block force pushes*, *Restrict deletions*. The required checks must
   be picked from a real run - open any PR and copy the exact job names:
   `verify (PHP 8.2)`, `verify (PHP 8.3)`, `verify (PHP 8.4)`,
   `community applications metadata`, `build artifacts`, `release automation`.
5. Do not add a required check for `Publish Date-based Release` - it only runs
   on `main`.

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| `Release postponed` in the daily log | `plugin/VERSION` is today or later; a release must be strictly newer |
| `Tag v… already exists` | that day is already published; the next release waits for tomorrow |
| `No pending commits` | `main` already contains everything in `develop` |
| `CHANGELOG.md has no '## [x]' section` | the version and the changelog disagree |
| back-sync PR conflicts | `develop` edited `CHANGELOG.md`/`plugin/VERSION` by hand; resolve by keeping the released values |
| auto-merge error | *Allow auto-merge* is off, or the checks are not selected in the ruleset |

## Local commands

```bash
# plan today's release without touching anything
python3 .github/scripts/date_release.py prepare \
  --base origin/main --head origin/develop --dry-run

# rebuild the .plg from the current CHANGELOG section
bash plugin/make-plg.sh

# prove the committed .plg belongs to the current version
python3 .github/scripts/date_release.py verify \
  --version "$(tr -d '[:space:]' < plugin/VERSION)"

# run the automation tests (throwaway repos; no tag, no Release)
python3 tests/release/test_release_automation.py
```

On Windows, `bash` on `PATH` is often the WSL shim, which cannot see a
`D:\...` checkout. Point `BASH` at Git Bash:

```bash
BASH="/c/Program Files/Git/bin/bash.exe" python3 tests/release/test_release_automation.py
```
