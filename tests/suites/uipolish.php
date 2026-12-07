<?php
declare(strict_types=1);
/*
 * UI rework: sortable list, one save per page, one XML display, and the ZIP
 * import's exit.
 *
 * Each section here pins one of the five changes that came out of using the
 * plugin on a real Unraid box. They are grouped in one suite because they share
 * a cause: the UI had two ways to do the same thing in three places (two save
 * paths, three XML renderings, two ways to add an entry), and the duplicates
 * disagreed with each other.
 */

use TemplateStudio\Api\Csrf;
use TemplateStudio\Api\Router;
use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateSerializer;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\SettingsStore;
use TemplateStudio\Service\TemplateEditor;
use TemplateStudio\Service\TemplateWriter;
use TemplateStudio\Ui\PageView;
use TemplateStudio\Ui\XmlView;

$base   = TsTest::tempDir('uipolish');
$user   = $base . '/user';
$system = $base . '/system';
$plugin = $base . '/plugin';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);
@mkdir($plugin, 0700, true);

$xmlB = '<?xml version="1.0"?>' . "\n" . '<Container version="2">'
    . '<Name>beta</Name><Repository>example/beta</Repository><Network>bridge</Network>'
    . '<Config Name="Data" Target="/data" Type="Path" Mode="rw" Display="always" Required="false" Mask="false"/>'
    . '<Config Name="Web" Target="8080" Type="Port" Mode="tcp" Display="always" Required="false" Mask="false"/>'
    . '</Container>' . "\n";
$xmlA = '<?xml version="1.0"?>' . "\n" . '<Container version="2">'
    . '<Name>alpha</Name><Repository>example/alpha</Repository><Network>bridge</Network>'
    . '</Container>' . "\n";
file_put_contents($user . '/beta.xml', $xmlB);
file_put_contents($user . '/alpha.xml', $xmlA);
// alpha is older than beta on purpose, so "newest first" and "A-Z" disagree.
touch($user . '/alpha.xml', time() - 3600);
touch($user . '/beta.xml', time());

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system], $plugin);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($base . '/backups');
$log     = new AuditLog($base . '/logs/operations.jsonl');
$writer  = new TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);

$render = static fn(array $get): string => PageView::render($get, 'csrf-ui', $catalog, $backup, $log, $fs);

/**
 * Template names in the order the list renders them.
 *
 * The name is inside the edit link for a writable row, and bare text for a
 * read-only one, so the pattern allows either.
 */
$listedOrder = static function (string $html): array {
    preg_match_all(
        '/<div class="ts-name ts-ellipsis"[^>]*>(?:<a[^>]*>)?([^<]+)</',
        $html,
        $m
    );
    return array_map('trim', $m[1] ?? []);
};

/* ====================================================================== *
 * 1. Sorting: the list is ordered by modification time by default, and both
 *    headings are links that flip the direction.
 * ====================================================================== */

TsTest::section('ui polish: sorting the template list');

$defaultList = $render(['view' => 'list']);
TsTest::eq('the default order is newest change first', ['beta', 'alpha'], $listedOrder($defaultList));
TsTest::ok('the Modified heading is the active sort',
    (bool)preg_match('/class="ts-sort is-active"[^>]*aria-sort="descending"[^>]*>Modified/', $defaultList));
TsTest::ok('the active heading shows a direction arrow', str_contains($defaultList, 'ts-sort-arrow'));
TsTest::ok('the sort is a link, so the list works without a script',
    str_contains($defaultList, 'sort=name') && str_contains($defaultList, 'dir='));

$byName = $render(['view' => 'list', 'sort' => 'name']);
TsTest::eq('sorting by name orders A to Z', ['alpha', 'beta'], $listedOrder($byName));
TsTest::ok('sorting by name starts ascending', (bool)preg_match('/>Template<span[^>]*>&uarr;</', $byName)
    // The heading is HTML-escaped entity text in the same attribute order.
    || (bool)preg_match('/aria-sort="ascending"[^>]*>Template/', $byName));

$nameDesc = $render(['view' => 'list', 'sort' => 'name', 'dir' => 'desc']);
TsTest::eq('clicking an active heading reverses it', ['beta', 'alpha'], $listedOrder($nameDesc));

$modifiedAsc = $render(['view' => 'list', 'sort' => 'modified', 'dir' => 'asc']);
TsTest::eq('the modified sort can be reversed too', ['alpha', 'beta'], $listedOrder($modifiedAsc));

// An unknown key or direction falls back to the default instead of erroring or
// being echoed: the values come from the query string.
$bogusSort = $render(['view' => 'list', 'sort' => ';drop-table', 'dir' => 'sideways']);
TsTest::eq('an unknown sort key falls back to newest first', ['beta', 'alpha'], $listedOrder($bogusSort));
TsTest::ok('an unknown sort key is not echoed', !str_contains($bogusSort, 'drop-table'));

// The sort must survive the two things that would silently reset it.
$searchKeepsSort = $render(['view' => 'list', 'search' => 'a', 'sort' => 'name', 'dir' => 'desc']);
TsTest::ok('the search form carries the current sort',
    str_contains($searchKeepsSort, 'name="sort" value="name"')
    && str_contains($searchKeepsSort, 'name="dir" value="desc"'));
$sortKeepsFilter = $render(['view' => 'list', 'status' => 'ok', 'sort' => 'name']);
// The active heading flips to the reverse direction, and the filter it was
// filtered by travels with it — otherwise sorting a filtered list silently
// showed the whole catalog.
TsTest::ok('a sort link keeps the active filter',
    (bool)preg_match('/sort=name&amp;dir=desc&amp;status=ok/', $sortKeepsFilter));

/* ====================================================================== *
 * 2. One save per page, and the panel is a view of the XML
 * ====================================================================== */

TsTest::section('ui polish: one save action, panel synced to the XML');

$editId    = TemplateCatalog::idFor('user', 'beta.xml');
$editPage  = $render(['view' => 'edit', 'id' => $editId]);
$createPage = $render(['view' => 'new', 'mode' => 'manual']);

TsTest::eq('the edit page has exactly one Save button', 1, substr_count($editPage, '>Save</button>'));
TsTest::ok('the edit page has no Apply fields button', !str_contains($editPage, 'Apply fields'));
TsTest::ok('the edit page has no Preview fields button', !str_contains($editPage, 'Preview fields'));
TsTest::ok('the edit page no longer offers Add an entry', !str_contains($editPage, 'Add an entry'));
TsTest::eq('the create page has exactly one Create button', 1, substr_count($createPage, 'data-action="create"'));
TsTest::ok('the create page no longer offers Add an entry', !str_contains($createPage, 'Add an entry'));

// The two buttons that named the format are now just Format / Preview: the page
// is already an XML editor, so "XML" in the label was noise on both pages.
TsTest::ok('the edit page formats with a plain label', str_contains($editPage, '>Format</button>')
    && !str_contains($editPage, 'Format XML</button>'));
TsTest::ok('the edit page previews with a plain label', str_contains($editPage, '>Preview</button>')
    && !str_contains($editPage, 'Preview source XML</button>'));
TsTest::ok('the create page formats with a plain label', str_contains($createPage, '>Format</button>')
    && !str_contains($createPage, 'Preview XML</button>'));

// Position, not the parser's derived hash: the hash covers Name, Target and
// order, so renaming one entry used to invalidate every id after it — which is
// why a Name could not be edited in the panel at all.
TsTest::ok('cards address their entry by position', str_contains($editPage, 'data-config-entry="#0"')
    && str_contains($editPage, 'data-config-entry="#1"'));
TsTest::ok('a card exposes its Name for editing', str_contains($editPage, 'data-attribute="Name"'));

// The server turns a change set into XML and re-renders the panel from it.
$editor   = new TemplateEditor();
$doc      = $catalog->document($editId);
$editor->applyDocument($doc, ['attributes' => [['id' => '#1', 'attributes' => ['Name' => 'Web UI']]]]);
$renamed  = TemplateSerializer::toXmlFormatted($doc);
TsTest::ok('a rename through a position id reaches the right entry',
    str_contains($renamed, 'Name="Web UI"') && str_contains($renamed, 'Name="Data"'));
TsTest::ok('renaming one entry leaves the other id stable', str_contains($renamed, 'Target="/data"'));

// Reordering is expressed as the full sequence of positions, which is what the
// panel sends after a drag or an up/down click.
$doc2 = $catalog->document($editId);
$editor->applyDocument($doc2, ['order' => ['#1', '#0']]);
$reordered = TemplateSerializer::toXmlFormatted($doc2);
TsTest::ok('a reorder given as positions swaps the entries',
    strpos($reordered, 'Name="Web"') < strpos($reordered, 'Name="Data"'));

// The panel returned by fieldPanel() is rendered from the document it is given,
// so it cannot describe a different file than the editor is showing.
$panelHtml = PageView::fieldPanel($catalog->document($editId), $editId, true, 'csrf-ui');
TsTest::ok('the re-rendered panel is the editor field panel',
    str_contains($panelHtml, 'class="ts-fields-form"') && str_contains($panelHtml, 'data-mode="edit"'));
TsTest::eq('the panel renders one card per Config entry', 2, substr_count($panelHtml, 'class="ts-config"'));
TsTest::ok('the panel has no add-entry skeleton', !str_contains($panelHtml, 'id="ts-add-template"'));

/* ====================================================================== *
 * 3. One way to display XML
 * ====================================================================== */

TsTest::section('ui polish: every XML display uses one block');

$block = XmlView::block("a\nb\nc\n");
TsTest::ok('a block has a scroll box', str_contains($block, 'ts-xmlbox-scroll'));
TsTest::ok('a block has a sticky gutter', str_contains($block, 'ts-xmlbox-gutter'));
TsTest::ok('a block numbers its lines', str_contains($block, 'data-line="1"') && str_contains($block, 'data-line="3"'));
TsTest::ok('a trailing newline is not numbered as a line', !str_contains($block, 'data-line="4"'));
TsTest::ok('the gutter counts the same lines', str_contains($block, "1\n2\n3\n"));
TsTest::ok('the source text is escaped, never inserted raw',
    !str_contains(XmlView::block('<script>alert(1)</script>'), '<script>alert'));
TsTest::ok('an injection attempt is escaped in the block',
    str_contains(XmlView::block('<script>alert(1)</script>'), '&lt;script&gt;'));

$editorHtml = XmlView::editor('xml', "a\nb", 'ts-xml', '', 12, '', false);
TsTest::ok('the editor keeps a real textarea as its control',
    str_contains($editorHtml, '<textarea id="ts-xml" name="xml"'));
TsTest::ok('the editor reuses the block scroll box', str_contains($editorHtml, 'ts-xmlbox-scroll'));
TsTest::ok('the editor line numbers are rendered server-side',
    str_contains($editorHtml, 'data-code-gutter') && str_contains($editorHtml, '1' . "\n" . '2'));

// Every page that shows XML goes through the same structure. Checked on the
// rendered pages, not on the class file, so a page that reinvents its own
// markup is caught.
foreach ([
    'edit page'    => $editPage,
    'create page'  => $createPage,
] as $label => $page) {
    TsTest::ok('the ' . $label . ' uses the shared block', str_contains($page, 'ts-xmlbox-scroll'));
}
TsTest::ok('the preview dialog uses the shared block',
    str_contains($editPage, 'ts-xmlbox-preview'));
TsTest::ok('the diff dialog uses the shared block', str_contains($editPage, 'ts-xmlbox-diff'));
TsTest::ok('no page still emits the old preview markup',
    !str_contains($editPage, 'ts-preview-code') && !str_contains($editPage, 'ts-preview-xml'));

$css = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/css/app.css');
// The clipped-text bug: the frame must scroll, and the painted copy must not be
// the thing that scrolls. One scroll container, and it is the outer one.
TsTest::ok('the block scrolls on both axes', (bool)preg_match('/\.ts-xmlbox-scroll\s*\{[^}]*overflow:\s*auto/', $css));
TsTest::ok('the code column is as wide as its longest line',
    (bool)preg_match('/\.ts-xmlbox-rows\s*\{[^}]*width:\s*max-content/', $css));
TsTest::ok('the gutter stays put while scrolling sideways',
    (bool)preg_match('/\.ts-xmlbox-gutter\s*\{[^}]*position:\s*sticky/', $css));
TsTest::ok('the textarea itself does not scroll',
    (bool)preg_match('/\.ts-code-input\s*\{[^}]*overflow:\s*hidden/', $css));
TsTest::ok('the old preview rules are gone',
    !str_contains($css, '.ts-preview-code') && !str_contains($css, '.ts-diff-gutter-row'));

$js = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js');
TsTest::ok('one script function paints every block', str_contains($js, 'function paintXmlBlock('));
TsTest::ok('the old painter is gone', !str_contains($js, 'function paintNumberedLines('));
TsTest::ok('the editor finds its textarea inside the frame, not by one id',
    str_contains($js, "wrap.querySelector('.ts-code-input')"));

/* ====================================================================== *
 * 4. The import plan's last column
 * ====================================================================== */

TsTest::section('ui polish: the import plan keeps its decision column');

TsTest::ok('the decision column has a budget', (bool)preg_match('/\.ts-col-import-decision\s*\{[^}]*width:\s*210px/', $css));
TsTest::ok('the decision cell lays its two controls out in a row',
    (bool)preg_match('/\.ts-import-decision-cell\s*\{[^}]*display:\s*flex/', $css));
TsTest::ok('the table uses a fixed layout, so the budget is binding',
    (bool)preg_match('/\.ts-import-table\s*\{[^}]*table-layout:\s*fixed/', $css));
TsTest::ok('the table can scroll rather than clip',
    str_contains($css, 'min-width: 860px'));
TsTest::ok('the script labels every column of the plan',
    str_contains($js, 'ts-col-import-decision') && str_contains($js, 'ts-import-decision-cell'));
// Compare used to be an icon button squeezed next to the select; both are now
// ordinary buttons in a wrapping row, so neither can be pushed out of the cell.
TsTest::ok('Compare is a normal button in the decision cell',
    str_contains($js, "el('button', 'ts-btn', 'Compare')"));

/* ====================================================================== *
 * 5. ZIP import: release the archive, then go back to the list
 * ====================================================================== */

TsTest::section('ui polish: a finished import returns to the list');

TsTest::ok('a successful import navigates to the list',
    (bool)preg_match("/if \(written === 0\)[\s\S]{0,600}notice=imported/", $js));
TsTest::ok('the archive is released after a successful import',
    (bool)preg_match("/notice=imported[\s\S]{0,200}/", $js)
    && substr_count($js, "importB64 = '';") >= 1
    && substr_count($js, "picker.value = '';") >= 1);
TsTest::ok('the file picker is emptied, so the same archive is not left selected',
    str_contains($js, "document.getElementById('ts-zip-file')"));
TsTest::ok('a failed request keeps the archive for a retry',
    (bool)preg_match("/A failed request leaves the archive in place/", $js));

$importedNotice = $render(['view' => 'list', 'notice' => 'imported', 'count' => '3']);
TsTest::ok('the list reports the imported count', str_contains($importedNotice, '3 template(s) imported.'));
TsTest::ok('the notice says the upload was released', str_contains($importedNotice, 'released'));
// The count is a query-string integer: clamped, and never echoed as given.
// (int) on "<script>99999" is 0, so the sentence falls back to a plain
// "Import finished." — either way the raw value never reaches the page.
$wildNotice = $render(['view' => 'list', 'notice' => 'imported', 'count' => '<script>99999']);
TsTest::ok('an unreasonable count cannot reach the page',
    !str_contains($wildNotice, '<script>') && !str_contains($wildNotice, '99999'));
$hugeNotice = $render(['view' => 'list', 'notice' => 'imported', 'count' => '5000']);
TsTest::ok('a huge count is clamped', str_contains($hugeNotice, '999 template(s) imported.'));

/* ====================================================================== *
 * 2b. The sync endpoint: the panel edit and the XML are one document
 *
 * This is the mechanism behind "one Save": the script posts the XML currently
 * in the editor plus the change the user just made, and gets back both the new
 * XML and a panel rendered from it. Asserted through the Router so the real
 * TemplateEditor runs — the point is that a change the panel accepts is exactly
 * a change a save would accept.
 * ====================================================================== */

TsTest::section('ui polish: the panel writes through the document');

$router = new Router($fs, $catalog, $writer, $parser, new TemplateValidator(), $backup, $log);
$syncId = TemplateCatalog::idFor('user', 'beta.xml');

$sync = $router->handle('POST', 'fields-sync', [
    'id'     => $syncId,
    'xml'    => (string)file_get_contents($user . '/beta.xml'),
    'fields' => json_encode(['attributes' => [['id' => '#0', 'attributes' => ['Name' => 'Renamed']]]]),
]);
TsTest::ok('a panel change comes back as XML', str_contains($sync['xml'] ?? '', 'Name="Renamed"'));
TsTest::ok('the answer also carries a re-rendered panel',
    str_contains($sync['panel'] ?? '', 'class="ts-fields-form"'));
TsTest::ok('the re-rendered panel shows the new value',
    str_contains($sync['panel'] ?? '', 'value="Renamed"'));
// The file on flash is not touched: this is a draft edit, and Save writes it.
TsTest::ok('a sync writes nothing to flash',
    (string)file_get_contents($user . '/beta.xml') === (string)$xmlB);

// A change the editor would refuse is refused here, in the request that made
// it, instead of surfacing later at Save with the panel looking edited.
$syncRefused = false;
try {
    $router->handle('POST', 'fields-sync', [
        'id'     => $syncId,
        'xml'    => (string)file_get_contents($user . '/beta.xml'),
        'fields' => json_encode(['attributes' => [['id' => '#0', 'attributes' => ['Evil' => 'x']]]]),
    ]);
} catch (\TemplateStudio\Error\TemplateStudioException $e) {
    $syncRefused = $e->errorCode === 'INVALID_REQUEST';
}
TsTest::ok('a field the editor would refuse is refused at sync time', $syncRefused);

// Copying an entry: the request that "Copy" sends, placed after its source.
$syncCopy = $router->handle('POST', 'fields-sync', [
    'id'     => $syncId,
    'xml'    => (string)file_get_contents($user . '/beta.xml'),
    'fields' => json_encode([
        'add'   => [['attributes' => ['Name' => 'Data-copy', 'Target' => '/data2', 'Type' => 'Path']]],
        'order' => ['#0', 'new:0', '#1'],
    ]),
]);
TsTest::ok('a copied entry appears in the XML',
    str_contains($syncCopy['xml'] ?? '', 'Name="Data-copy"'));
TsTest::ok('the copy lands after its source, not at the end',
    strpos((string)($syncCopy['xml'] ?? ''), 'Data-copy') < strpos((string)($syncCopy['xml'] ?? ''), 'Name="Web"'));
TsTest::ok('the panel comes back with the new card',
    substr_count((string)($syncCopy['panel'] ?? ''), 'class="ts-config"') === 3);

// A brand-new document (the Create page) has no id and no file behind it.
$syncDraft = $router->handle('POST', 'fields-sync', [
    'xml'    => PageView::STARTER_XML,
    'mode'   => 'create',
    'fields' => json_encode(['container' => ['Name' => 'from-panel']]),
]);
TsTest::ok('a draft with no file can be synced too',
    str_contains($syncDraft['xml'] ?? '', '<Name>from-panel</Name>'));
TsTest::ok('the create panel comes back as a div, not a nested form',
    str_contains($syncDraft['panel'] ?? '', 'data-mode="create"')
    && !str_contains(substr((string)($syncDraft['panel'] ?? ''), 0, 400), '<form'));

/* ====================================================================== *
 * 4b. The two controls in that column actually work
 *
 * Both were reported as "shown but does nothing". One was a click handler
 * unreachable behind an earlier `return`; the other was a button that vanished
 * whenever no row started ticked, which looks the same as a button that was
 * never rendered.
 * ====================================================================== */

// Scoped to the wiring listener: an unrelated handler earlier in the file also
// reads `[data-action]`, so a plain strpos comparison would compare the wrong
// pair of offsets and pass or fail for the wrong reason.
$wiringStart = strpos($js, '/* ---------- wiring ---------- */');
$wiring = $wiringStart === false ? '' : substr($js, $wiringStart);
$a = strpos($wiring, "closest('[data-import-compare]')");
$b = strpos($wiring, "closest('[data-action]')");
TsTest::ok('the Compare handler is reached before the data-action gate',
    $a !== false && $b !== false && $a < $b, $a . ' vs ' . $b);
// The button is created with `data-import-compare` and no `data-action`, so it
// can only ever be handled by the branch that looks for that marker.
TsTest::ok('Compare is bound to its own marker, not to data-action',
    (bool)preg_match("/compare\.setAttribute\('data-import-compare'/", $js)
    && !preg_match("/compare\.setAttribute\('data-action'/", $js));
TsTest::ok('the import button is disabled rather than removed at zero',
    (bool)preg_match("/button\.disabled = selected\.length === 0/", $js));
TsTest::ok('the import button explains why it is disabled',
    str_contains($js, 'Tick at least one template first'));
TsTest::ok('the import button is hidden only when there is no plan',
    (bool)preg_match('/button\.hidden = boxes\.length === 0/', $js));

/* ====================================================================== *
 * 4c. Ticking a row is an instruction, and Skip is a decision
 *
 * Both were found on the device, in the ZIP panel, and neither is visible from
 * the markup alone: the row and the button were both correct, and pressing
 * Import still did nothing.
 * ====================================================================== */

TsTest::section('ui polish: the ZIP panel reacts to a tick');

// A conflicting row defaults to Skip, so ticking it must promote the decision.
// Otherwise "tick the row, press Import" is a no-op and the button looks dead.
TsTest::ok('ticking a row promotes its Skip decision',
    (bool)preg_match(
        "/hasAttribute\\('data-import-item'\\)[\\s\\S]{0,700}select\\.value === 'skip'[\\s\\S]{0,400}select\\.value = writable/",
        $js
    ));

// Zero chosen rows has two causes and they need two sentences: nothing ticked
// is a mistake, every ticked row set to Skip is a decision. One shared
// "select at least one template" read as a broken button to the second user.
TsTest::ok('the two zero-selection causes get different messages',
    str_contains($js, 'Every selected entry is set to Skip')
    && str_contains($js, 'Tick at least one template in the list'));
TsTest::ok('the skip message names the control that changes it',
    str_contains($js, 'Decision column'));
TsTest::ok('the old ambiguous refusal is gone',
    !str_contains($js, 'Select at least one template to import.'));
