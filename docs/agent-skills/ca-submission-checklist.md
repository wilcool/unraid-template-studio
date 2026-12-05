# Community Applications Submission Checklist

Use this checklist immediately before submission and re-check official documentation because CA rules can change.

## Repository

- [ ] Public GitHub repository
- [ ] Active and not archived
- [ ] OSI-approved license
- [ ] README describes current implemented behavior
- [ ] Support URL is real and maintained
- [ ] Project URL points to the correct repository
- [ ] No example/placeholder links remain

## Plugin metadata

- [ ] Plugin `.plg` exists at the intended public path
- [ ] Raw PluginURL points to the correct branch and file
- [ ] Plugin repository XML exists in the required directory
- [ ] `<PluginURL>` is present and correct
- [ ] Overview accurately describes the current release
- [ ] Category and any optional fields conform to current CA field reference
- [ ] Icon URL, if used, resolves to a valid image
- [ ] Minimum Unraid version is evidence-based, not guessed

## Repository profile

- [ ] Root `ca_profile.xml` exists
- [ ] `<Profile>` is non-empty
- [ ] `<WebPage>` points to the correct project/support page
- [ ] XML parses successfully

## Release integrity

- [ ] PLG version matches intended release
- [ ] Changelog entry exists
- [ ] Git tag/release (if used) is consistent
- [ ] Built PLG includes latest intended source
- [ ] No secrets, local paths or development artifacts packaged

## CA portal

- [ ] Validate completed
- [ ] Scan completed
- [ ] Preview reviewed
- [ ] Errors fixed
- [ ] Warnings reviewed
- [ ] Finalize/Submit completed
- [ ] Manual review status recorded where applicable
- [ ] Catalog search visibility verified after acceptance

Local scripts do not replace the CA portal's Validate/Scan or manual review.
