---
name: unraid-ca-publishing
description: Prepare and validate Unraid Community Applications repository metadata and plugin submissions, including repository XML, profile XML, raw PLG URLs, release consistency and submission workflow.
---

# Unraid Community Applications Publishing

## Mission

协助将 Template Studio 准备为 CA 可发现的 Unraid 插件。CA 的实时规则以官方文档和提交站点当前校验结果为准；本 Skill 仅提供准备流程和本地静态检查。

## Required repository readiness checks

Before submission, verify current state rather than relying on prior notes:

- GitHub repository is public, active and not archived.
- Repository has an OSI-approved license.
- Plugin `.plg` is present at the intended public path.
- Plugin XML metadata exists in the required repository layout.
- Root `ca_profile.xml` exists and has a non-empty `<Profile>`.
- Plugin entry includes a valid `<PluginURL>`.
- URLs resolve to the intended repository and current branch.
- No placeholder/example support or project URLs remain.
- Metadata accurately describes implemented features and minimum supported Unraid version.
- Icon URLs, if provided, point to an existing suitable asset.
- XML is well-formed and conforms to the current official field reference.

Do not assume optional fields such as `<Icon>` or `<MinVer>` are accepted merely because they appear in an example. Check the current official field reference and CA validator.

## Expected metadata shape

A plugin repository XML commonly follows this general structure (validate exact accepted fields against current CA docs):

```xml
<?xml version="1.0" encoding="UTF-8"?>
<Plugin>
  <Name>Template Studio</Name>
  <PluginURL>https://raw.githubusercontent.com/wilcool/unraid-template-studio/main/plugin/template-studio.plg</PluginURL>
  <Support>https://github.com/wilcool/unraid-template-studio/issues</Support>
  <Project>https://github.com/wilcool/unraid-template-studio</Project>
  <Overview>...</Overview>
  <Category>Tools:Utilities</Category>
</Plugin>
```

Root `ca_profile.xml` general structure:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<CommunityApplications>
  <Profile>...</Profile>
  <WebPage>https://github.com/wilcool/unraid-template-studio</WebPage>
</CommunityApplications>
```

Use `templates/` as a starting point, not as proof of validity.

## Version and release consistency

Check that:
- PLG version metadata;
- application/plugin displayed version;
- CHANGELOG entry;
- Git tag/release (if used);
- CA repository XML;
- download URL or raw URL

all refer to the same intended release. Explain any intentional difference (for example, development build vs stable release).

Do not overwrite the public default branch or create a release without explicit user authorization. Draft files and local checks are fine; publishing is a separate action.

## Recommended submission workflow

1. Review current official CA documentation:
   - <https://ca.unraid.net/submit/help/repository-xml>
   - <https://ca.unraid.net/submit/help/repository-info-xml>
   - <https://ca.unraid.net/submit/help/xml-field-reference>
2. Add/verify root `ca_profile.xml`.
3. Add/verify the plugin's repository XML in the required directory.
4. Validate XML locally.
5. Verify every URL, including raw `.plg` and icon.
6. Run the scripts shipped in this skill's `scripts/` directory, plus the repo suite:
   `python3 scripts/validate-ca-metadata.py <repo-root>`,
   `python3 scripts/check-release-consistency.py <repo-root>`,
   `php tests/run.php community_apps`.
7. Review README, changelog, license and support links.
8. Push changes only after user approval.
9. Open <https://ca.unraid.net/submit/new>.
10. Run Validate, Scan and Preview; resolve every error and investigate warnings.
11. Finalize/Submit. Plugin submissions may require manual review.
12. Record the actual submission result and any follow-up required.

## Reporting rules

Clearly distinguish:
- local XML parse success;
- local static checks;
- URL reachability checks;
- CA site Validate/Scan results;
- human review/acceptance;
- actual visibility in the CA catalog.

Never claim the plugin is accepted, searchable or published unless confirmed in CA.

## Do not

- invent a CA field or assume the sample is exhaustive;
- claim GitHub Release is mandatory unless current CA docs say so;
- change a self-contained INLINE PLG into a TXZ delivery model without a product/maintenance reason;
- submit stale PLG content or placeholder links;
- claim a successful local validator is equivalent to CA acceptance.
