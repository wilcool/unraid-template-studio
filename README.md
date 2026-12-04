# Unraid Template Studio

**Visual Docker Template Designer & Manager for Unraid OS**

Unraid Template Studio is a proposed native Unraid plugin for creating,
editing, validating, importing, exporting, backing up, and comparing
Docker container templates.

## Project status

Phase 0 (discovery and compatibility spike) is complete off-device:
target versions and plugin integration conventions are verified, an XML
fixture corpus exists, and a minimal read-only diagnostics plugin is
built. The plugin has since been installed, exercised and uninstalled on a
real Unraid 7.4.1 server — see [docs/DEVICE_TEST_7.4.1.md](docs/DEVICE_TEST_7.4.1.md).

Phase 1 now has an end-to-end loop behind one Tools page: list and search both
template roots, create from a starter or an imported `.xml`, edit the XML source
(including repairing a malformed file that opens as raw source), save with
backup and revision checks (validation happens in the same step), duplicate
(including system templates, with an editable copy name), download, delete
with a recoverable backup, restore, and review recent operations — the list
and activity panel are both paged. Deleting a template keeps its backup, and
the list view offers a "Deleted templates" panel that puts it back — or, once
a restore is no longer wanted, a Delete action that forgets it for good. Backed
by 547 automated assertions plus 173 run on the server itself, and a 16-action
JSON API (including `deletebackup` and `purgedeleted`) with CSRF on `api.php`
(the page URL is HTML only: Unraid's layout wraps anything a page body echoes).

Phase 2 adds a field editor beside the source editor: metadata inputs and one
card per Config entry (Type, Target, Mode, Default, Description, Display,
Required, Mask), move up/down ordering, add (a new entry is an ordinary card
appended after the last one) and remove entries, and a Preview that opens in a
width-capped dialog with the indented XML Apply would write, without writing
it. Apply writes that same formatted XML; a successful Save returns to the
list with a notice. Individual backup versions can be deleted, and the plugin
installs its own icon for the Plugins row and the Tools card. The list shows a
de-prefixed display name (`my-mi-gpt-copy.xml` → "mi-gpt-copy") and the WebUI
field suggests `http://[IP]:[PORT:8080]`. The four list actions are one style
and wrap two per row, and the source editor has its own Preview (indented XML
plus the full validation result). The browser sends a change set,
never XML, so the server still edits the retained DOM and unknown content
survives.

Still **not** implemented: drag-and-drop ordering, undo/redo, the read-only
form preview, ZIP import/export, diff, batch operations, settings.

On-device status: install, upgrade and uninstall verified on 7.4.1; CSRF
verified end-to-end against the real WebGUI token; page rendering verified
through Unraid's own build_pages() and eval pipeline; `api.php` list/export
and preview/apply verified over real HTTP, and the field editor's add →
preview → apply flow exercised against the rendered page in headless Chrome.
Not yet verified: a logged-in browser click-through by a human, the Add
Container selector, and browsers other than the one used for the render
checks.

## Repository layout

``` text
docs/                     product and engineering specifications
tests/run.php             test entry point (runs every suite)
tests/support.php         dependency-free assertion harness
tests/suites/             phase0 / filesystem / parser / catalog / writer / api
tests/fixtures/xml/       XML test corpus (synthetic + real-world)
plugin/template-studio.plg    generated self-contained package
plugin/source/            install tree (mirrors /usr/local/emhttp/plugins/template-studio)
plugin/make-plg.sh        regenerate the self-contained PLG
plugin/build.sh           build a tarball for distribution
```


## Goals

-   Manage user templates in Unraid's Docker template directory.
-   Create and edit templates through a visual builder.
-   Provide a source XML editor with safe round-trip conversion.
-   Validate XML syntax and known Unraid template semantics.
-   Import/export XML and, in a later phase, Docker Compose.
-   Back up before destructive or modifying operations.
-   Preserve unknown XML elements and attributes wherever possible.

## Non-goals for the MVP

-   Starting, stopping, updating, or otherwise managing containers.
-   Editing Unraid core files or replacing Docker Manager.
-   Managing Docker Socket access.
-   Running arbitrary shell commands from template fields.
-   Automatically publishing templates to Community Apps.
-   Treating a template as a live container configuration.

## Documentation

  --------------------------------------------------------------------------
  Document                               Purpose
  -------------------------------------- -----------------------------------
  [PRD](docs/PRD.md)                     Product scope, user stories,
                                         requirements

  [Architecture](docs/ARCHITECTURE.md)   Runtime architecture and module
                                         boundaries

  [Data Model](docs/DATA_MODEL.md)       Internal template representation

  [XML Specification](docs/XML_SPEC.md)  XML mapping, compatibility and
                                         round-trip rules

  [API Specification](docs/API_SPEC.md)  Backend endpoints and contracts

  [UI Specification](docs/UI_SPEC.md)    Pages, interactions and UX
                                         requirements

  [Security](docs/SECURITY.md)           Threat model and secure
                                         implementation rules

  [Roadmap](docs/ROADMAP.md)             Milestones, acceptance criteria and
                                         test plan

  [Phase 0 Report](docs/PHASE0_REPORT.md)
                                         Verified facts, fixture corpus,
                                         pending on-device checks

  [Development](docs/DEVELOPMENT.md)     Build, install, checks and layout

  [AGENTS](AGENTS.md)                    Instructions for AI coding agents
                                         and contributors
  --------------------------------------------------------------------------

## Proposed defaults

-   User template directory:
    `/boot/config/plugins/dockerMan/templates-user/`
-   Plugin data directory: `/boot/config/plugins/template-studio/`
-   Backend: PHP
-   Frontend: JavaScript, HTML and CSS
-   XML processing: PHP DOM
-   Editor: CodeMirror 6
-   Persistence: native XML files plus JSON plugin metadata
-   No database or Docker daemon integration in MVP

These paths and integration points must be verified against each
supported Unraid release before implementation.

## Development principle

The XML file is the authoritative persisted artifact. The internal JSON
model is an editing representation. Parsing and serialization must
preserve unknown XML content; if preservation cannot be guaranteed for a
document, the UI must warn and offer source-only editing rather than
silently dropping data.

## License

MIT is proposed. Confirm ownership and third-party dependency licenses
before publishing.
