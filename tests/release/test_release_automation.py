#!/usr/bin/env python3

"""
Tests for the date-based release automation.

Three groups:
  - Commit parsing and grouping (feat/fix/perf/refactor/revert, "!", the
    BREAKING CHANGE footer, non-conventional commits).
  - plugin/make-plg.sh: the <CHANGES> block must equal the CHANGELOG section of
    the current version, nothing else, and the .plg must stay well-formed XML.
  - date_release.py prepare: release vs sync vs postponed vs dry-run, always
    against a throwaway git repository with a bare origin, never the real one.

No tag, Release or merge is ever created against the real repository.
"""

import os
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
import xml.dom.minidom
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / ".github/scripts/date_release.py"
MAKE_PLG = ROOT / "plugin/make-plg.sh"
WORKFLOWS = ROOT / ".github/workflows"

sys.path.insert(0, str(ROOT / ".github/scripts"))

import date_release  # noqa: E402


# The clock is pinned for every prepare() call, so a release version is a known
# value instead of "whatever second the test started in".
RELEASE_NOW = "2026-12-06T14:30:00"
RELEASE_VERSION = "2026.12.06.143000"
RELEASE_DAY = "2026.12.06"

# The sandbox starts one released build behind, so a release is possible.
BASE_VERSION = "2020.01.01.000000"
OLD_VERSION = "2019.12.31.000000"


def resolve_bash():
    """Find a bash that can actually run in the checkout.

    On Windows "bash" on PATH is usually the WSL shim, which fails with
    "Access is denied" on a Windows path. date_release.py honours BASH=, so the
    tests hand it the real one.
    """
    candidates = [
        os.environ.get("BASH"),
        os.environ.get("SHELL"),
        shutil.which("bash"),
        r"C:\Program Files\Git\bin\bash.exe",
        r"C:\Program Files\Git\usr\bin\bash.exe",
    ]

    tried = []

    for candidate in candidates:
        if not candidate:
            continue

        path = candidate if Path(candidate).is_file() else shutil.which(candidate)

        if not path or path in tried:
            continue

        tried.append(path)

        try:
            probe = subprocess.run(
                [path, "-c", "echo ok"],
                text=True,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                timeout=30,
            )
        except OSError:
            continue

        if probe.returncode == 0 and probe.stdout.strip() == "ok":
            return path

    raise RuntimeError(
        "No working bash found; set BASH=/path/to/bash. Tried: "
        + ", ".join(tried)
    )


BASH = resolve_bash()


def run(cmd, cwd, env=None, check=True):
    environment = os.environ.copy()

    for key in ("GITHUB_OUTPUT", "GITHUB_STEP_SUMMARY", "GH_TOKEN", "GITHUB_TOKEN"):
        environment.pop(key, None)

    environment["BASH"] = BASH
    environment.update(env or {})

    result = subprocess.run(
        [str(part) for part in cmd],
        cwd=str(cwd),
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        env=environment,
    )

    if check and result.returncode != 0:
        raise AssertionError(
            f"{' '.join(str(part) for part in cmd)} failed "
            f"({result.returncode})\nstdout:\n{result.stdout}\n"
            f"stderr:\n{result.stderr}"
        )

    return result


def parse_output_file(path):
    """Read GITHUB_OUTPUT (plain and block forms) into a dict."""
    values = {}
    lines = Path(path).read_text(encoding="utf-8").splitlines()
    index = 0

    while index < len(lines):
        line = lines[index]
        index += 1

        if not line.strip():
            continue

        if "<<" in line:
            key, delimiter = line.split("<<", 1)
            block = []

            while index < len(lines) and lines[index] != delimiter:
                block.append(lines[index])
                index += 1

            index += 1
            values[key] = "\n".join(block)
        elif "=" in line:
            key, value = line.split("=", 1)
            values[key] = value

    return values


DEFAULT_CHANGELOG = """# Changelog

All notable changes are documented here. Versions are the build time,
`YYYY.MM.DD.HHMMSS`.

## [2020.01.01.000000]

### Added
- Baseline feature for the released version.

## [2019.12.31.000000]

### Fixed
- Older fix that belongs to the previous release.
"""

DEFAULT_FILES = {
    "TemplateStudio.page": 'Menu="TemplateStudio"\n',
    "src/Domain/Example.php": "<?php\nclass Example {}\n",
}


class Sandbox:
    """A throwaway repository that mirrors the layout the automation needs."""

    def __init__(self, base, version=BASE_VERSION, changelog=None, files=None,
                 now=RELEASE_NOW):
        self.base = Path(base)
        self.root = self.base / "work"
        self.origin = self.base / "origin.git"
        self.version = version
        self.now = now
        self.changelog = DEFAULT_CHANGELOG if changelog is None else changelog
        self.files = DEFAULT_FILES if files is None else files
        self.output = self.base / "github_output"
        self.output.write_text("", encoding="utf-8")

    # -- construction -----------------------------------------------------

    def create(self):
        source = (
            self.root
            / "plugin/source/usr/local/emhttp/plugins/template-studio"
        )
        source.mkdir(parents=True, exist_ok=True)

        for name, content in self.files.items():
            target = source / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text(content, encoding="utf-8")

        (self.root / "plugin/VERSION").write_text(
            self.version + "\n", encoding="utf-8"
        )
        (self.root / "CHANGELOG.md").write_text(self.changelog, encoding="utf-8")
        (self.root / "README.md").write_text("# sandbox\n", encoding="utf-8")

        shutil.copy2(MAKE_PLG, self.root / "plugin/make-plg.sh")

        run(["git", "init", "-b", "main"], self.root)
        self.git("config", "user.name", "Sandbox Tester")
        self.git("config", "user.email", "sandbox@example.invalid")
        # Keep the tree byte-identical on Windows checkouts.
        self.git("config", "core.autocrlf", "false")
        self.git("config", "core.safecrlf", "false")

        run(["git", "init", "--bare", str(self.origin)], self.base)

        self.git("add", "-A")
        self.git("commit", "-m", "chore: initial import")
        self.git("remote", "add", "origin", str(self.origin))
        self.git("push", "-u", "origin", "main")
        self.git("checkout", "-b", "develop")
        self.git("push", "-u", "origin", "develop")

        return self

    def git(self, *args, check=True, env=None):
        return run(["git", *args], self.root, check=check, env=env).stdout

    # -- helpers ----------------------------------------------------------

    def write(self, relative, content):
        target = self.root / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(content, encoding="utf-8")

    def commit(self, subject, body="", files=None, push=True):
        files = files or {"notes.txt": subject + "\n"}

        for name, content in files.items():
            self.write(name, content)

        self.git("add", "-A")
        message = subject if not body else f"{subject}\n\n{body}"
        self.git("commit", "-m", message)

        if push:
            self.git("push", "origin", "develop")

    def make_plg(self, version=None):
        env = {}

        if version:
            env["VERSION"] = version

        return run([BASH, "plugin/make-plg.sh"], self.root, env=env, check=False)

    def prepare(self, *extra, output=None):
        env = {
            "TS_REPO_ROOT": str(self.root),
            "GITHUB_OUTPUT": str(output or self.output),
            "TS_RELEASE_NOW": self.now,
        }

        result = run(
            [
                sys.executable,
                str(SCRIPT),
                "prepare",
                "--base",
                "origin/main",
                "--head",
                "origin/develop",
                *extra,
            ],
            self.root,
            env=env,
            check=False,
        )

        return result, parse_output_file(output or self.output)

    def plg_changes(self):
        document = xml.dom.minidom.parse(
            str(self.root / "plugin/template-studio.plg")
        )
        plugin = document.getElementsByTagName("PLUGIN")[0]

        text = "".join(
            node.data
            for node in plugin.getElementsByTagName("CHANGES")[0].childNodes
            if node.nodeType in (node.TEXT_NODE, node.CDATA_SECTION_NODE)
        )

        return plugin.getAttribute("version"), text.strip()

    def branches(self):
        raw = self.git("branch", "--list", "--format=%(refname:short)")
        return [line.strip() for line in raw.splitlines() if line.strip()]

    def version_on_disk(self):
        return (self.root / "plugin/VERSION").read_text(encoding="utf-8").strip()

    def changelog_on_disk(self):
        return (self.root / "CHANGELOG.md").read_text(encoding="utf-8")


class SandboxTestCase(unittest.TestCase):
    version = BASE_VERSION
    changelog = None
    files = None

    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self._tmp.cleanup)
        self.sandbox = Sandbox(
            self._tmp.name,
            version=self.version,
            changelog=self.changelog,
            files=self.files,
        ).create()


class CommitParsingTests(unittest.TestCase):
    def test_plain_types(self):
        for commit_type in ("feat", "fix", "perf", "refactor", "revert"):
            with self.subTest(commit_type=commit_type):
                parsed = date_release.parse_commit(f"{commit_type}: do a thing", "")
                self.assertEqual(parsed, (commit_type, "do a thing", False))

    def test_scope_and_bang(self):
        parsed = date_release.parse_commit("feat(api)!: break the contract", "")
        self.assertEqual(parsed, ("feat", "break the contract", True))

    def test_breaking_change_footer(self):
        body = "Some text.\n\nBREAKING CHANGE: the API changed."
        parsed = date_release.parse_commit("fix: tidy up", body)
        self.assertTrue(parsed[2])

    def test_breaking_change_hyphen_footer(self):
        body = "BREAKING-CHANGE: the API changed."
        parsed = date_release.parse_commit("chore: tidy up", body)
        self.assertTrue(parsed[2])

    def test_non_conventional_is_not_guessed(self):
        for subject in (
            "UI polish: theme-correct buttons",
            "Update readme",
            "feat without colon",
            "wip",
        ):
            with self.subTest(subject=subject):
                self.assertIsNone(date_release.parse_commit(subject, ""))

    def test_release_types(self):
        cases = {
            "feat: a": True,
            "fix: a": True,
            "perf: a": True,
            "refactor: a": True,
            "revert: a": True,
            "docs: a": False,
            "test: a": False,
            "build: a": False,
            "ci: a": False,
            "chore: a": False,
            "style: a": False,
            "docs!: a": True,
            "chore: a\n\nBREAKING CHANGE: x": True,
        }

        for message, expected in cases.items():
            with self.subTest(message=message):
                subject, _, body = message.partition("\n\n")
                commits = [("deadbeef", subject, body)]
                self.assertEqual(
                    date_release.needs_release(commits),
                    expected,
                    message,
                )

    def test_mixed_batch_releases_once(self):
        commits = [
            ("a", "docs: explain", ""),
            ("b", "feat: add", ""),
            ("c", "ci: tweak", ""),
        ]
        self.assertTrue(date_release.needs_release(commits))

    def test_changelog_categories_and_order(self):
        commits = [
            ("a", "feat(core): add a thing", ""),
            ("b", "fix: repair a thing", ""),
            ("c", "perf: speed up a thing", ""),
            ("d", "refactor: reshape a thing", ""),
            ("e", "docs: describe a thing", ""),
        ]

        rendered = date_release.generate_changelog(commits)

        self.assertIn("### Added", rendered)
        self.assertIn("- **core:** add a thing", rendered)
        self.assertIn("### Fixed", rendered)
        self.assertIn("### Performance", rendered)
        self.assertIn("### Changed", rendered)
        self.assertIn("### Documentation", rendered)

        order = re.findall(r"^### (\w+)", rendered, re.MULTILINE)
        self.assertEqual(
            order,
            ["Added", "Changed", "Fixed", "Performance", "Documentation"],
        )

    def test_breaking_commit_is_flagged(self):
        commits = [("a", "feat!: new contract", "")]
        self.assertIn("(BREAKING CHANGE)", date_release.generate_changelog(commits))


class VersionPolicyTests(unittest.TestCase):
    """Versions are the build time, and ordering must follow it numerically."""

    def test_patterns(self):
        self.assertTrue(
            date_release.VERSION_PATTERN.fullmatch("2026.12.06.143000")
        )
        self.assertFalse(date_release.VERSION_PATTERN.fullmatch("2026.12.06"))
        self.assertFalse(
            date_release.VERSION_PATTERN.fullmatch("2026.12.06.14300")
        )
        self.assertFalse(
            date_release.VERSION_PATTERN.fullmatch("2026.12.06.1430000")
        )

    def test_time_participates_in_the_order(self):
        self.assertLess(
            date_release.version_key("2026.12.06.090000"),
            date_release.version_key("2026.12.06.100000"),
        )

    def test_legacy_date_is_padded_with_midnight(self):
        self.assertEqual(
            date_release.version_key("2026.12.06"),
            date_release.version_key("2026.12.06.000000"),
        )
        self.assertGreater(
            date_release.version_key("2026.12.07"),
            date_release.version_key("2026.12.06.235959"),
        )

    def test_release_version_is_the_shanghai_build_time(self):
        os.environ["TS_RELEASE_NOW"] = "2026-12-06T23:59:59"
        self.addCleanup(os.environ.pop, "TS_RELEASE_NOW", None)

        self.assertEqual(
            date_release.get_release_version(), "2026.12.06.235959"
        )
        self.assertEqual(date_release.get_today(), "2026.12.06")


class MakePlgTests(SandboxTestCase):
    def test_changes_come_from_the_current_version_only(self):
        result = self.sandbox.make_plg()
        self.assertEqual(result.returncode, 0, result.stderr)

        version, changes = self.sandbox.plg_changes()

        self.assertEqual(version, BASE_VERSION)
        self.assertIn("Baseline feature for the released version", changes)
        self.assertNotIn("Older fix", changes)
        self.assertTrue(changes.startswith(f"### {BASE_VERSION}"))

    def test_heading_with_trailing_prose_is_matched(self):
        self.sandbox.write(
            "CHANGELOG.md",
            f"# Changelog\n\n## [{BASE_VERSION}] - Phase 1\n\n"
            "### Added\n- Feature behind a decorated heading.\n\n"
            f"## [{OLD_VERSION}]\n\n### Fixed\n- Old fix.\n",
        )

        result = self.sandbox.make_plg()
        self.assertEqual(result.returncode, 0, result.stderr)

        _, changes = self.sandbox.plg_changes()
        self.assertIn("Feature behind a decorated heading", changes)
        self.assertNotIn("Old fix", changes)

    def test_one_second_off_does_not_match(self):
        """The target carries its closing bracket, so a near-miss cannot win."""

        self.sandbox.write(
            "CHANGELOG.md",
            "# Changelog\n\n## [2020.01.01.000001]\n\n"
            "### Added\n- Wrong version.\n\n"
            f"## [{BASE_VERSION}]\n\n### Added\n- Right version.\n",
        )

        result = self.sandbox.make_plg()
        self.assertEqual(result.returncode, 0, result.stderr)

        _, changes = self.sandbox.plg_changes()
        self.assertIn("Right version", changes)
        self.assertNotIn("Wrong version", changes)

    def test_missing_changelog_fails(self):
        (self.sandbox.root / "CHANGELOG.md").unlink()

        result = self.sandbox.make_plg()

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("CHANGELOG.md not found", result.stderr)

    def test_missing_section_fails_for_a_release_build(self):
        # VERSION untouched: this is what the release workflow builds, so the
        # section must exist. There is no staging section to fall back to.
        self.sandbox.write("plugin/VERSION", "2026.09.09.101010\n")

        result = self.sandbox.make_plg()

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("has no '## [2026.09.09.101010]' section", result.stderr)

    def test_missing_section_leaves_previous_plg_untouched(self):
        self.assertEqual(self.sandbox.make_plg().returncode, 0)

        plg = self.sandbox.root / "plugin/template-studio.plg"
        before = plg.read_bytes()

        self.sandbox.write("plugin/VERSION", "2026.09.09.101010\n")

        result = self.sandbox.make_plg()

        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(plg.read_bytes(), before)

    def test_empty_section_fails(self):
        self.sandbox.write(
            "CHANGELOG.md",
            f"# Changelog\n\n## [{BASE_VERSION}]\n\n"
            f"## [{OLD_VERSION}]\n\n### Fixed\n- Old fix.\n",
        )

        result = self.sandbox.make_plg()

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("is empty", result.stderr)

    def test_local_build_without_a_section_fails(self):
        """VERSION= override is still a build; a missing section is an error."""

        result = self.sandbox.make_plg(version="2026.12.06.150000")

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("has no '## [2026.12.06.150000]' section", result.stderr)

    def test_local_build_with_its_own_section_builds(self):
        result = self.sandbox.make_plg(version=BASE_VERSION)

        self.assertEqual(result.returncode, 0, result.stderr)

        _, changes = self.sandbox.plg_changes()
        self.assertIn("Baseline feature", changes)
        self.assertNotIn("Older fix", changes)

    def test_xml_metacharacters_are_escaped(self):
        self.sandbox.write(
            "CHANGELOG.md",
            f"# Changelog\n\n## [{BASE_VERSION}]\n\n"
            "### Changed\n"
            "- The `<FILE Name=\"x\">` block and the `&version;` entity.\n"
            "- **Bold** and a bare & ampersand.\n\n"
            f"## [{OLD_VERSION}]\n\n### Fixed\n- Old fix.\n",
        )

        result = self.sandbox.make_plg()
        self.assertEqual(result.returncode, 0, result.stderr)

        _, changes = self.sandbox.plg_changes()

        # Escaped in the file, decoded when parsed as XML.
        self.assertIn('<FILE Name="x">', changes)
        self.assertIn("&version;", changes)
        self.assertIn("a bare & ampersand", changes)
        self.assertNotIn("**", changes)
        self.assertNotIn("### Changed", changes)

    def test_generated_plg_is_well_formed(self):
        self.assertEqual(self.sandbox.make_plg().returncode, 0)

        plg = self.sandbox.root / "plugin/template-studio.plg"
        document = xml.dom.minidom.parse(str(plg))
        plugin = document.getElementsByTagName("PLUGIN")[0]

        self.assertEqual(plugin.getAttribute("version"), BASE_VERSION)
        self.assertTrue(plugin.getAttribute("min"))
        self.assertGreater(
            len(plugin.getElementsByTagName("FILE")),
            0,
        )

    def test_semver_is_rejected(self):
        result = self.sandbox.make_plg(version="1.2.3")

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("must look like YYYY.MM.DD.HHMMSS", result.stderr)

    def test_legacy_date_only_version_still_builds_with_a_warning(self):
        self.sandbox.write(
            "CHANGELOG.md",
            "# Changelog\n\n## [2020.01.01]\n\n"
            "### Added\n- Baseline feature.\n",
        )
        self.sandbox.write("plugin/VERSION", "2020.01.01\n")

        result = self.sandbox.make_plg()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("carries no build time", result.stderr)

        # Date-only still finds its exact section (here via the legacy value).
        _, changes = self.sandbox.plg_changes()
        self.assertIn("Baseline feature", changes)


class PrepareTests(SandboxTestCase):
    def test_no_pending_commits(self):
        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "false")
        self.assertIn("No pending commits", output["reason"])

    def test_docs_only_opens_a_sync_pr_without_touching_the_version(self):
        self.sandbox.commit("docs: explain the plugin")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "true")
        self.assertEqual(output["branch"], "develop")
        self.assertEqual(self.sandbox.version_on_disk(), BASE_VERSION)
        self.assertNotIn(
            f"## [{RELEASE_VERSION}]", self.sandbox.changelog_on_disk()
        )
        self.assertIn(
            "docs",
            " ".join(
                line for line in result.stdout.splitlines()
            ),
        )

    def test_a_second_release_does_not_reread_the_first_release_commit(self):
        """The release commit lives on develop, so it is inside main..develop.

        Without filtering it, the next release would list "chore(release): ..."
        as a Maintenance change and drag the previous section's notes back in.
        """

        self.sandbox.commit("feat: first feature")

        first, _ = self.sandbox.prepare()
        self.assertEqual(first.returncode, 0, first.stderr)

        # The workflow pushes develop and merges it; simulate both.
        self.sandbox.git("push", "origin", "develop")
        self.sandbox.git("checkout", "-q", "main")
        self.sandbox.git("merge", "--no-ff", "--no-edit", "origin/develop")
        self.sandbox.git("tag", f"v{RELEASE_VERSION}", "main")
        self.sandbox.git("push", "origin", f"v{RELEASE_VERSION}")
        self.sandbox.git("push", "origin", "main")
        self.sandbox.git("checkout", "-q", "develop")

        self.sandbox.commit("fix: second fix")

        later = "2026-12-06T20:00:00"
        self.sandbox.now = later

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotEqual(output["version"], RELEASE_VERSION)

        section = self.sandbox.changelog_on_disk().split(
            f"## [{output['version']}]", 1
        )[1].split("## [", 1)[0]

        self.assertIn("- second fix", section)
        # The previous release's notes stayed in their own section.
        self.assertNotIn("first feature", section)
        # And the release commit itself was not turned into an entry.
        self.assertNotIn("chore(release)", section)
        self.assertNotIn("Maintenance", section)

    def test_section_is_generated_from_commits_only(self):
        """The release body is the pending commits, with no staging section.

        A hand-written section for an older version must survive untouched:
        the new section is inserted above it, never merged into it.
        """

        self.sandbox.commit("feat: add the shared thing")
        self.sandbox.commit("fix: repair the shared thing")

        result, _ = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)

        changelog = self.sandbox.changelog_on_disk()
        section = changelog.split(f"## [{RELEASE_VERSION}]", 1)[1].split(
            "## [", 1
        )[0]

        self.assertEqual(section.count("### Added"), 1, section)
        self.assertIn("- add the shared thing", section)
        self.assertIn("- repair the shared thing", section)
        # No double grouping of the same heading, and nothing from the past.
        self.assertNotIn("Baseline feature", section)

    def test_the_release_commit_lands_on_develop_itself(self):
        """develop must advance, or it stays one release behind forever.

        The commit is made on develop (not on a side branch) and the workflow
        pushes it; `develop -> main` is then a full merge, so both branches end
        up identical. A side branch would leave develop's VERSION stale and the
        next release would re-ship notes that already went out.
        """

        self.sandbox.commit("feat: add the shared thing")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["branch"], "develop")
        self.assertEqual(output["push"], "true")

        # The commit sits on develop's tip: one parent, no merge commit.
        parents = self.sandbox.git("rev-list", "--parents", "-1", "HEAD").split()

        self.assertEqual(len(parents), 2, parents)
        self.assertEqual(
            self.sandbox.git("branch", "--show-current").strip(), "develop"
        )
        self.assertEqual(
            self.sandbox.git("log", "-1", "--format=%s").strip(),
            f"chore(release): {RELEASE_VERSION}",
        )

        # develop's own VERSION moved forward in that commit.
        self.assertEqual(self.sandbox.version_on_disk(), RELEASE_VERSION)

    def test_merging_develop_into_main_takes_the_version(self):
        """A full merge must move main's VERSION forward, not skip it."""

        self.sandbox.commit("feat: add the shared thing")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)

        # The workflow pushes develop; the test does the same.
        self.sandbox.git("push", "origin", "develop")
        self.sandbox.git("checkout", "-q", "main")
        self.sandbox.git("merge", "--no-ff", "--no-edit", "origin/develop")

        self.assertEqual(
            (self.sandbox.root / "plugin/VERSION").read_text(
                encoding="utf-8"
            ).strip(),
            RELEASE_VERSION,
        )

        changelog = self.sandbox.changelog_on_disk()

    def test_release_updates_version_changelog_and_plg(self):
        self.sandbox.commit("feat: add the shared thing")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "true")
        self.assertEqual(output["version"], RELEASE_VERSION)
        self.assertEqual(output["tag"], "v" + RELEASE_VERSION)
        self.assertEqual(output["branch"], "develop")

        self.assertIn(output["branch"], self.sandbox.branches())
        self.assertEqual(self.sandbox.version_on_disk(), RELEASE_VERSION)

        changelog = self.sandbox.changelog_on_disk()
        self.assertIn(f"## [{RELEASE_VERSION}]", changelog)
        self.assertIn("- add the shared thing", changelog)
        # No staging section: the new version section is the topmost one.
        self.assertNotIn("[Unreleased]", changelog)
        # History survives, and the previous release is still intact.
        self.assertIn("Baseline feature for the released version", changelog)
        self.assertIn("Older fix that belongs to the previous release", changelog)
        self.assertLess(
            changelog.index(f"## [{RELEASE_VERSION}]"),
            changelog.index(f"## [{BASE_VERSION}]"),
        )
        # The header block stays above the version list.
        self.assertLess(
            changelog.index("# Changelog"),
            changelog.index(f"## [{RELEASE_VERSION}]"),
        )

        # The .plg was rebuilt from the new section, not left stale.
        version, changes = self.sandbox.plg_changes()
        self.assertEqual(version, RELEASE_VERSION)
        self.assertIn("add the shared thing", changes)
        self.assertNotIn("Baseline feature", changes)

        self.assertEqual(
            self.sandbox.git("log", "-1", "--format=%s").strip(),
            f"chore(release): {RELEASE_VERSION}",
        )

    def test_a_prepared_release_on_develop_is_published_as_it_stands(self):
        """A hand-stamped version with its notes and .plg is not re-stamped.

        Re-minting a build time here would orphan the section written for this
        version, so the PR is a plain develop -> main merge and the version that
        develop already carries is the one that ships.
        """

        prepared = "2026.12.06.100000"

        self.sandbox.write("plugin/VERSION", prepared + "\n")
        self.sandbox.write(
            "CHANGELOG.md",
            DEFAULT_CHANGELOG.replace(
                "## [2020.01.01.000000]",
                f"## [{prepared}]\n\n### Changed\n"
                "- Hand-written note for the prepared version.\n\n"
                "## [2020.01.01.000000]",
            ),
        )

        self.assertEqual(self.sandbox.make_plg().returncode, 0)
        self.sandbox.git("commit", "-am", "chore: prepare the release")
        self.sandbox.git("push", "origin", "develop")

        self.sandbox.commit("feat: add the shared thing")

        head_before = self.sandbox.git("log", "-1", "--format=%s").strip()

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["version"], prepared)
        self.assertEqual(output["tag"], "v" + prepared)
        self.assertEqual(output["push"], "false")
        self.assertEqual(output["create_pr"], "true")
        self.assertIn("already carries", output["plan"])

        # No release commit was created: develop's tip is still the feature.
        self.assertEqual(
            self.sandbox.git("log", "-1", "--format=%s").strip(), head_before
        )
        self.assertEqual(self.sandbox.version_on_disk(), prepared)

        # The section appears once and the hand-written prose survived.
        changelog = self.sandbox.changelog_on_disk()
        self.assertEqual(changelog.count(f"## [{prepared}]"), 1, changelog)
        self.assertIn("Hand-written note for the prepared version", changelog)

    def test_a_stamped_version_without_a_section_is_not_reused(self):
        """The version alone is not enough: the notes and the .plg must match."""

        self.sandbox.write("plugin/VERSION", "2026.12.06.100000\n")
        self.sandbox.git("commit", "-am", "chore: bump the version only")
        self.sandbox.git("push", "origin", "develop")

        self.sandbox.commit("feat: add the shared thing")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        # It stamped a fresh build time instead of trusting the bare value.
        self.assertNotEqual(output["version"], "2026.12.06.100000")
        self.assertEqual(output["push"], "true")

    def test_multiline_pr_body_is_exported(self):
        self.sandbox.commit("fix: repair the thing")

        _, output = self.sandbox.prepare()

        self.assertIn("Automated release", output["body"])
        self.assertIn("\n", output["body"])
        self.assertIn("Required CI checks must pass", output["body"])

    def test_an_equal_version_is_allowed_because_the_tag_is_the_key(self):
        """Idempotency is the tag, not the value already in VERSION.

        develop's VERSION is stale without a back-sync, so it can legitimately
        equal the build time being stamped. What must not happen twice is the
        tag; that is checked against origin, not against VERSION.
        """

        self.sandbox.write("plugin/VERSION", RELEASE_VERSION + "\n")
        self.sandbox.git("commit", "-am", "chore: pin the version")
        self.sandbox.git("push", "origin", "develop")
        self.sandbox.commit("feat: first publish of this instant")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "true")
        self.assertEqual(output["tag"], f"v{RELEASE_VERSION}")

        # The same instant again is refused by the tag check, not by VERSION.
        self.sandbox.git("tag", f"v{RELEASE_VERSION}", "main")
        self.sandbox.git("push", "origin", f"v{RELEASE_VERSION}")
        self.sandbox.commit("feat: second publish of the same instant")

        again, output = self.sandbox.prepare()

        self.assertEqual(again.returncode, 0, again.stderr)
        self.assertEqual(output["create_pr"], "false")
        self.assertIn("already exists", output["reason"])

    def test_a_future_version_fails_instead_of_postponing_forever(self):
        """Silently postponing every run is the failure mode to avoid.

        A hand-written future VERSION used to make the job report "postponed"
        day after day with no release and no error. Failing names the problem
        while it is still a one-line fix.
        """

        self.sandbox.write("plugin/VERSION", "2999.01.01.000000\n")
        self.sandbox.git("commit", "-am", "chore: pin a future version")
        self.sandbox.git("push", "origin", "develop")
        self.sandbox.commit("feat: blocked by the future version")

        result, _ = self.sandbox.prepare()

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("in the future", result.stderr)
        self.assertIn("2999.01.01.000000", result.stderr)

    def test_legacy_date_only_version_is_upgraded_not_trusted(self):
        """2026.12.06 must count as older than 2026.12.06.143000."""

        self.sandbox.write("plugin/VERSION", RELEASE_DAY + "\n")
        self.sandbox.git("commit", "-am", "chore: legacy date version")
        self.sandbox.git("push", "origin", "develop")
        self.sandbox.commit("feat: supersedes the legacy value")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("legacy date-only form", result.stdout)
        self.assertEqual(output["create_pr"], "true")
        self.assertEqual(self.sandbox.version_on_disk(), RELEASE_VERSION)

    def test_a_second_release_on_the_same_day_is_allowed(self):
        """There is no once-a-day cap: only the build time has to be newer."""

        self.sandbox.git("tag", f"v{RELEASE_DAY}.030000", "main")
        self.sandbox.git("push", "origin", f"v{RELEASE_DAY}.030000")
        self.sandbox.commit("feat: ship again the same day")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "true")
        self.assertEqual(output["version"], RELEASE_VERSION)
        self.assertEqual(output["tag"], f"v{RELEASE_VERSION}")
        self.assertNotIn("already shipped", output.get("reason", ""))

    def test_a_second_release_needs_a_version_newer_than_the_latest_tag(self):
        """develop's VERSION is stale without a back-sync, the tag is not."""

        # main already published a build that is newer than what develop has,
        # so develop's own VERSION cannot be used as the high-water mark.
        self.sandbox.git("tag", f"v2999.01.01.000000", "main")
        self.sandbox.git("push", "origin", "v2999.01.01.000000")
        self.sandbox.commit("feat: blocked by the published tag")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "false")
        self.assertIn("Release postponed", output["reason"])
        self.assertIn("v2999.01.01.000000", output["reason"])

    def test_a_foreign_tag_with_the_same_prefix_does_not_block(self):
        """v2026.12.06-hotfix is not a release of 2026.12.06."""

        self.sandbox.git("tag", f"v{RELEASE_DAY}-hotfix", "main")
        self.sandbox.git("push", "origin", f"v{RELEASE_DAY}-hotfix")
        self.sandbox.commit("feat: unrelated tag")

        result, output = self.sandbox.prepare()

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "true")

    def test_duplicate_changelog_section_is_refused(self):
        changelog = self.sandbox.changelog_on_disk().replace(
            f"## [{BASE_VERSION}]",
            f"## [{RELEASE_VERSION}]\n\n### Added\n- Already written.\n\n"
            f"## [{BASE_VERSION}]",
        )
        self.sandbox.write("CHANGELOG.md", changelog)
        self.sandbox.git("commit", "-am", "docs: pre-write the section")
        self.sandbox.git("push", "origin", "develop")
        self.sandbox.commit("feat: would duplicate")

        result, _ = self.sandbox.prepare()

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("already has a section", result.stderr)

    def test_dry_run_has_no_side_effects(self):
        self.sandbox.commit("feat: dry run me")

        before_version = self.sandbox.version_on_disk()
        before_changelog = self.sandbox.changelog_on_disk()
        before_branches = self.sandbox.branches()

        result, output = self.sandbox.prepare("--dry-run")

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output["create_pr"], "false")
        self.assertEqual(output["dry_run"], "true")
        self.assertIn("would commit the release on develop", result.stdout)

        self.assertEqual(self.sandbox.version_on_disk(), before_version)
        self.assertEqual(self.sandbox.changelog_on_disk(), before_changelog)
        self.assertEqual(self.sandbox.branches(), before_branches)
        self.assertFalse(
            (self.sandbox.root / "plugin/template-studio.plg").exists()
        )
        self.assertEqual(self.sandbox.git("status", "--porcelain"), "")

    def test_unparsed_commits_are_reported(self):
        self.sandbox.commit("UI polish: theme-correct buttons")

        result, output = self.sandbox.prepare("--dry-run")

        combined = result.stdout + result.stderr

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("are not Conventional Commits", combined)
        self.assertIn("UI polish: theme-correct buttons", combined)
        # Reported, not guessed at: still a plain sync, still no release.
        self.assertEqual(output["create_pr"], "false")

    def test_merge_commits_are_ignored(self):
        self.sandbox.git("checkout", "-b", "feature")
        self.sandbox.commit(
            "docs: on a branch", files={"feature.txt": "x\n"}, push=False
        )
        self.sandbox.git("checkout", "develop")
        self.sandbox.commit(
            "chore: unrelated", files={"other.txt": "y\n"}, push=False
        )
        self.sandbox.git("merge", "--no-ff", "-m", "Merge branch 'feature'", "feature")
        self.sandbox.git("push", "origin", "develop")

        result, output = self.sandbox.prepare("--dry-run")

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn("Merge branch", result.stderr)
        self.assertIn("docs: on a branch", result.stdout)


class VerifyTests(SandboxTestCase):
    def run_verify(self, version):
        env = {"TS_REPO_ROOT": str(self.sandbox.root)}

        return run(
            [sys.executable, str(SCRIPT), "verify", "--version", version],
            self.sandbox.root,
            env=env,
            check=False,
        )

    def test_verify_accepts_a_matching_plg(self):
        self.assertEqual(self.sandbox.make_plg().returncode, 0)

        result = self.run_verify(BASE_VERSION)

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("verified", result.stdout)

    def test_verify_rejects_a_mismatched_version(self):
        self.assertEqual(self.sandbox.make_plg().returncode, 0)

        result = self.run_verify("2020.01.02.000000")

        self.assertNotEqual(result.returncode, 0)
        self.assertIn(BASE_VERSION, result.stderr)

    def test_verify_rejects_a_legacy_date_only_version(self):
        self.assertEqual(self.sandbox.make_plg().returncode, 0)

        result = self.run_verify("2020.01.01")

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("expected YYYY.MM.DD.HHMMSS", result.stderr)

    def test_verify_rejects_a_missing_plg(self):
        result = self.run_verify(BASE_VERSION)

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Missing .plg", result.stderr)

    def test_verify_rejects_a_plg_that_took_another_section(self):
        self.assertEqual(self.sandbox.make_plg().returncode, 0)

        plg = self.sandbox.root / "plugin/template-studio.plg"
        plg.write_text(
            plg.read_text(encoding="utf-8").replace(
                "</CHANGES>", "## [2019.12.31.000000]\n</CHANGES>", 1
            ),
            encoding="utf-8",
        )

        result = self.run_verify(BASE_VERSION)

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("section heading", result.stderr)


class ReleaseNotesTests(SandboxTestCase):
    def run_notes(self, version, output):
        env = {"TS_REPO_ROOT": str(self.sandbox.root)}

        return run(
            [
                sys.executable,
                str(SCRIPT),
                "notes",
                "--version",
                version,
                "--output",
                str(output),
            ],
            self.sandbox.root,
            env=env,
            check=False,
        )

    def test_notes_use_only_that_version(self):
        output = self.sandbox.base / "notes.md"

        result = self.run_notes(BASE_VERSION, output)

        self.assertEqual(result.returncode, 0, result.stderr)

        notes = output.read_text(encoding="utf-8")
        self.assertIn(f"Template Studio {BASE_VERSION}", notes)
        self.assertIn("Baseline feature", notes)
        self.assertNotIn("Older fix", notes)

    def test_notes_refuse_an_empty_section(self):
        self.sandbox.write(
            "CHANGELOG.md",
            f"# Changelog\n\n## [{BASE_VERSION}]\n\n"
            f"## [{OLD_VERSION}]\n",
        )
        output = self.sandbox.base / "notes.md"

        result = self.run_notes(BASE_VERSION, output)

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("refusing to publish", result.stderr)
        self.assertFalse(output.exists())

    def test_notes_refuse_a_semver_request(self):
        output = self.sandbox.base / "notes.md"

        result = self.run_notes("1.0.0", output)

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("expected YYYY.MM.DD.HHMMSS", result.stderr)


class WorkflowConfigTests(unittest.TestCase):
    def load(self, name):
        yaml = __import__("yaml")

        data = yaml.safe_load((WORKFLOWS / name).read_text(encoding="utf-8"))

        # PyYAML parses the bare key `on` as the boolean True.
        return data.get("on", data.get(True))

    def test_ci_runs_on_main_and_develop_and_on_pull_requests(self):
        import yaml

        data = yaml.safe_load((WORKFLOWS / "ci.yml").read_text(encoding="utf-8"))
        triggers = data.get("on", data.get(True))

        self.assertEqual(sorted(triggers["push"]["branches"]), ["develop", "main"])
        self.assertIn("pull_request", triggers)

    def test_daily_release_is_scheduled_and_manual_with_dry_run(self):
        triggers = self.load("daily-release.yml")

        self.assertTrue(triggers["schedule"][0]["cron"])
        self.assertIn("dry_run", triggers["workflow_dispatch"]["inputs"])

    def test_publish_only_listens_to_main(self):
        triggers = self.load("publish-release.yml")

        self.assertEqual(triggers["push"]["branches"], ["main"])

    def test_daily_release_only_reads_top_level_permissions(self):
        import yaml

        data = yaml.safe_load(
            (WORKFLOWS / "daily-release.yml").read_text(encoding="utf-8")
        )

        self.assertEqual(data["permissions"], {"contents": "read"})
        self.assertEqual(
            data["jobs"]["prepare"]["permissions"],
            {"contents": "write", "pull-requests": "write"},
        )

    def test_workflows_do_not_use_the_default_token_for_pushes(self):
        for name in ("daily-release.yml", "publish-release.yml"):
            with self.subTest(name=name):
                text = (WORKFLOWS / name).read_text(encoding="utf-8")
                self.assertIn("actions/create-github-app-token", text)
                self.assertNotIn("secrets.GITHUB_TOKEN", text)

    def test_step_output_references_resolve(self):
        """A typo in steps.<id>.outputs silently yields an empty string."""
        import yaml

        for name in ("ci.yml", "daily-release.yml", "publish-release.yml"):
            data = yaml.safe_load((WORKFLOWS / name).read_text(encoding="utf-8"))

            for job_name, job in data["jobs"].items():
                steps = job.get("steps") or []
                defined = {step["id"] for step in steps if "id" in step}
                dumped = yaml.safe_dump(job, default_flow_style=False)

                for referenced in re.findall(r"steps\.([A-Za-z0-9_-]+)\.", dumped):
                    with self.subTest(workflow=name, job=job_name, step=referenced):
                        self.assertIn(
                            referenced,
                            defined,
                            f"{name}: job '{job_name}' references "
                            f"steps.{referenced} but no step defines that id",
                        )

    def test_dispatch_inputs_are_declared(self):
        import yaml

        for name in ("daily-release.yml", "publish-release.yml"):
            data = yaml.safe_load((WORKFLOWS / name).read_text(encoding="utf-8"))
            triggers = data.get("on", data.get(True))

            declared = set((triggers.get("workflow_dispatch") or {}).get("inputs") or {})
            dumped = yaml.safe_dump(data["jobs"], default_flow_style=False)

            for referenced in re.findall(r"inputs\.([A-Za-z0-9_-]+)", dumped):
                with self.subTest(workflow=name, input=referenced):
                    self.assertIn(referenced, declared)


if __name__ == "__main__":
    unittest.main(verbosity=2)
