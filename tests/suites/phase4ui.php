<?php
declare(strict_types=1);
/*
 * UI-level assertions for the Phase 4 additions.
 *
 * These check rendered HTML and the shipped assets, not behaviour inside a
 * browser: the on-device click-through is what proves the interaction. What is
 * asserted here is the contract each feature needs — the elements the script
 * binds to exist, the filters are real form fields, and the editor still falls
 * back to a plain textarea when JavaScript is unavailable.
 */

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\TemplateWriter;
use TemplateStudio\Ui\PageView;

$base   = TsTest::tempDir('phase4ui');
$user   = $base . '/user';
$system = $base . '/system';
$plugin = $base . '/plugin';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);

copy(TsTest::fixture('path-only.xml'), $user . '/kept.xml');
copy(TsTest::fixture('malformed-unclosed.xml'), $user . '/bad.xml');

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system], $plugin);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($base . '/backups');
$log     = new AuditLog($base . '/logs/operations.jsonl');
$writer  = new TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);

// Every render gets the injected adapter: the settings panels read their
// files through it, and a test may never touch the real plugin directory.
$listPage = PageView::render(['view' => 'list'], 'csrf-ui', $catalog, $backup, $log, $fs);

TsTest::section('phase4 ui: FR-002 filters');

TsTest::ok('the status filter is a real form field',
    str_contains($listPage, 'name="status"') && str_contains($listPage, 'id="ts-filter-status"'));
TsTest::ok('the origin filter is a real form field',
    str_contains($listPage, 'name="origin"') && str_contains($listPage, 'id="ts-filter-origin"'));
TsTest::ok('every filterable status is offered',
    str_contains($listPage, 'value="attention"') && str_contains($listPage, 'value="invalid"')
    && str_contains($listPage, 'value="too-large"') && str_contains($listPage, 'value="unreadable"'));
TsTest::ok('the dashboard cards are links to their filter',
    str_contains($listPage, 'class="ts-card ts-card-link')
    && str_contains($listPage, 'status=attention'));

$filteredPage = PageView::render(['view' => 'list', 'status' => 'attention'], 'csrf-ui', $catalog, $backup, $log, $fs);
TsTest::ok('the filtered page reports how much it is showing',
    str_contains($filteredPage, 'Showing 1 of 2 template(s)'));
TsTest::ok('the filtered page offers a way back', str_contains($filteredPage, '>Clear</a>'));
TsTest::ok('the active filter is marked as selected',
    str_contains($filteredPage, '<option value="attention" selected>'));
TsTest::ok('the healthy template is not rendered under the attention filter',
    !str_contains($filteredPage, '>kept.xml<'));

$bogusPage = PageView::render(['view' => 'list', 'status' => 'drop-tables', 'origin' => '<script>'], 'csrf-ui', $catalog, $backup, $log, $fs);
TsTest::ok('an unknown filter value is ignored, not echoed',
    !str_contains($bogusPage, 'drop-tables') && !str_contains($bogusPage, '<script>'));

TsTest::section('phase4 ui: FR-001 list columns');

// Category stays; Configs was removed by user request after it turned out to
// cost width without adding information the row did not already carry.
TsTest::ok('the list shows a Category column', str_contains($listPage, 'ts-col-category'));
TsTest::ok('the list does not show a Configs column',
    !str_contains($listPage, 'ts-col-configs') && !str_contains($listPage, '>Configs</th>'));
// The one-line clamp must sit on an element inside the cell. `display: block`
// on a <td> takes the cell out of the table box, which is what tore the row
// apart and left stray rules under Repository and Category.
TsTest::ok('no table cell carries the ellipsis class directly',
    preg_match('/<td[^>]*class="[^"]*\bts-ellipsis\b/', $listPage) === 0);
TsTest::ok('truncated cells clip a wrapper instead',
    substr_count($listPage, '<div class="ts-ellipsis"') >= 2);

// The list must fit its panel. Column widths are binding under
// `table-layout: fixed`, and a cell's `width` is its CONTENT width unless the
// cell is border-box — so 20 px of horizontal padding per column used to be
// added on top of every declared width. The eight columns then measured
// 1222 px inside a 1180 px panel, the table overflowed its own scroll box, and
// the Actions buttons were clipped at the right edge. Both halves of that
// contract are asserted here because either one alone regresses silently.
$listCss = (string)file_get_contents(TsTest::root() . '/plugin/source/usr/local/emhttp/plugins/template-studio/assets/css/app.css');
preg_match('/\.ts-table th,\s*\.ts-table td\s*\{(.*?)\}/s', $listCss, $cellRule);
TsTest::ok('table cells are border-box so declared widths include their padding',
    isset($cellRule[1]) && str_contains($cellRule[1], 'box-sizing: border-box'));

$colWidths = [];
foreach (['template', 'repository', 'category', 'origin', 'status', 'modified'] as $col) {
    preg_match('/\.ts-col-' . $col . '\s*\{\s*width:\s*(\d+)px/', $listCss, $m);
    $colWidths[$col] = isset($m[1]) ? (int)$m[1] : 0;
}
preg_match('/\.ts-select-col\s*\{\s*width:\s*(\d+)px/', $listCss, $sel);
preg_match('/\.ts-table-list \.ts-actions-col\s*\{\s*width:\s*(\d+)px/', $listCss, $act);
// The panel is capped at 1180 px, so that is the budget the columns must fit.
preg_match('/\.ts\s*\{[^}]*max-width:\s*(\d+)px/', $listCss, $panel);
$panelWidth = isset($panel[1]) ? (int)$panel[1] : 0;
$declared = array_sum($colWidths) + (int)($sel[1] ?? 0) + (int)($act[1] ?? 0);
TsTest::ok('every list column declares a width', $colWidths !== [] && !in_array(0, $colWidths, true),
    json_encode($colWidths));
TsTest::ok('the declared column widths fit inside the panel', $panelWidth > 0 && $declared <= $panelWidth,
    $declared . ' > ' . $panelWidth);
// The actions cell holds a 2x2 grid; the widest label plus padding must fit.
$actionsWidth = (int)($act[1] ?? 0);
TsTest::ok('the actions column leaves room for two "Duplicate" buttons', $actionsWidth >= 190,
    (string)$actionsWidth);

// The filters also carry `.ts-input`, whose `flex: 1 1 320px` / `max-width:
// 520px` is declared later in the file and therefore won at equal
// specificity — both selects rendered 333 px wide and squeezed the search box
// to 273 px. Scoping the override to `.ts-toolbar` (two classes) is what makes
// the intent stick; asserting the scope keeps a future "simplification" from
// reverting it to a single class that loses again.
$toolbarFilter = '/\.ts-toolbar \.ts-filter\s*\{[^}]*flex:\s*0 0 auto[^}]*max-width:\s*240px/s';
TsTest::ok('the toolbar filter width overrides .ts-input with a two-class selector',
    preg_match($toolbarFilter, $listCss) === 1);
TsTest::ok('the filter override is not declared as a bare single class',
    preg_match('/^\.ts-filter\s*\{/m', $listCss) === 0);

TsTest::section('phase4 ui: FR-009 line numbers');

$editPage = PageView::render(['view' => 'edit', 'id' => TemplateCatalog::idFor('user', 'kept.xml')], 'csrf-ui', $catalog, $backup, $log, $fs);
TsTest::ok('the source editor has a gutter', str_contains($editPage, 'data-code-gutter'));
TsTest::ok('the source editor has a highlight layer', str_contains($editPage, 'data-code-highlight'));
TsTest::ok('the textarea remains the editable control',
    str_contains($editPage, '<textarea id="ts-xml"') && str_contains($editPage, 'ts-code-input'));
TsTest::ok('the textarea is still submitted as xml', str_contains($editPage, 'name="xml"'));

// A conflict container is what the script reveals when a save loses the race.
TsTest::ok('the editor has a conflict region', str_contains($editPage, 'data-conflict-note'));
TsTest::ok('the editor shows the save state', str_contains($editPage, 'data-save-state'));

TsTest::section('phase4 ui: FR-007 entry copy button');

$fieldPage = PageView::render(['view' => 'edit', 'id' => TemplateCatalog::idFor('user', 'kept.xml')], 'csrf-ui', $catalog, $backup, $log, $fs);
TsTest::ok('a config entry offers a copy control', str_contains($fieldPage, 'data-duplicate-entry'));
TsTest::ok('the copy control is labelled for screen readers',
    str_contains($fieldPage, 'title="Copy this entry after itself"'));
TsTest::ok('reordering is still available as buttons (drag is not the only path)',
    str_contains($fieldPage, 'data-move="up"') && str_contains($fieldPage, 'data-move="down"'));
TsTest::ok('a config entry is draggable', str_contains($fieldPage, 'draggable="true"'));
TsTest::ok('the drag handle is hidden from assistive tech',
    str_contains($fieldPage, 'class="ts-drag-handle"') && str_contains($fieldPage, 'aria-hidden="true"'));
$lockedPage = PageView::render(['view' => 'edit', 'id' => TemplateCatalog::idFor('user', 'kept.xml')], null, $catalog, $backup, $log, $fs);
TsTest::ok('without a CSRF token the reorder buttons are disabled',
    preg_match('/data-move="up"[^>]*disabled/', $lockedPage) === 1
    && preg_match('/data-remove-entry[^>]*disabled/', $lockedPage) === 1);

TsTest::section('phase4 ui: FR-017 settings panels');

$settingsPage = PageView::render(['view' => 'settings'], 'csrf-ui', $catalog, $backup, $log, $fs);
TsTest::ok('the settings page has an appdata path field',
    str_contains($settingsPage, 'id="ts-appdata-path"') && str_contains($settingsPage, 'name="defaultAppdataPath"'));
TsTest::ok('the settings page has a strictness selector', str_contains($settingsPage, 'name="validationProfile"'));
TsTest::ok('the settings page has a backup location selector',
    str_contains($settingsPage, 'id="ts-backup-location-select"') && str_contains($settingsPage, 'name="location"'));
TsTest::ok('both backup locations are named with their real path',
    str_contains($settingsPage, '/boot/config/plugins/template-studio/backups')
    && str_contains($settingsPage, '/mnt/user/appdata/template-studio/backups'));
TsTest::ok('the move is confirmed before it runs',
    str_contains($settingsPage, 'data-action="backup-location-move"')
    && str_contains($settingsPage, 'data-action="backup-location-preview"'));
TsTest::ok('the panel states the move is copy-then-verify-then-delete',
    str_contains($settingsPage, 're-reads each file to verify it'));

// Hierarchy: four titled groups, so the page reads as four decisions rather
// than eight identical form sections. The validation controls share one group
// because strictness and the extra layers are one decision.
TsTest::ok('the settings page is split into titled groups',
    substr_count($settingsPage, 'ts-settings-group') >= 4
    && str_contains($settingsPage, 'ts-settings-title'));
TsTest::ok('strictness and the layers share one validation group',
    str_contains($settingsPage, 'id="ts-validation-settings"')
    && str_contains($settingsPage, 'name="validationProfile"')
    && str_contains($settingsPage, 'name="xmlSyntax"'));
TsTest::ok('the validation group explains how strictness and layers differ',
    str_contains($settingsPage, 'in addition to the main check'));
TsTest::ok('the profile is not offered a second time under the template defaults',
    substr_count($settingsPage, 'name="validationProfile"') === 1);
TsTest::ok('each layer carries a one-line reason',
    str_contains($settingsPage, 'ts-check-hint'));

// The appdata prefix reaches the starter XML of a new template.
(new \TemplateStudio\Service\SettingsStore($fs))->save(['defaultAppdataPath' => '/mnt/cache/appdata']);
$newPage = PageView::render(['view' => 'new', 'mode' => 'manual'], 'csrf-ui', $catalog, $backup, $log, $fs);
// The starter lives inside a <textarea>, so its quotes are entity-escaped in
// the served HTML; the assertion has to read it the way the browser will.
TsTest::ok('a new template prefills the configured appdata prefix',
    str_contains($newPage, 'Default=&quot;/mnt/cache/appdata/my-container&quot;'));
TsTest::ok('a new template keeps the rest of the starter intact',
    str_contains($newPage, '&lt;Name&gt;my-container&lt;/Name&gt;')
    && str_contains($newPage, '&lt;Network&gt;bridge&lt;/Network&gt;'));

TsTest::section('phase4 ui: shipped script and styles');

$script = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js');
$styles = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/css/app.css');

TsTest::ok('the highlighter escapes before it paints',
    str_contains($script, "function escapeXmlText")
    && str_contains($script, ".replace(/&/g, '&amp;')")
    && str_contains($script, "out += '<span class=\"' + cls + '\">' + escapeXmlText(token)"));
// The only assignment to the painted layer's innerHTML must be the
// highlighter, which escapes first; anything else would be a raw-text sink.
preg_match_all('/highlight\.innerHTML\s*=\s*([^;]+);/', $script, $sinks);
TsTest::ok('highlighting is the only writer of the painted layer',
    $sinks[1] !== [] && count(array_filter($sinks[1], static fn(string $rhs): bool => !str_contains($rhs, 'highlightXml'))) === 0);
TsTest::ok('line numbers follow the document', str_contains($script, 'gutter.textContent = numbers'));

// The editor's glyphs are transparent and the theme paints a focused textarea,
// so the transparent background has to be re-asserted or the painted text is
// hidden exactly while the user is typing.
TsTest::ok('the code input stays transparent when focused',
    str_contains($styles, 'background-color: transparent !important')
    && str_contains($script, 'function setValue(next)'));
TsTest::ok('programmatic value changes repaint the layer',
    str_contains($script, 'target.setValue(formatted)'));
// One XML display for the editor, both previews and the diff: the block is
// emitted by src/Ui/XmlView.php and painted by one script function, so the
// four callers cannot drift apart.
TsTest::ok('previews render with a line-number gutter',
    str_contains($settingsPage, 'ts-xmlbox')
    && str_contains($script, 'function paintXmlBlock')
    && str_contains($editPage, 'ts-xmlbox-gutter'));
TsTest::ok('the painted layer scrolls with the textarea',
    str_contains($script, 'highlight.style.transform')
    && str_contains($script, 'gutter.style.transform'));
TsTest::ok('a finding can jump to its line',
    str_contains($script, 'function jumpToLine') && str_contains($script, 'data-line-jump'));
TsTest::ok('unsaved edits are guarded on navigation',
    str_contains($script, "window.addEventListener('beforeunload'"));
TsTest::ok('a conflict is handled separately from a failure',
    str_contains($script, 'function handleConflict') && str_contains($script, 'REVISION_CONFLICT'));
TsTest::ok('conflict state blocks a blind retry then offers a reload',
    str_contains($script, 'data-conflict-reload') && str_contains($script, 'window.location.reload()'));
TsTest::ok('drag reorder reuses the same commit path as the buttons',
    str_contains($script, 'function initDragReorder') && str_contains($script, "list.addEventListener('dragstart'"));
TsTest::ok('drag is refused for a card that is not yet saved',
    str_contains($script, 'entry.hasAttribute(\'data-removed-entry\')'));
TsTest::ok('the transparent-input technique is styled',
    str_contains($styles, '.ts-code-input') && str_contains($styles, 'caret-color:')
    && str_contains($styles, 'color: transparent'));
TsTest::ok('token colours are defined for every construct',
    str_contains($styles, '.ts-xml-tag') && str_contains($styles, '.ts-xml-comment')
    && str_contains($styles, '.ts-xml-cdata') && str_contains($styles, '.ts-xml-pi'));
TsTest::ok('the conflict state has its own colour, not the error one',
    str_contains($styles, '.ts-save-state-conflict') && str_contains($styles, '.ts-save-state-failed'));
TsTest::ok('the drag state is styled', str_contains($styles, '.ts-config-dragging'));

/* ====================================================================== *
 * Import plan — the two defects only a real browser showed
 *
 * Both were found on a 7.4.1 device with a real archive, after the structural
 * assertions above had all passed: the markup was correct and the panel was
 * still wrong to use. They are pinned here so a stylesheet or script edit
 * elsewhere cannot quietly bring them back.
 * ====================================================================== */

TsTest::section('phase4 ui: import plan toolbar');

// 1. The filter box had no visible hint. It has no <label> — it sits in the
//    batch toolbar beside a checkbox — so without a hint it renders as an empty
//    rectangle and a sighted user cannot tell what it filters.
TsTest::ok('the import filter carries a visible hint',
    str_contains($script, "search.setAttribute('placeholder'"));
TsTest::ok('the import filter is described for assistive technology',
    str_contains($script, "search.setAttribute('aria-label'"));
// The label was written twice and the second write silently won. One
// assignment per attribute is the contract, not "the attribute exists".
preg_match_all("/search\\.setAttribute\\('aria-label',/", $script, $ariaLabels);
TsTest::eq('the filter\'s accessible name is assigned exactly once', 1, count($ariaLabels[0]));
TsTest::ok('the description says what it filters by',
    str_contains($script, 'Filter templates by name or file'));

// 2. The wrapper around the input was unsized, so the input's own
//    `flex: 1 1 260px` applied to nothing and it collapsed to a stub.
TsTest::ok('the filter wrapper can grow',
    str_contains($styles, '.ts-import-search') && str_contains($styles, 'flex: 1 1 260px'));
TsTest::ok('the filter wrapper is what the script tags',
    str_contains($script, "'ts-inline-row ts-import-search'"));

// 3. Filtering searched the template <Name> and re-searched the row identity.
//    The filename is now its own attribute, so the file the user picked is
//    findable even when the template name is empty.
TsTest::ok('the row exposes the filename for filtering',
    str_contains($script, "tr.setAttribute('data-import-file'"));
TsTest::ok('the filter searches name and filename',
    str_contains($script, "row.getAttribute('data-import-file')")
    && str_contains($script, "row.getAttribute('data-import-name')"));
TsTest::ok('a missing attribute cannot break the filter',
    str_contains($script, "(row.getAttribute('data-import-name') || '')"));

// 4. The chooser's five cards are one row at panel width. It shipped as 4+1
//    because the grid was `auto-fit`; the count is the contract.
TsTest::ok('the mode grid declares five explicit columns',
    str_contains($styles, 'grid-template-columns: repeat(5, minmax(0, 1fr))'));
TsTest::ok('the mode grid collapses at a stated breakpoint',
    str_contains($styles, '@media (max-width: 1020px)')
    && str_contains($styles, 'repeat(3, minmax(0, 1fr))'));
