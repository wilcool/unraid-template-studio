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
one commit on top of develop that stamps plugin/VERSION, prepends a new
CHANGELOG section built from the pending Conventional Commits, and rebuilds
the .plg; the pull request into main is then a plain merge of that branch -
no file is excluded, skipped or resolved by side. Because develop's VERSION
advances with every release, develop never drifts behind main and no
main -> develop back-sync is needed.

There is no `## [Unreleased]` staging section in CHANGELOG.md: the release
notes are generated from the pending commits on develop itself, so a release
is only a new `## [YYYY.MM.DD.HHMMSS]` block at the top of the version list.

Conventional Commits:
  feat, fix, perf, refactor, revert      -> release
  docs, test, build, ci, chore, style    -> no release on their own
  "!" after the type, or a BREAKING CHANGE: / BREAKING-CHANGE: footer -> release

Commands:
  prepare --base origin/main --head origin/develop [--dry-run]
      Decide whether today's state of develop is a release, a plain sync, or
      nothing to do. On a release it branches from develop, writes
      plugin/VERSION, prepends a new `## [version]` CHANGELOG section built
      from the pending commits, regenerates the .plg and commits all three as
      one release commit on an automation/release branch. Everything is
      reported through GITHUB_OUTPUT; the workflow owns pushing.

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
    """Return (header, older_sections).

    No `## [Unreleased]` marker is required or preserved: the release notes
    are generated from the pending commits, not from a hand-maintained
    staging section. ``older_sections`` keeps every historical section byte
    for byte so a release can never rewrite or drop the past.
    """
    if not content.lstrip().startswith("# Changelog"):
        raise RuntimeError("CHANGELOG.md must start with a '# Changelog' heading")

    first_section = re.search(r"(?m)^## \[", content)

    if first_section:
        header = content[: first_section.start()].rstrip()
        older = content[first_section.start():].rstrip()
    else:
        header = content.rstrip()
        older = ""

    return header, older


def update_changelog(version, generated):
    """Insert a new `## [version]` section at the top of the version list.

    The release body is whatever the pending commits produced
    (`generated`); there is no staging section to merge. The header is the
    block from `# Changelog` down to the first `## [...]` heading, and the
    new section is inserted between them.
    """
    if not CHANGELOG_FILE.is_file():
        raise RuntimeError(f"Missing CHANGELOG file: {CHANGELOG_FILE}")

    content = CHANGELOG_FILE.read_text(encoding="utf-8")

    if re.search(rf"(?m)^## \[{re.escape(version)}\]", content):
        raise RuntimeError(
            f"CHANGELOG.md already has a section for {version}; "
            "refusing to publish the same version twice"
        )

    header, older = split_changelog(content)

    release_content = generated

    if not release_content:
        raise RuntimeError(
            f"Refusing to write an empty CHANGELOG section for {version}: "
            "the pending commits did not produce any entry"
        )

    result = (
        header
        + "\n\n"
        + f"## [{version}]\n"
        + release_content
        + "\n"
    )

    if older:
        result += "\n" + older + "\n"

    CHANGELOG_FILE.write_text(result, encoding="utf-8")

    return release_content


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
                  latest_tag, prepared=False):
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
    ]

    if prepared:
        lines.extend([
            "`develop` already carries a prepared release "
            f"(`plugin/VERSION`, a `## [{version}]` CHANGELOG section and a "
            "`.plg` declaring it), so that version is published as it stands "
            "instead of stamping a new build time.",
            "",
        ])

    lines.extend([
        "### Commits",
        "",
        *describe_commits(parsed, unparsed),
        "",
    ])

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


def prepared_release_version(current_version, released):
    """The version develop already prepared and main has not published yet.

    `develop` owns the version, so a human may have stamped a build time by
    hand together with a hand-written CHANGELOG section and a rebuilt `.plg`.
    That is a finished release waiting to be merged, and minting a new build
    time on top of it would orphan the prose that was written for it.

    The test is deliberately the same one `verify` applies: the exact
    `## [version]` section must exist and be non-empty, and the committed
    `.plg` must declare that version with a `<CHANGES>` block starting at
    `### version`. A version at or below the newest tag is never "prepared" -
    it already shipped.
    """
    if not VERSION_PATTERN.fullmatch(current_version):
        return None

    if released and version_key(current_version) <= version_key(released[-1]):
        return None

    if not CHANGELOG_FILE.is_file():
        return None

    try:
        section = extract_section(
            CHANGELOG_FILE.read_text(encoding="utf-8"), current_version
        )
    except RuntimeError:
        # Two sections for one version: ambiguous, let the normal path decide.
        return None

    if not section:
        return None

    plg_file = ROOT / "plugin/template-studio.plg"

    if not plg_file.is_file():
        return None

    try:
        document = xml.dom.minidom.parse(str(plg_file))
    except Exception:
        return None

    plugins = document.getElementsByTagName("PLUGIN")

    if not plugins or plugins[0].getAttribute("version") != current_version:
        return None

    changes_nodes = plugins[0].getElementsByTagName("CHANGES")

    if not changes_nodes:
        return None

    text = "".join(
        node.data
        for node in changes_nodes[0].childNodes
        if node.nodeType in (node.TEXT_NODE, node.CDATA_SECTION_NODE)
    ).strip()

    if not text or text.splitlines()[0].strip() != f"### {current_version}":
        return None

    return current_version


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

    # A version develop prepared by hand - stamped VERSION, written section,
    # rebuilt .plg - is a finished release waiting for main, not something to
    # re-stamp. Reusing it keeps the prose that was written for it.
    prepared = prepared_release_version(current_version, released) if publishable else None

    if prepared:
        version = prepared

    plan = plan_markdown(
        today,
        version,
        current_version,
        publishable,
        parsed,
        unparsed,
        latest_tag,
        prepared=bool(prepared),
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
            if prepared:
                log(f"dry-run: would open a {branch} -> main PR publishing the "
                    f"prepared version {version}, with no new commit")
            else:
                log(f"dry-run: would commit the release on {branch}, push it, "
                    f"and open a {branch} -> main PR")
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

        # develop already prepared this release: nothing to stamp, nothing to
        # archive. The PR is just develop -> main, exactly like a sync PR, and
        # publish-release.yml picks the version up from the merge.
        if prepared:
            set_output(
                create_pr="true",
                dry_run="false",
                push="false",
                branch=branch,
                title=f"release: {version}",
                version=version,
                tag=tag,
                plan=plan,
                body=(
                    f"Release {version}, prepared on `develop` and not yet "
                    "published.\n\n"
                    f"- `plugin/VERSION`, the `## [{version}]` CHANGELOG "
                    "section and `plugin/template-studio.plg` already agree, "
                    f"and `{version}` is newer than the newest tag "
                    f"(`{latest_tag or 'none'}`).\n"
                    "- No new commit is created: re-stamping a build time here "
                    "would orphan the notes written for this version.\n"
                    "- This PR is a **full merge of `develop`**.\n"
                    f"- After merge, `v{version}` and the GitHub Release are "
                    "created on main.\n\n"
                    "Required CI checks must pass before the merge."
                ),
            )
            log(plan)
            log(f"prepared release PR for the already-stamped {version}")
            set_summary(
                f"## Release plan\n\n{plan}\n\n`develop` already carries "
                f"`{version}`; a plain `{branch}` -> main PR was prepared.\n"
            )
            return

        # The release commit lands on develop itself, not on a side branch.
        # That is what keeps develop and main in step: the PR into main is a
        # plain full merge of develop, so after it lands both branches carry the
        # same VERSION, the same new CHANGELOG section and the same .plg.
        # A side branch would leave develop permanently one release behind, and
        # its notes would keep re-shipping prose that already went out.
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
                "- Prepend a `## [version]` CHANGELOG section built from the "
                "pending commits, so no hand-maintained staging section is "
                "required.\n"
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
            "No release-producing Conventional Commit was found, so this run "
            "publishes nothing by itself: no version bump, no tag, no GitHub "
            "Release.\n\n"
            f"`plugin/VERSION` stays `{current_version}`. `main` publishes only "
            "if that value moved forward in this merge - which can happen when "
            "develop already carried a hand-stamped version.\n\n"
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
