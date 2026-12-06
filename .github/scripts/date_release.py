#!/usr/bin/env python3

"""
Unraid Template Studio - date-based release automation.

The release version is the build time in Asia/Shanghai, YYYY.MM.DD.HHMMSS,
which is the form plugin/make-plg.sh has always produced. The time part is
load-bearing: Unraid only offers an update when the version string changes, so
two builds - or two releases - on the same day must not share a value. SemVer
is deliberately not used: a release is "the state of develop at that moment".

There is no "one release per day" rule. The only ordering invariant is that a
release must be strictly newer than every release tag already on origin, which
a build-time version satisfies by construction and which keeps working when
several releases ship in one day.

develop owns the version, and main receives it by a full merge. A release is
one commit on top of develop that stamps plugin/VERSION, archives [Unreleased]
and rebuilds the .plg; the pull request into main is then a plain merge of that
branch - no file is excluded, skipped or resolved by side. Because develop's
VERSION advances with every release, develop never drifts behind main and no
main -> develop back-sync is needed.

Conventional Commits:
  feat, fix, perf, refactor, revert      -> release
  docs, test, build, ci, chore, style    -> no release on their own
  "!" after the type, or a BREAKING CHANGE: / BREAKING-CHANGE: footer -> release

Commands:
  prepare --base origin/main --head origin/develop [--dry-run]
      Decide whether today's state of develop is a release, a plain sync, or
      nothing to do. On a release it branches from develop, writes
      plugin/VERSION, archives the [Unreleased] CHANGELOG section under the new
      version, regenerates the .plg and commits all three as one release commit
      on an automation/release branch. Everything is reported through
      GITHUB_OUTPUT; the workflow owns pushing.

  notes --version YYYY.MM.DD.HHMMSS --output FILE
      Extract that version's CHANGELOG section as GitHub Release notes.

Safety rules implemented here (not in the workflows, so they hold for every
caller):
  - never publish a version that is not strictly newer than every release tag
    already on origin, and never one older than plugin/VERSION
  - never publish twice for one build time (the tag is the idempotency key);
    there is no per-day cap, several releases may ship in a day
  - never duplicate a CHANGELOG section
  - never touch plugin/VERSION on the non-release sync path
  - --dry-run performs no write, no branch, no commit, no tag
"""

import argparse
import os
import re
import shutil
import subprocess
import sys
import uuid
import xml.dom.minidom
from collections import defaultdict
from datetime import datetime, timedelta, timezone
from pathlib import Path

try:
    from zoneinfo import ZoneInfo
except ImportError:  # pragma: no cover - Python < 3.9
    ZoneInfo = None

# TS_REPO_ROOT exists so the tests can point the whole script at a throwaway
# repository. Production never sets it and resolves to the real checkout.
ROOT = Path(
    os.environ.get("TS_REPO_ROOT")
    or Path(__file__).resolve().parents[2]
).resolve()

VERSION_FILE = ROOT / "plugin/VERSION"
CHANGELOG_FILE = ROOT / "CHANGELOG.md"



# A release version is the build time, YYYY.MM.DD.HHMMSS, in Asia/Shanghai.
# The legacy date-only form is still *read* from plugin/VERSION so an old
# checkout does not hard-fail, but it is never written.
VERSION_PATTERN = re.compile(r"^\d{4}\.\d{2}\.\d{2}\.\d{6}$")
LEGACY_VERSION_PATTERN = re.compile(r"^\d{4}\.\d{2}\.\d{2}$")
READABLE_VERSION_PATTERN = re.compile(r"^\d{4}\.\d{2}\.\d{2}(?:\.\d{1,6})?$")

# make-plg.sh is bash. On Windows "bash" on PATH is often the WSL shim, which
# cannot see the checkout; BASH= lets dev machines and the tests point at the
# real one. CI needs nothing.
BASH = os.environ.get("BASH") or "bash"

COMMIT_PATTERN = re.compile(
    r"^(feat|fix|perf|refactor|docs|style|test|build|ci|chore|revert)"
    r"(?:\([^)]+\))?(!)?:\s*(.+)$"
)

BREAKING_PATTERN = re.compile(
    r"(?im)^BREAKING[ -]CHANGE:"
)

SCOPE_PATTERN = re.compile(
    r"^[^(]+\(([^)]+)\)"
)

CATEGORIES = {
    "feat": "Added",
    "fix": "Fixed",
    "perf": "Performance",
    "refactor": "Changed",
    "docs": "Documentation",
    "style": "Changed",
    "test": "Tests",
    "build": "Build",
    "ci": "CI",
    "chore": "Maintenance",
    "revert": "Reverted",
}

CATEGORY_ORDER = [
    "Added",
    "Changed",
    "Fixed",
    "Performance",
    "Documentation",
    "Tests",
    "Build",
    "CI",
    "Maintenance",
    "Reverted",
]

RELEASE_TYPES = {
    "feat",
    "fix",
    "perf",
    "refactor",
    "revert",
}


def log(message):
    print(message, flush=True)


def warn(message):
    print(f"::warning::{message}", flush=True)


def git(*args, check=True):
    result = subprocess.run(
        ["git", *args],
        cwd=ROOT,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )

    if check and result.returncode != 0:
        raise RuntimeError(
            f"git {' '.join(args)} failed: {result.stderr.strip()}"
        )

    return result.stdout.strip()


def git_raw(*args):
    """Run git and keep the output byte-for-byte.

    ``git()`` strips whitespace, and Python counts \\x1c-\\x1f (the record and
    unit separators used below) as whitespace, which silently deletes the
    separators and every commit whose body is empty.
    """
    result = subprocess.run(
        ["git", *args],
        cwd=ROOT,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )

    if result.returncode != 0:
        raise RuntimeError(
            f"git {' '.join(args)} failed: {result.stderr.strip()}"
        )

    return result.stdout


def set_output(**values):
    """Write GITHUB_OUTPUT, using the block form for multi-line values.

    A bare ``key=value`` line cannot carry a newline: the runner rejects the
    whole file with "Invalid value. Matching delimiter not found", which used
    to swallow the PR body.
    """
    output_file = os.environ.get("GITHUB_OUTPUT")

    lines = []

    for key, value in values.items():
        text = "" if value is None else str(value)

        if "\n" in text or "\r" in text:
            delimiter = f"EOF_{key.upper()}_{uuid.uuid4().hex[:12]}"
            lines.append(f"{key}<<{delimiter}")
            lines.append(text)
            lines.append(delimiter)
        else:
            lines.append(f"{key}={text}")

    if output_file:
        with open(output_file, "a", encoding="utf-8") as handle:
            handle.write("\n".join(lines) + "\n")
    else:
        print("\n".join(lines), flush=True)


def set_summary(markdown):
    summary_file = os.environ.get("GITHUB_STEP_SUMMARY")

    if not summary_file:
        log(markdown)
        return

    Path(summary_file).write_text(markdown + "\n", encoding="utf-8")


def shanghai_timezone():
    if ZoneInfo is not None:
        try:
            return ZoneInfo("Asia/Shanghai")
        except Exception:  # missing tzdata, e.g. Windows without tzdata
            pass

    # Asia/Shanghai has been UTC+8 without DST since 1991.
    return timezone(timedelta(hours=8), "Asia/Shanghai")


def get_now():
    """Current time in Asia/Shanghai.

    TS_RELEASE_NOW ("2026-12-06T14:30:00") pins it so tests are deterministic;
    production never sets it.
    """
    override = os.environ.get("TS_RELEASE_NOW")

    if override:
        return datetime.strptime(override, "%Y-%m-%dT%H:%M:%S").replace(
            tzinfo=shanghai_timezone()
        )

    return datetime.now(shanghai_timezone())


def get_today():
    """The Shanghai calendar date, used for branch names and human messages."""
    return get_now().strftime("%Y.%m.%d")


def get_release_version():
    """The version a release published right now would carry.

    Date plus time, so repeated builds are visible to Unraid's update check and
    a same-day re-release cannot collide with an earlier one.
    """
    return get_now().strftime("%Y.%m.%d.%H%M%S")


def version_key(version):
    """Numeric ordering for YYYY.MM.DD[.HHMMSS] versions.

    String comparison is not enough: a legacy date-only 2026.12.07 must sort
    after 2026.12.06.235959, and 90000 must sort before 100000. Padding a
    missing time with zero gives both.
    """
    parts = [int(part) for part in version.split(".")]

    while len(parts) < 4:
        parts.append(0)

    return tuple(parts[:4])


def read_version():
    if not VERSION_FILE.is_file():
        raise RuntimeError(f"Missing version file: {VERSION_FILE}")

    version = VERSION_FILE.read_text(encoding="utf-8").strip()

    if not READABLE_VERSION_PATTERN.fullmatch(version):
        raise RuntimeError(
            f"Invalid date version in plugin/VERSION: '{version}'. "
            "Expected YYYY.MM.DD.HHMMSS, the build time in Asia/Shanghai."
        )

    if LEGACY_VERSION_PATTERN.fullmatch(version):
        warn(
            f"plugin/VERSION is the legacy date-only form {version}; the next "
            "release replaces it with YYYY.MM.DD.HHMMSS"
        )

    return version


# The commit this script writes when it cuts a release. It lives on develop, so
# it is inside `main..develop` on the next run and has to be filtered out - by
# itself it would appear as a `chore` "change" in the next release section, and
# the release commit it replaces would drag its own released notes back in.
RELEASE_COMMIT_PATTERN = re.compile(r"^chore\(release\): \d{4}\.\d{2}\.\d{2}\.\d{6}$")


def get_commits(base, head):
    """Commits reachable from head but not from base.

    Merge commits are excluded: they carry no intent of their own, so a manual
    merge into develop would otherwise show up as an unparseable commit on every
    run.

    Release commits written by this script are excluded too. They sit on develop
    permanently, so without this they would be re-read on every later run.
    """
    raw = git_raw(
        "log",
        "--reverse",
        "--no-merges",
        "--format=%H%x1f%s%x1f%b%x1e",
        f"{base}..{head}",
    )

    commits = []

    for record in raw.split("\x1e"):
        record = record.strip("\n")

        if not record.strip():
            continue

        parts = record.split("\x1f")

        if len(parts) < 2:
            raise RuntimeError(
                f"Cannot parse git log record: {record[:120]!r}"
            )

        sha = parts[0].strip()
        subject = parts[1].strip()
        body = parts[2].strip() if len(parts) > 2 else ""

        if RELEASE_COMMIT_PATTERN.match(subject):
            continue

        commits.append((sha, subject, body))

    return commits


def parse_commit(subject, body):
    match = COMMIT_PATTERN.match(subject)

    if not match:
        return None

    commit_type, breaking_marker, description = match.groups()

    breaking = bool(breaking_marker) or bool(
        BREAKING_PATTERN.search(body)
    )

    return commit_type, description.strip(), breaking


def split_commits(commits):
    """Return (parsed, unparsed) as two lists of (sha, subject, parsed)."""
    parsed = []
    unparsed = []

    for sha, subject, body in commits:
        result = parse_commit(subject, body)

        if result is None:
            unparsed.append((sha, subject))
            continue

        parsed.append((sha, subject, body, result))

    return parsed, unparsed


def needs_release(commits):
    for _, subject, body in commits:
        parsed = parse_commit(subject, body)

        if not parsed:
            continue

        commit_type, _, breaking = parsed

        if commit_type in RELEASE_TYPES or breaking:
            return True

    return False


def generate_changelog(commits):
    groups = defaultdict(list)

    for _, subject, body in commits:
        parsed = parse_commit(subject, body)

        if not parsed:
            continue

        commit_type, description, breaking = parsed

        scope_match = SCOPE_PATTERN.match(subject)

        scope = (
            f"**{scope_match.group(1)}:** "
            if scope_match
            else ""
        )

        suffix = (
            " **(BREAKING CHANGE)**"
            if breaking
            else ""
        )

        groups[CATEGORIES[commit_type]].append(
            f"- {scope}{description}{suffix}"
        )

    sections = []

    for category in CATEGORY_ORDER:
        if groups[category]:
            sections.append(
                f"### {category}\n"
                + "\n".join(groups[category])
            )

    return "\n\n".join(sections)


def split_changelog(content):
    """Return (header, unreleased_body, older_sections).

    ``older_sections`` keeps every historical section byte for byte so a
    release can never rewrite or drop the past.
    """
    marker = "## [Unreleased]"

    if not content.lstrip().startswith("# Changelog"):
        raise RuntimeError("CHANGELOG.md must start with a '# Changelog' heading")

    if marker not in content:
        raise RuntimeError(
            "CHANGELOG.md must contain a '## [Unreleased]' heading"
        )

    header, remaining = content.split(marker, 1)

    next_section = re.search(r"(?m)^## \[", remaining)

    if next_section:
        unreleased = remaining[:next_section.start()].strip()
        older = remaining[next_section.start():].rstrip()
    else:
        unreleased = remaining.strip()
        older = ""

    return header.rstrip(), unreleased, older


def update_changelog(version, generated):
    """Archive [Unreleased] under ``version`` and leave a clean [Unreleased].

    develop is the version authority, so this always runs against develop's own
    copy of the file: the ``[Unreleased]`` body on disk is exactly the prose
    this release has to ship.

    ``generated`` (built from the commit subjects) overlaps with that body by
    design - both describe the same commits - so the two are merged and
    deduplicated rather than concatenated. Emitting both would list every
    change twice in one release section.
    """
    if not CHANGELOG_FILE.is_file():
        raise RuntimeError(f"Missing CHANGELOG file: {CHANGELOG_FILE}")

    content = CHANGELOG_FILE.read_text(encoding="utf-8")

    if re.search(rf"(?m)^## \[{re.escape(version)}\]", content):
        raise RuntimeError(
            f"CHANGELOG.md already has a section for {version}; "
            "refusing to publish the same version twice"
        )

    header, unreleased, older = split_changelog(content)

    release_content = merge_blocks(unreleased, generated)

    if not release_content:
        raise RuntimeError(
            f"Refusing to write an empty CHANGELOG section for {version}: "
            "neither [Unreleased] nor the parsed commits produced any entry"
        )

    result = (
        header
        + "\n\n## [Unreleased]\n\n"
        + f"## [{version}]\n"
        + release_content
        + "\n"
    )

    if older:
        result += "\n" + older + "\n"

    CHANGELOG_FILE.write_text(result, encoding="utf-8")

    return release_content


def merge_blocks(*sources):
    """Join ``###``-grouped prose, merging same-heading blocks and deduping.

    Order matters: hand-written notes first, then whatever the commits add that
    the notes did not already cover. Two ``### Added`` blocks become one, with
    duplicate bullets collapsed, so a release section never shows the same
    heading twice.
    """
    order = []
    groups = {}

    for source in sources:
        for block in split_blocks(source or ""):
            lines = [line for line in block.splitlines() if line.strip()]

            if not lines:
                continue

            heading = lines[0].strip()
            body = lines[1:]

            if heading not in groups:
                order.append(heading)
                groups[heading] = []

            for line in body:
                key = normalise_text(line)

                if key and key not in {normalise_text(x) for x in groups[heading]}:
                    groups[heading].append(line.rstrip())

    parts = []

    for heading in order:
        body = groups[heading]
        parts.append(heading if not body else heading + "\n" + "\n".join(body))

    return "\n\n".join(parts).strip()


def tags_matching(pattern):
    """Tag names on origin that match a ref glob, peeled entries removed."""
    raw = git_raw("ls-remote", "--tags", "origin", pattern)

    names = []

    for line in raw.splitlines():
        _, _, ref = line.partition("\t")
        ref = ref.strip()

        if not ref or ref.endswith("^{}"):
            continue

        names.append(ref.rsplit("/", 1)[-1])

    return names


def published_versions():
    """Every release version already tagged on origin, newest last.

    "At most one release a day" used to be the rule, and it was enforced by
    looking for a tag with the same date. Several releases per day are allowed
    now, so the date part identifies nothing: the set of tags is the record of
    what shipped, and a new build time is unique by construction. This list is
    therefore only used to prove monotonicity - and it has to be read from the
    tags rather than from plugin/VERSION, because main is no longer back-synced
    into develop: develop's VERSION stops advancing the moment the first
    release lands on main.

    Tags that are not exactly vYYYY.MM.DD[.HHMMSS] are ignored: an annotated
    tag's peeled ^{} entry is already filtered by tags_matching, and a
    hand-made v2026.12.06-hotfix is not a release.
    """
    versions = []

    for tag in tags_matching("refs/tags/v*"):
        version = tag[1:]

        if READABLE_VERSION_PATTERN.fullmatch(version):
            versions.append(version)

    return sorted(versions, key=version_key)


def tag_exists(tag):
    return bool(git(
        "ls-remote",
        "--exit-code",
        "--tags",
        "origin",
        f"refs/tags/{tag}",
        check=False,
    ))


def release_exists(tag):
    """True when a GitHub Release for the tag is already published.

    Advisory only: the tag check is what actually prevents a double release.
    Without a gh binary or a token the answer is "no" plus a warning, so a
    dry-run on a developer machine stays useful.
    """
    if not shutil.which("gh"):
        warn("gh CLI is unavailable; skipping the GitHub Release existence check")
        return False

    if not (os.environ.get("GH_TOKEN") or os.environ.get("GITHUB_TOKEN")):
        warn("GH_TOKEN is unset; skipping the GitHub Release existence check")
        return False

    result = subprocess.run(
        ["gh", "release", "view", tag],
        cwd=ROOT,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )

    return result.returncode == 0


def describe_commits(parsed, unparsed):
    lines = []

    for sha, subject, _, (commit_type, _, breaking) in parsed:
        flag = " [breaking]" if breaking else ""
        release = "release" if commit_type in RELEASE_TYPES or breaking else "no-release"
        lines.append(
            f"- {sha[:8]} {commit_type}{flag} ({release}) {subject}"
        )

    for sha, subject in unparsed:
        lines.append(
            f"- {sha[:8]} UNPARSED {subject}"
        )

    return lines


def report_unparsed(unparsed):
    """Loudly report commits that are not Conventional Commits.

    They are neither a release trigger nor silently dropped: the author has to
    fix the message, or accept that the change rides along with the next
    release-producing commit.
    """
    if not unparsed:
        return

    warn(
        f"{len(unparsed)} commit(s) are not Conventional Commits and cannot "
        "trigger a release:"
    )

    for sha, subject in unparsed:
        warn(f"  {sha[:8]} {subject}")


def plan_markdown(today, version, current_version, publishable, parsed, unparsed,
                  latest_tag):
    lines = [
        "## Release plan",
        "",
        f"- Today (Asia/Shanghai): `{today}`",
        f"- plugin/VERSION on develop: `{current_version}`",
        f"- Newest released tag: `{latest_tag or 'none'}`",
        f"- Release version if approved: `{version}`",
        f"- Pending commits: {len(parsed) + len(unparsed)}",
        f"- Decision: {'release' if publishable else 'sync only'}",
        "",
        "### Commits",
        "",
        *describe_commits(parsed, unparsed),
        "",
    ]

    if unparsed:
        lines.extend([
            "### Unparsed commits",
            "",
            "These do not follow Conventional Commits and are reported, "
            "not guessed at:",
            "",
            *[f"- `{sha[:8]}` {subject}" for sha, subject in unparsed],
            "",
        ])

    return "\n".join(lines)


def normalise_text(text):
    return "\n".join(line.rstrip() for line in text.splitlines()).strip()


def split_blocks(body):
    """Split an [Unreleased] body into ``###``-headed blocks, order kept."""
    blocks = []
    current = []

    for line in body.splitlines():
        if line.startswith("### ") and current:
            blocks.append("\n".join(current))
            current = [line]
        else:
            current.append(line)

    if current:
        blocks.append("\n".join(current))

    return [block for block in blocks if block.strip()]


def prepare(args):
    commits = get_commits(args.base, args.head)

    parsed, unparsed = split_commits(commits)

    report_unparsed(unparsed)

    if not commits:
        set_output(
            create_pr="false",
            dry_run=str(args.dry_run).lower(),
            reason=f"No pending commits in {args.base}..{args.head}.",
        )
        set_summary(
            f"## Release plan\n\nNo pending commits between `{args.base}` "
            f"and `{args.head}`. Nothing to do.\n"
        )
        return

    current_version = read_version()

    today = get_today()
    version = get_release_version()

    publishable = needs_release(commits)

    # develop owns the version, so VERSION and the tags advance together and
    # either one is a valid high-water mark. The tags are still checked because
    # they are what actually shipped: a tag can exist while VERSION was edited
    # by hand afterwards.
    released = published_versions()
    latest_tag = f"v{released[-1]}" if released else ""

    plan = plan_markdown(
        today,
        version,
        current_version,
        publishable,
        parsed,
        unparsed,
        latest_tag,
    )

    if publishable:
        # There is deliberately no "one release a day" cap: several releases may
        # ship on one day, each with its own build time.
        tag = f"v{version}"

        # The tag is the idempotency key, so it is checked first: republishing
        # the exact same instant is a "this already shipped", not a "too old".
        if tag_exists(tag):
            reason = f"Tag {tag} already exists; refusing to republish it."
            warn(reason)
            set_output(
                create_pr="false",
                dry_run=str(args.dry_run).lower(),
                reason=reason,
                plan=plan,
            )
            set_summary(f"## Release plan\n\n{reason}\n")
            return

        if release_exists(tag):
            reason = f"GitHub Release {tag} already exists; refusing to republish."
            warn(reason)
            set_output(
                create_pr="false",
                dry_run=str(args.dry_run).lower(),
                reason=reason,
                plan=plan,
            )
            set_summary(f"## Release plan\n\n{reason}\n")
            return

        # A VERSION dated in the future is not a release that has happened, it
        # is a hand edit that would make every run look "older than published"
        # forever. Fail instead of silently withholding releases day after day:
        # only a human can decide whether that value was a typo or an intent.
        if not released and version_key(current_version) > version_key(version):
            raise RuntimeError(
                f"plugin/VERSION is {current_version}, which is in the future "
                f"compared with this run's build time {version}. No release can "
                "ever be strictly newer than it. Correct the value on develop; "
                "it records the last build, it does not reserve a future one."
            )

        if released and version_key(version) <= version_key(released[-1]):
            reason = (
                f"Release postponed: the newest released tag is {latest_tag} "
                f"but this run would stamp {version}. A release must be "
                "strictly newer than everything already published."
            )
            warn(reason)
            set_output(
                create_pr="false",
                dry_run=str(args.dry_run).lower(),
                reason=reason,
                plan=plan,
            )
            set_summary(f"## Release plan\n\n{reason}\n")
            return

        release_content = generate_changelog(commits)

        branch = args.head_branch

        if args.dry_run:
            log(plan)
            log(f"dry-run: would commit the release on {branch}, push it, and "
                f"open a {branch} -> main PR")
            set_output(
                create_pr="false",
                dry_run="true",
                reason=f"Dry run: would publish {version}.",
                branch=branch,
                version=version,
                tag=tag,
                plan=plan,
            )
            set_summary(
                f"## Release plan\n\n{plan}\n\nDry run: no commit, no push, "
                "no PR, no tag, no Release was created.\n"
            )
            return

        # The release commit lands on develop itself, not on a side branch.
        # That is what keeps develop and main in step: the PR into main is a
        # plain full merge of develop, so after it lands both branches carry the
        # same VERSION, the same archived CHANGELOG section and the same .plg.
        # A side branch would leave develop permanently one release behind, and
        # its [Unreleased] would keep re-shipping notes that already went out.
        git("checkout", "-B", branch, args.head)
        git("reset", "--hard", "HEAD")

        VERSION_FILE.write_text(version + "\n", encoding="utf-8")

        update_changelog(version, release_content)

        git("add", "plugin/VERSION", "CHANGELOG.md")

        subprocess.run(
            [BASH, "plugin/make-plg.sh"],
            cwd=ROOT,
            check=True,
        )

        git("add", "plugin/template-studio.plg")

        if not git("status", "--porcelain"):
            raise RuntimeError(
                f"Release preparation for {version} produced no changes"
            )

        git("commit", "-m", f"chore(release): {version}")

        set_output(
            create_pr="true",
            dry_run="false",
            push="true",
            branch=branch,
            title=f"release: {version}",
            version=version,
            tag=tag,
            plan=plan,
            body=(
                f"Automated release for {version}.\n\n"
                f"- Committed on `develop`: `plugin/VERSION` "
                f"`{current_version}` -> `{version}` (newest tag "
                f"`{latest_tag or 'none'}`).\n"
                "- Archives the `[Unreleased]` CHANGELOG section under the new "
                "version and leaves a fresh empty `[Unreleased]`.\n"
                "- Regenerates `plugin/template-studio.plg`, whose `<CHANGES>` "
                "block is read from that CHANGELOG section.\n"
                "- This PR is a **full merge of `develop`**: every file comes "
                "from develop, including `plugin/VERSION`. Nothing is excluded, "
                "so `main` and `develop` stay identical.\n"
                f"- After merge, `v{version}` and the GitHub Release are "
                "created on main.\n\n"
                "Required CI checks must pass before the merge."
            ),
        )

        log(plan)
        log(f"prepared {branch} for {version}")
        set_summary(
            f"## Release plan\n\n{plan}\n\nPrepared `{branch}` for `{version}`.\n"
        )
        return

    # Non-release commits: carry develop's code into main without publishing.
    # Nothing is written, so the PR goes straight from develop to main - there
    # is no commit to carry and therefore no side branch to maintain. Using a
    # throwaway branch here would only mean force-pushing a branch that is a
    # byte-for-byte copy of develop.
    branch = args.head_branch

    if args.dry_run:
        log(plan)
        log(f"dry-run: would open a {branch} -> main sync PR (no release)")
        set_output(
            create_pr="false",
            dry_run="true",
            reason="Dry run: docs/build/ci only, would open a plain sync PR.",
            branch=branch,
            version=current_version,
            plan=plan,
        )
        set_summary(
            f"## Release plan\n\n{plan}\n\nDry run: a plain sync PR would be "
            f"opened from `{branch}` into main. No release is published.\n"
        )
        return

    set_output(
        create_pr="true",
        dry_run="false",
        push="false",
        branch=branch,
        title=f"chore: sync develop into main ({today})",
        version=current_version,
        plan=plan,
        body=(
            f"Daily synchronisation of non-release changes ({today}).\n\n"
            "No release-producing Conventional Commit was found, so nothing is "
            "published: no tag, no GitHub Release.\n\n"
            f"`plugin/VERSION` stays `{current_version}`; `CHANGELOG.md` and "
            "`plugin/template-studio.plg` are unchanged.\n\n"
            "This PR merges `develop` into `main` as it stands.\n\n"
            "Required CI checks must pass before the merge."
        ),
    )

    log(plan)
    log(f"prepared sync branch {branch}; no release")
    set_summary(
        f"## Release plan\n\n{plan}\n\nPrepared `{branch}` as a plain sync PR. "
        "No release is published.\n"
    )


def extract_section(content, version):
    """Body of the ``## [version]`` section, matched the way make-plg.sh does.

    The heading must *start* with ``## [version]``; trailing prose such as
    ``## [2026.12.05] — Phase 1 service layer`` is allowed. Requiring an exact
    heading used to disagree with make-plg.sh, so a section could pass
    ``verify`` (which only inspects the generated .plg) and then fail here while
    Release notes were being extracted.

    Two sections for one version are an error, not a silent first-match: they
    make the notes ambiguous and mean a release was archived twice.
    """
    marker = f"## [{version}]"

    sections = []
    collected = []
    inside = False

    for line in content.splitlines():
        if line.startswith("## ["):
            if inside:
                sections.append("\n".join(collected).strip())
                collected = []
                inside = False

            if line.startswith(marker):
                inside = True
            continue

        if inside:
            collected.append(line)

    if inside:
        sections.append("\n".join(collected).strip())

    if len(sections) > 1:
        raise RuntimeError(
            f"CHANGELOG.md has {len(sections)} sections headed '{marker}'; "
            "release notes would be ambiguous. Keep exactly one."
        )

    return sections[0] if sections else ""


def release_notes(args):
    # Historical sections may still be date-only, so notes accept both forms;
    # the tag is built from plugin/VERSION, not from this argument.
    if not READABLE_VERSION_PATTERN.fullmatch(args.version):
        raise RuntimeError(
            f"Invalid release version '{args.version}': "
            "expected YYYY.MM.DD.HHMMSS"
        )

    content = CHANGELOG_FILE.read_text(encoding="utf-8")

    section = extract_section(content, args.version)

    if not section:
        raise RuntimeError(
            f"Missing or empty CHANGELOG section for {args.version}; "
            "refusing to publish a Release with no notes"
        )

    output = (
        f"# Template Studio {args.version}\n\n"
        f"{section}\n\n"
        f"Install: `plugin/template-studio.plg` from this tag.\n"
    )

    Path(args.output).write_text(output, encoding="utf-8")

    log(f"wrote release notes for {args.version} to {args.output}")


def verify(args):
    """Prove that the committed .plg belongs to exactly this release.

    Runs before the tag is created: a stale or empty <CHANGES> block must fail
    while it is still recoverable, not after a tag exists on main.
    """
    version = args.version

    if not VERSION_PATTERN.fullmatch(version):
        raise RuntimeError(
            f"Invalid release version '{version}': expected YYYY.MM.DD.HHMMSS, "
            "the Shanghai build time"
        )

    current_version = read_version()

    if current_version != version:
        raise RuntimeError(
            f"plugin/VERSION is {current_version} but the release is {version}"
        )

    plg_file = ROOT / "plugin/template-studio.plg"

    if not plg_file.is_file():
        raise RuntimeError(f"Missing .plg: {plg_file}")

    document = xml.dom.minidom.parse(str(plg_file))

    plugin = document.getElementsByTagName("PLUGIN")[0]
    declared = plugin.getAttribute("version")

    if declared != version:
        raise RuntimeError(
            f"plugin/template-studio.plg declares version {declared}, "
            f"but plugin/VERSION is {version}. Rebuild the .plg."
        )

    changes_nodes = plugin.getElementsByTagName("CHANGES")

    if not changes_nodes:
        raise RuntimeError("plugin/template-studio.plg has no <CHANGES> block")

    text = "".join(
        node.data
        for node in changes_nodes[0].childNodes
        if node.nodeType in (node.TEXT_NODE, node.CDATA_SECTION_NODE)
    ).strip()

    if not text:
        raise RuntimeError("plugin/template-studio.plg has an empty <CHANGES> block")

    first_line = text.splitlines()[0].strip()

    if first_line != f"### {version}":
        raise RuntimeError(
            f"<CHANGES> starts with '{first_line}', expected '### {version}'"
        )

    if re.search(r"(?m)^## \[", text):
        raise RuntimeError(
            "<CHANGES> contains a CHANGELOG section heading; the extraction "
            "grabbed more than the released section"
        )

    if "Unreleased" in text:
        # A section heading cannot reach here (the extraction stops at the next
        # one), so this is prose that happens to mention the word. Reported,
        # not failed - refusing it would ban a legitimate sentence.
        warn(
            "<CHANGES> mentions the unreleased section; confirm that is prose "
            "and not leaked content"
        )

    log(f"verified: .plg {version}, <CHANGES> carries {len(text)} chars")


def main():
    parser = argparse.ArgumentParser(
        description="Date-based release automation for Unraid Template Studio"
    )

    subparsers = parser.add_subparsers(
        dest="command",
        required=True,
    )

    prepare_parser = subparsers.add_parser(
        "prepare",
        help="plan or prepare the release/sync branch",
    )

    prepare_parser.add_argument("--base", required=True)
    prepare_parser.add_argument("--head", required=True)

    prepare_parser.add_argument(
        "--head-branch",
        default="develop",
        help="branch name for --head, used as the PR source (default: develop)",
    )

    prepare_parser.add_argument(
        "--dry-run",
        action="store_true",
        help="analyse and report only; write nothing, commit nothing",
    )

    prepare_parser.set_defaults(function=prepare)

    notes_parser = subparsers.add_parser(
        "notes",
        help="write GitHub Release notes for one version",
    )

    notes_parser.add_argument("--version", required=True)
    notes_parser.add_argument("--output", required=True)

    notes_parser.set_defaults(function=release_notes)

    verify_parser = subparsers.add_parser(
        "verify",
        help="check that the committed .plg matches one exact version",
    )

    verify_parser.add_argument("--version", required=True)

    verify_parser.set_defaults(function=verify)

    args = parser.parse_args()

    try:
        args.function(args)
    except Exception as exc:
        print(f"::error::{exc}", file=sys.stderr, flush=True)
        sys.exit(1)


if __name__ == "__main__":
    main()
