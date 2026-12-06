# Release automation

Template Studio releases are cut by GitHub Actions, not by hand. A release is
"the state of `develop` at that moment", so the version is the build time -
`YYYY.MM.DD.HHMMSS` - and never SemVer.

```
develop ──daily job──▶ automation/release-YYYY-MM-DD ──PR──▶ main ──▶ vYYYY.MM.DD.HHMMSS
   ▲                                                          │
   └───────────── back-sync PR (main → develop) ◀──────────────┘
```

## Version rules

| Rule | Value |
| --- | --- |
| Release version | `YYYY.MM.DD.HHMMSS` in `plugin/VERSION` (e.g. `2026.12.06.142629`) |
| Tag | `vYYYY.MM.DD.HHMMSS` |
| Release title | `YYYY.MM.DD.HHMMSS` |
| Timezone | `Asia/Shanghai` (`date_release.py` reads it, never UTC) |
| One per day | any `v<date>*` tag on `origin` blocks a second release that day |
| Monotonic | the new version must be **strictly greater** than `plugin/VERSION` |
| Local dev build | `VERSION=$(date +%Y.%m.%d.%H%M%S) bash plugin/make-plg.sh` (never committed) |

The time part is not decoration. Unraid only offers an update when the version
string changes, so two builds on one day must not share a value; that is why
`make-plg.sh` has always stamped `%H%M%S`. Release builds and local builds use
the same form - there is no separate "dev version" syntax.

`plugin/VERSION` is written by the automation only. On `develop` it means "the
last released build", not "the next one" - do not bump it in a feature branch.
A value in the future postpones every release until that date passes, and the
daily job then only reports `Release postponed`.

Version ordering is compared numerically, part by part
(`2026.12.06.090000 < 2026.12.06.100000`), never as strings. A legacy
date-only value in `plugin/VERSION` is still readable and sorts as if its time
were `000000`, so an old checkout cannot silently win a comparison.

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

The release branch name carries the date only, so re-running the job the same
day refreshes the existing PR instead of opening a second one. Both paths
enable auto-merge with a merge commit. Checks still gate the merge: a red CI
leaves the PR open.

Manual run with `dry_run=true` prints the plan (commits, decision, candidate
version) and creates nothing - no branch, no commit, no tag, no Release.

### `publish-release.yml` - after a push to `main`

Publishing only happens when `plugin/VERSION` **moved forward** in that push.
This is what separates a release PR from a docs-only sync that also touches
`CHANGELOG.md`. Then:

1. validate the CHANGELOG section and that the `.plg` declares this version and
   carries a non-empty `<CHANGES>`;
2. create `vYYYY.MM.DD.HHMMSS` if it does not exist (never overwrite);
3. create the GitHub Release, notes taken from the CHANGELOG section;
4. open (or refresh) the `main → develop` back-sync PR and enable auto-merge.

A push that lowers or repeats `plugin/VERSION` is refused with a warning: no
tag, no Release. The one-release-a-day rule lives in the daily planner, not
here, because that is the only place that *chooses* a version.

Both automation workflows authenticate with a GitHub App token, not
`GITHUB_TOKEN`: events caused by `GITHUB_TOKEN` do not start new workflows, so
the chain release PR → publish → back-sync would break.

## `make-plg.sh` and `<CHANGES>`

`<CHANGES>` is no longer written by hand. The script extracts the
`## [<plugin/VERSION>]` section of `CHANGELOG.md`, escapes XML metacharacters,
and refuses a missing or empty section. Two cases are distinguished:

| Build | Section used |
| --- | --- |
| `VERSION` untouched (= `plugin/VERSION`) | the exact section; a missing one is an error |
| `VERSION=... ` override (local build) | the exact section, or `[Unreleased]` with a note |

The override fallback is what keeps `VERSION=$(date +%Y.%m.%d.%H%M%S)
bash plugin/make-plg.sh` usable for a throwaway build without writing a
changelog entry for it. A release cannot slip through that path:
`date_release.py verify` rejects any `.plg` whose first `<CHANGES>` line is not
`### <version>`, and rejects content leaking from `[Unreleased]`.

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
| `Release postponed: ... must be strictly newer` | `plugin/VERSION` is now or in the future; wait, or correct the value |
| `Release postponed: ... already shipped as ...` | that calendar day is already published; the next release waits for tomorrow |
| `No pending commits` | `main` already contains everything in `develop` |
| `CHANGELOG.md has no '## [x]' section` | the version and the changelog disagree |
| `did not move forward` in the publish log | `plugin/VERSION` went backwards on `main`; no tag was created |
| back-sync PR conflicts | `develop` edited `CHANGELOG.md`/`plugin/VERSION` by hand; resolve by keeping the released values |
| auto-merge error | *Allow auto-merge* is off, or the checks are not selected in the ruleset |

## Local commands

```bash
# plan today's release without touching anything
python3 .github/scripts/date_release.py prepare \
  --base origin/main --head origin/develop --dry-run

# rebuild the .plg from the current CHANGELOG section
bash plugin/make-plg.sh

# throwaway build with a fresh timestamp, using [Unreleased] for <CHANGES>
VERSION="$(date +%Y.%m.%d.%H%M%S)" bash plugin/make-plg.sh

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
