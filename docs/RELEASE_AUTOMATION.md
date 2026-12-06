# Release automation

Template Studio releases are cut by GitHub Actions, not by hand. A release is
"the state of `develop` at that moment", so the version is the build time -
`YYYY.MM.DD.HHMMSS` - and never SemVer.

```
develop ──daily job──▶ automation/release (develop + 1 release commit) ──full merge──▶ main ──▶ vYYYY.MM.DD.HHMMSS
   ▲                                                                                     │
   └──────────────── normal merge when develop next needs main ──────────────────────────┘
```

## Version rules

| Rule | Value |
| --- | --- |
| Release version | `YYYY.MM.DD.HHMMSS` in `plugin/VERSION` (e.g. `2026.12.06.142629`) |
| Tag | `vYYYY.MM.DD.HHMMSS` |
| Release title | `YYYY.MM.DD.HHMMSS` |
| Timezone | `Asia/Shanghai` (`date_release.py` reads it, never UTC) |
| Releases per day | **unlimited** — each release gets its own build time |
| Monotonic | the new version must be **strictly greater than the newest released tag** |
| Idempotency | the tag — one build time is never published twice |
| Local dev build | `VERSION=$(date +%Y.%m.%d.%H%M%S) bash plugin/make-plg.sh` (never committed) |

The time part is not decoration. Unraid only offers an update when the version
string changes, so two builds on one day must not share a value; that is why
`make-plg.sh` has always stamped `%H%M%S`. Release builds and local builds use
the same form - there is no separate "dev version" syntax.

There is **no one-release-a-day limit**. Several releases may ship on the same
day; what the automation refuses is a build time that is not strictly newer than
everything already tagged, and republishing one build time twice.

`plugin/VERSION` is written by the automation only, and **`develop` owns it**.
Each release commit advances develop's value, and the pull request into `main`
is a full merge of that branch - no file is excluded, no value is skipped, so
`main` simply takes develop's version. Because develop advances with every
release, the two branches never drift apart and there is nothing to back-sync;
when develop next needs something from main, it is a normal `git merge main`.

The monotonicity check uses the **tag set on origin** rather than
`plugin/VERSION` because a tag records what actually shipped: a hand edit to
VERSION afterwards would otherwise look like a publishable value.

A value in the future compared with the current build time is a hard error, not
a postponement. Silently reporting `Release postponed` every day while nothing
ships is the failure mode this replaced.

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
  release-producing            -> automation/release + PR into main
  docs/test/build/ci/chore     -> automation/sync    + PR into main
```

Both branches are **develop plus nothing else**: a release branch is develop
with one extra commit that stamps the version, archives `[Unreleased]` and
rebuilds the `.plg`; a sync branch is develop as it stands. The pull request
into `main` is therefore a **full merge** - every file, including
`plugin/VERSION`, comes from develop. Nothing is excluded or special-cased.

The branch name is fixed (`automation/release`, `automation/sync`), not dated.
Releases may happen several times a day, and a dated name would leave yesterday's
release PR open while a second branch rewrote the same three files. A fixed name
means a rerun refreshes the pending PR instead of racing it.

Both paths enable auto-merge with a merge commit. Checks still gate the merge: a
red CI leaves the PR open.

Manual run with `dry_run=true` prints the plan (commits, decision, candidate
version) and creates nothing - no branch, no commit, no tag, no Release.

### `publish-release.yml` - after a push to `main`

Publishing only happens when `plugin/VERSION` **moved forward** in that push.
This is what separates a release PR from a docs-only sync that also touches
`CHANGELOG.md`. Then:

1. validate the CHANGELOG section and that the `.plg` declares this version and
   carries a non-empty `<CHANGES>`;
2. create `vYYYY.MM.DD.HHMMSS` if it does not exist (never overwrite);
3. create the GitHub Release, notes taken from the CHANGELOG section.

There is **no back-sync step**, and none is needed: develop owns the version
and moves it forward in the release commit itself, so develop is never behind
main in the first place. `publish-release` therefore needs no
`pull-requests: write`.

A push that lowers or repeats `plugin/VERSION` is refused with a warning: no
tag, no Release.

Both automation workflows authenticate with a GitHub App token, not
`GITHUB_TOKEN`: events caused by `GITHUB_TOKEN` do not start new workflows, so
the chain release PR → publish would break.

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

1. **GitHub App** `unraid-template-studio-release-bot`: create it, set
   permissions `Contents: read and write`, `Pull requests: read and write`,
   `Metadata: read-only`, generate a private key - and then **install it on the
   repository**. Creating the App and storing its credentials is not enough:
   without an installation, `actions/create-github-app-token` fails at the very
   first step with

   ```
   Not Found - /rest/apps/apps#get-a-repository-installation-for-the-authenticated-app
   ```

   The two settings are separate screens and the failure does not say which one
   is missing, so check the installation first when the token step goes red.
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
| `must be strictly newer than everything already published` | the build time is older than or equal to the newest tag on origin; wait, or check the runner clock |
| `is in the future compared with` | `plugin/VERSION` was hand-edited to a future date; correct it on develop |
| `already exists; refusing to republish` | that build time is already tagged; nothing is wrong, this run is a duplicate |
| `No pending commits` | `main` already contains everything in `develop` |
| `already has a section for ...` | develop pre-wrote a CHANGELOG section for a version the automation is about to generate; delete it and let the release write it |
| the release PR shows conflicts | develop and main diverged and were not merged; merge `main` into `develop` and let auto-merge retry. The automation never resolves conflicts by side |
| `did not move forward` in the publish log | `plugin/VERSION` went backwards on `main`; no tag was created |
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
