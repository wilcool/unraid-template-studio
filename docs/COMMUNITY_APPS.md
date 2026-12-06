# Community Applications submission

Everything the Community Apps (CA) submission pipeline reads lives in this
repository. This document maps each requirement to the file that satisfies it,
what the test suite already proves, and what still has to be done by hand in the
CA portal and on GitHub.

**Status:** metadata complete, automated checks green, **not submitted yet**.

## 1. Files CA reads

| Requirement | File | Notes |
| --- | --- | --- |
| Repository profile (non-empty `<Profile>` is mandatory before finalize) | `ca_profile.xml` | Root element `CommunityApplications`; `<Profile>`, `<Icon>`, `<WebPage>`. |
| Repository icon | `icon.svg` | CA's starter layout expects the repository icon at the repository root. The profile points here. |
| Plugin wrapper | `plugins/template-studio.xml` | Root element `Plugin`; `PluginURL`, `Name`, `PluginAuthor`, `Overview`, `Support`, `Project`, `ReadMe`, `Category`, `MinVer`, `Icon`, `License`. |
| Installable manifest | `plugin/template-studio.plg` | Self-contained: every file is embedded as `<INLINE><![CDATA[…]]>`, the PNG icon is installed as base64. |
| License | `LICENSE` | MIT (OSI-approved). |
| Plugin icon | `plugin/source/usr/local/emhttp/plugins/template-studio/images/template-studio.png` | The wrapper points at its raw URL, so the CA plugin card and the Unraid Plugins row share one image. |
| Read-me | `README.md` | Served through `<ReadMe>`. |

Rules that keep the listing correct:

- `PluginURL` in the wrapper must be **byte-identical** to the `pluginURL`
  attribute in the `.plg` — otherwise CA advertises one manifest and Unraid
  installs another.
- `<MinVer>` in the wrapper must equal `min` in the `.plg`. CA ignores the
  wrapper's value when the manifest declares its own, so a mismatch silently
  advertises support that was never tested.
- The icon URL must resolve to a committed file. A generated-at-build-time icon
  is a guaranteed scan failure.
- The two icons are deliberately different files. `icon.svg` is the
  *repository* identity; the PNG is the *plugin's own* icon, which Unraid
  renders in the Plugins row and the plugin installs onto the flash drive.
  Forcing them into one file means either the repository icon stops following
  the starter layout or the plugin loses its installed icon.

## 1a. Only two XML files may exist in the repository

CA scans the repository **recursively** and treats every `*.xml` it finds as a
submittable app: `<Container>` becomes a Docker app, `<Plugin>` becomes a plugin
entry. There is no include-list and no `templates/`-only rule, so an XML file
placed anywhere for any other reason is submitted for review.

That is not a style preference — it is how the first scan of this repository
produced 14 findings with no real defect behind them:

| Scan finding | Actual cause |
| --- | --- |
| 10 × unpullable image | the `example/…:latest` placeholders in `tests/fixtures/xml/` |
| 3 × `template_parse_failed` | `malformed-unclosed`, `xxe-probe`, `xxe-network-probe` — deliberately broken test inputs |
| 2 × duplicate Docker app | `real-world/airtrail-db.xml` (`postgres:16-alpine`) and `real-world/plex.xml` (`ghcr.io/binhex/arch-plex`) — third-party templates used as parser fixtures |
| 1 × `not_unraid_application` | `empty-template.xml`, whose empty `Name`/`Repository` is the point of the test |

The fixture corpus is also the strongest parser and XXE coverage the project
has, so deleting it was never an option. It is stored as `*.xml.fixture`
instead: byte-identical content that the scan does not match. `TsTest::corpus()`
maps the logical name (`plex.xml`) back to the file on disk, so tests and their
failure messages read unchanged.

`tests/suites/community_apps.php` fails the build if any `*.xml` reappears
outside `ca_profile.xml` and `plugins/*.xml`. Before adding an XML file to this
repository for any reason, read that assertion first.

## 2. What the test suite already checks

```bash
php tests/run.php community_apps
```

41 assertions (`tests/suites/community_apps.php`), also run in CI as the
`community applications metadata` job:

- both metadata files exist and parse as XML with the expected root element;
- `<Profile>` and `<Overview>` are long enough to be reviewable;
- icon URLs point into this repository, the file exists, and it starts with the
  PNG signature;
- `PluginURL`, `MinVer`, `Support` and `Project` match the `.plg`;
- `plugin/VERSION`, the `.plg` version and the `CHANGELOG.md` section agree;
- none of the CA starter placeholder tokens (`example.com`,
  `YOUR_GITHUB_USERNAME`, `YOUR_REPO_NAME`, …) survive.

CI additionally fails when the committed `.plg` no longer matches a fresh
`plugin/make-plg.sh` build, which is how a published manifest goes stale.

## 3. Manual work before submitting

These cannot be automated from this repository:

1. **Push the branch.** CA scans the public default branch at the URL you give
   it; nothing unpublished is visible.
2. **Confirm the raw URLs return content**, not a 404 and not an HTML page:
   - `https://raw.githubusercontent.com/wilcool/unraid-template-studio/main/plugin/template-studio.plg`
   - `.../main/plugins/template-studio.xml`
   - `.../main/ca_profile.xml`
   - `.../main/icon.svg` (the profile icon)
   - `.../main/plugin/source/usr/local/emhttp/plugins/template-studio/images/template-studio.png`
     (the plugin icon)
3. **Repository settings** (GitHub web UI, not files):
   - About description: drop the word "proposed" and use
     *A native Unraid plugin for creating, editing, validating, importing,
     exporting, backing up, and comparing Docker templates.*
   - Topics: `unraid`, `unraid-plugin`, `docker`, `template`, `xml`
4. **Support destination.** The wrapper points at GitHub Issues. That is a valid
   `<Support>`, but a forum thread is what most CA users expect; add one and
   update `Support` in both files if you want it.
5. **Run Validate, then Scan** at <https://ca.unraid.net/submit/new> with the
   repository URL, and fix whatever the scan reports. The scan is the only
   authoritative check — the local suite mirrors its rules, it does not replace
   them.
   Expected result for this repository: **1 plugin, 0 Docker applications, 0
   parse failures, 0 duplicates**. If the scan reports Docker apps, an XML file
   has been added outside `ca_profile.xml` and `plugins/*.xml` — see §1a.
6. **Submit for review.** Plugin submissions are always reviewed by a human.
7. **After approval**, the "Via Community Applications" section in `README.md`
   stops being conditional — rewrite it without the "until then" sentence.

## 4. Release checklist (every version)

1. Change `plugin/VERSION` (format `YYYY.MM.DD.HHMMSS`, the build time in
   `Asia/Shanghai` - the release automation does this, you normally do not).
2. `bash plugin/make-plg.sh` and commit the regenerated `plugin/template-studio.plg`.
3. Add the matching `## [YYYY.MM.DD.HHMMSS]` section to `CHANGELOG.md` — the suite
   fails without it.
4. `php tests/run.php` (818 assertions, 0 failures).
5. Tag and publish a GitHub Release with the `.plg` attached (optional for CA,
   useful for users who verify checksums).

## 5. Known gaps, stated honestly

- The plugin declares Unraid **7.4.1** as its minimum because that is the only
  release with an on-device record (`docs/DEVICE_TEST_7.4.1.md`). 7.0 – 7.3 are
  untested, not proven broken.
- Install/upgrade deletes the old plugin directory before writing the new files.
  A failure midway leaves the plugin half-installed; the fix (stage into a
  temporary directory, verify, then swap) is not implemented yet.
- CA has not scanned this repository. Nothing in this document claims an
  accepted submission.
