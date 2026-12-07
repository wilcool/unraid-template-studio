<?php
declare(strict_types=1);
/*
 * Packaging contract tests.
 *
 * These four rules were discovered on a real Unraid 7.4.1 box; each one broke
 * the plugin in a way no service-level test could catch:
 *
 *   1. A .page body that starts with <?php and never closes ?> is mangled by
 *      Unraid's Markdown pass (the opening tag is HTML-escaped) unless the
 *      header sets Markdown="false".
 *   2. The WebGUI evals page bodies from dynamix/include/DefaultPageLayout,
 *      so __DIR__ inside a .page points there, not at the plugin. Use $docroot.
 *   3. `plugin remove` only runs <FILE> elements tagged Method="remove";
 *      without one, uninstall leaves the code directory behind.
 *   4. Every file under plugin/source must be embedded in the .plg, or a fresh
 *      install is missing code that works in the working tree.
 */

$pagePath  = 'plugin/source/usr/local/emhttp/plugins/template-studio/TemplateStudio.page';
$groupPath = 'plugin/source/usr/local/emhttp/plugins/template-studio/TemplateStudioGroup.page';
$plgPath   = 'plugin/template-studio.plg';

TsTest::section('packaging: page contract');

$page = (string)file_get_contents($pagePath);
$header = strstr($page, "\n---\n", true);
$group = (string)file_get_contents($groupPath);
$groupHeader = strstr($group, "\n---\n", true);

TsTest::ok('the page header exists', is_string($header) && $header !== '');
TsTest::ok('the page opts out of the Markdown pass', str_contains((string)$header, 'Markdown="false"'));
TsTest::ok('the page is a child of the Tools group page', str_contains((string)$header, 'Menu="TemplateStudioGroup"'));
TsTest::ok('the page body does not use __DIR__ (it would resolve to DefaultPageLayout)', preg_match('/__DIR__\s*\./', $page) !== 1);
TsTest::ok('the page body resolves the plugin through $docroot', str_contains($page, '$docroot'));
TsTest::ok('the page body does not serve the JSON API (the layout would wrap it)', !str_contains($page, 'Endpoint::run'));

// Unraid only draws a Tools card for a page whose header says Type="menu":
// MainContent::generatePanels() bails out otherwise. Without the group page the
// plugin has no card and its UI is evaluated at the bottom of the overview.
TsTest::ok('the group page is registered in the Tools menu', str_contains((string)$groupHeader, 'Menu="Tools"'));
TsTest::ok('the group page is a menu page (required for a card to be drawn)', str_contains((string)$groupHeader, 'Type="menu"'));
TsTest::ok('the group page opts out of the Markdown pass', str_contains((string)$groupHeader, 'Markdown="false"'));
TsTest::ok('the group page keeps a non-empty body', strlen(strstr($group, "\n---\n")) > 5);

TsTest::section('packaging: plg');

$plg = (string)file_get_contents($plgPath);

TsTest::ok('the plg declares Method="remove" so uninstall removes the code', str_contains($plg, 'Method="remove"'));
TsTest::ok('the remove block deletes the plugin directory', (bool)preg_match('/Method="remove".*?rm -rf \/usr\/local\/emhttp\/plugins\/template-studio/s', $plg));
TsTest::ok('the remove block keeps the flash state directory', !(bool)preg_match('/Method="remove".*?rm -rf \/boot\/config\/plugins\/template-studio/s', $plg));

/*
 * Flash state survives an uninstall on purpose, so it has to be removable from
 * inside the plugin instead. A `.plg` remove block cannot ask a question, and
 * deleting every backup there would destroy the only recovery path for a
 * deleted template — so the purge lives in the UI and these two guards keep it
 * from drifting out of the page or the router.
 */
$purgerSrc = (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Service/PluginDataPurger.php');
TsTest::ok('the purge service is bundled', is_file('plugin/source/usr/local/emhttp/plugins/template-studio/src/Service/PluginDataPurger.php'));
// Paths may appear only in private helpers; the public surface takes counts and
// a scope keyword, so no caller can aim the purge at a directory of its choice.
$publicSignatures = [];
preg_match_all('/public function\s+\w+\s*\(([^)]*)\)/s', $purgerSrc, $publicSignatures);
TsTest::ok('no public purge method accepts a path', !preg_grep('/\$(path|dir|root|file)\b/', $publicSignatures[1] ?? []));
TsTest::ok('the purge refuses a symlinked target', str_contains($purgerSrc, 'is_link($path)'));
TsTest::ok('the purge keeps live templates when the scope is orphans', str_contains($purgerSrc, 'SCOPE_ORPHANS') && str_contains($purgerSrc, '$this->catalog->has($id)'));
TsTest::ok('the settings page offers the purge', str_contains((string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Ui/PageView.php'), 'data-action="purge-plugin-data"'));
TsTest::ok('the purge is a confirmed POST action', str_contains((string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Api/Router.php'), "'purge-plugin-data'")
    && str_contains((string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js'), "request('purge-plugin-data'"));

$embedded = substr_count($plg, '<FILE Name=');
$sourceFiles = 0;
$binaryFiles = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('plugin/source', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }
    // A PNG cannot ride in CDATA (XML 1.0 forbids its control bytes); the icon
    // is installed from a base64 Run block instead.
    if (strtolower($file->getExtension()) === 'png') {
        $binaryFiles++;
        continue;
    }
    $sourceFiles++;
}
TsTest::eq('every text source file is embedded in the plg', $sourceFiles, $embedded);
TsTest::ok('the binary icon is installed by its own block', $binaryFiles === 1
    && str_contains($plg, 'base64 -d > /usr/local/emhttp/plugins/template-studio/images/template-studio.png'));

TsTest::ok('the plg has no CDATA terminator inside embedded files', !str_contains($plg, ']]></INLINE>]]'));

TsTest::section('packaging: no absolute local paths');

foreach (glob('plugin/source/usr/local/emhttp/plugins/template-studio/src/*/*.php') ?: [] as $file) {
    TsTest::ok(
        'no hard-coded drive path in ' . basename($file),
        !preg_match('/[A-Za-z]:\\\\\\\\Workspace/', (string)file_get_contents($file))
    );
}

/*
 * Internal links must be absolute.
 *
 * Unraid installs a global click handler on `a`
 * (dynamix/include/DefaultPageLayout/BodyInlineJS.php) that runs
 * `new URL(href)`. A query-only href such as "?view=list" throws there, fails
 * the "internal links start with /" escape, and is treated as an external
 * link: a sweet-alert, then window.open. Users see a popup window instead of
 * in-page navigation. Verified on hardware.
 */
TsTest::section('packaging: internal links are absolute');

$uiPath = 'plugin/source/usr/local/emhttp/plugins/template-studio/src/Ui/PageView.php';
$ui = (string)file_get_contents($uiPath);
$js = (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js');
$css = (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/assets/css/app.css');
$config = (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Config.php');
$writer = (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Service/TemplateWriter.php');

TsTest::ok('no query-only href is emitted', !preg_match('/href="\?/', $ui));
TsTest::ok('the URL helper prefixes the page path', str_contains($ui, 'Config::PAGE_PATH'));
TsTest::ok('JS navigation uses an absolute path', !preg_match("/location\\.href\\s*=\\s*'\\?/", $js));
TsTest::ok('the page path starts with a slash', str_contains($config, "PAGE_PATH = '/Tools/TemplateStudio'"));
TsTest::ok('the page references same-origin cacheable CSS', str_contains($ui, 'Config::ASSET_PATH') && str_contains($config, "ASSET_PATH = '/plugins/template-studio/assets'"));
TsTest::ok('the page fingerprints assets for cache invalidation', str_contains($ui, "hash_file('sha256'") && str_contains($ui, 'substr($cssHash, 0, 16)'));
TsTest::ok('rendered page does not inline the bundled assets', !str_contains($ui, "'<style>' . $css") && !str_contains($ui, "'<script>' . $js"));
TsTest::ok('apply reuses the verified temporary document for its response model',
    str_contains($writer, '$this->verifier($profile, $entry[\'origin\'], $entry[\'filename\'], $current[\'revision\'], false, $modelCallback)')
    && str_contains($writer, '$validatedDocument->toModel(true)')
    && !str_contains($writer, '$this->parser->parseString($formattedXml'));
// The history is a history of the document, not of the form: each step stores
// the XML it produced, and undoing writes that XML back and re-renders the
// panel from it. A history of form markup could restore a card list that no
// longer matched the textarea.
TsTest::ok('field drafts have bounded undo/redo history', str_contains($js, 'fieldHistoryLimit = 50')
    && str_contains($js, 'function undoFields()') && str_contains($js, 'function redoFields()')
    && str_contains($js, 'function restoreDocument(previous)'));
TsTest::ok('field type changes update only the property presentation', str_contains($js, 'function refreshTypeFields(card)')
    && str_contains($js, 'field.hidden = !!type'));

/*
 * The API cannot be served by the page URL.
 *
 * nginx routes every "/Tools/..." request to webGui/template.php, which writes
 * the entire page layout before the page body is evaluated. A JSON envelope
 * built there reaches the browser inside an HTML document, so
 * response.json() throws and every button reports "Network or server error" —
 * which is exactly what happened on hardware. api.php is handed straight to
 * php-fpm with no layout, so the envelope is the whole body.
 *
 * The second rule: Unraid's auto-prepended local_prepend.php validates the
 * csrf_token POST field and then unsets it, so the endpoint has nothing left
 * to re-verify. The UI sends a second copy in X-TS-CSRF.
 */
TsTest::section('packaging: API transport');

$csrf = (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Api/Csrf.php');

TsTest::ok('the API path is a direct plugin script', str_contains($config, "API_PATH = '/plugins/template-studio/api.php'"));
TsTest::ok('the page hands the API path to the script', str_contains($ui, 'data-api="'));
TsTest::ok('JS takes the API path from the page', str_contains($js, "getAttribute('data-api')"));
TsTest::ok('JS never posts the API call to the page URL', !str_contains($js, 'format=json'));
TsTest::ok('JS sends the CSRF token in its own header too', str_contains($js, 'X-TS-CSRF'));
TsTest::ok('the endpoint reads that header first', str_contains($csrf, 'HTTP_X_TS_CSRF'));
TsTest::ok('the download link uses the API path', str_contains($ui, 'Config::API_PATH . \'?action=export'));

/*
 * The plugin row and the Tools card both fall back to a generic icon unless
 * the .plg names a PNG that exists at plugins/<name>/images/<icon>. The list
 * showed the default puzzle piece with no icon attribute at all.
 */
TsTest::section('packaging: plugin icon');

TsTest::ok('the plg names a png icon', (bool)preg_match('/<PLUGIN[^>]*icon="template-studio\.png"/s', $plg));
TsTest::ok('the icon ships with the plugin', is_file('plugin/source/usr/local/emhttp/plugins/template-studio/images/template-studio.png'));
TsTest::ok('the Tools card uses the same icon', str_contains(
    (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/TemplateStudioGroup.page'),
    'Icon="template-studio.png"'
));
$png = (string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/images/template-studio.png');
TsTest::ok('the icon is a real PNG at 128x128', str_starts_with($png, "\x89PNG\r\n\x1a\n")
    && str_contains($png, "IHDR") && substr($png, 16, 8) === pack('N2', 128, 128));

/*
 * Times are stored as UTC ISO-8601 and displayed in the server's timezone.
 * Rendering the stored string with a literal " UTC" suffix showed the wrong
 * clock on every server that is not set to UTC, which is nearly all of them.
 */
TsTest::section('packaging: local time');

TsTest::ok('the view renders times through date(), not gmdate()', str_contains($ui, "date('Y-m-d H:i'") && !str_contains($ui, 'gmdate('));
TsTest::ok('no column or value is hard-coded to UTC', !str_contains($ui, '(UTC)') && !str_contains($ui, "' UTC'"));

// The plg "launch" attribute must point at the same URL the card uses, and
// must not contain a space: it lands in an href unescaped.
$launch = [];
preg_match('/<!ENTITY launch\s+"([^"]*)">/', $plg, $launch);
TsTest::eq('the plg launch target is the page path without a space', 'Tools/TemplateStudio', $launch[1] ?? '');

TsTest::section('packaging: confirmations stay in the page');

TsTest::ok('no browser confirm() is used', !str_contains($js, 'window.confirm'));
// A copied entry travels as `{attributes: {...}}`, which is what the server's
// TemplateEditor reads; sending the attributes at the top level produced
// "A new Config needs a Name and a Target" for a card that had both.
TsTest::ok('a copied entry is sent as an attribute object',
    str_contains($js, 'add: [{ attributes: attributes }]'));
// There is no separate "apply" any more: the panel writes into the source and
// Save persists it, so the only post-save notice left is the restore one.
TsTest::ok('restore reports through a notice instead of a reload',
    str_contains($js, 'notice=restored'));
TsTest::ok('the panel edits land in the editor, not in a second save call',
    str_contains($js, "request('fields-sync'"));
TsTest::ok('save returns to the list', str_contains($js, "go('?view=list&notice=saved')"));
TsTest::ok('the preview dialog is width-capped', str_contains($css, '.ts-dialog-wide')
    && str_contains($css, 'max-width: 920px'));
// The preview dialog is a read-only view of the XML: it cannot write, so it has
// no apply button — the only way to save is Save.
TsTest::ok('the preview dialog is read-only', str_contains($ui, 'data-preview-close')
    && !str_contains($ui, 'data-preview-apply'));
TsTest::ok('the shell renders an in-page dialog', str_contains($ui, 'id="ts-dialog"'));
TsTest::ok('the dialog uses a method="dialog" form', str_contains($ui, 'method="dialog"'));

TsTest::section('packaging: plugin status and duplicate');

// "Not Available" in the Plugins status column came from the .plg having no
// pluginURL: Unraid cannot compare versions (or check for updates) without a
// URL to fetch the published PLG from.
TsTest::ok('the plg publishes a pluginURL for update checks', (bool)preg_match('/<PLUGIN[^>]*pluginURL="https:\/\/raw\.githubusercontent\.com\/wilcool\/unraid-template-studio\/main\/plugin\/template-studio\.plg"/s', $plg));

// Duplicate lets the user rename the copy's container name in an in-page
// dialog before the request goes out (no browser prompt()).
TsTest::ok('the shell renders a rename dialog for duplicate', str_contains($ui, 'id="ts-rename-dialog"'));
TsTest::ok('the rename dialog carries a name input', str_contains($ui, 'id="ts-rename-name"'));
TsTest::ok('duplicate reads the editable name and sends it', str_contains($js, 'params.name = name'));
TsTest::ok('duplicate still works without <dialog> (fallback)', str_contains($js, "request('duplicate'"));

// The WebUI field suggests the documented placeholder.
TsTest::ok('the WebUI field shows the http://[IP]:[PORT:8080] placeholder', str_contains($ui, 'http://[IP]:[PORT:8080]'));

// Source XML has no separate Validate button: Save validates before writing,
// and a Preview button validates + shows the indented XML without writing.
TsTest::ok('the source editor drops the Validate button', !str_contains($ui, 'data-action="validate"'));
TsTest::ok('the source editor offers a Preview button', str_contains($ui, 'data-action="source-preview"'));
TsTest::ok('the shell renders a source preview dialog', str_contains($ui, 'id="ts-source-preview-dialog"'));
TsTest::ok('the source preview asks for validation', str_contains($js, "request('validate'"));

TsTest::section('packaging: paging and display names');

TsTest::ok('the page size is a fixed constant', str_contains($config, 'PAGE_SIZE'));
TsTest::ok('the list view paginates with a pager', str_contains($ui, 'self::pagerHtml'));
TsTest::ok('the activity panel is paged independently', str_contains($ui, "'activity'"));
TsTest::ok('the pager renders Previous/Next links', str_contains($ui, 'Previous') && str_contains($ui, 'Next'));
TsTest::ok('row actions wrap two per row', str_contains($css, '.ts-row-actions')
    && str_contains($css, 'grid-template-columns: repeat(2, minmax(0, 1fr))'));
TsTest::ok('the status word is spaced from the warn badge', str_contains($css, '.ts-status') && str_contains($css, 'margin-right: 8px'));

TsTest::section('packaging: display name drops the my- prefix');

// my-mi-gpt-copy.xml should read "mi-gpt-copy", not "mi-gpt" (the stale
// <Name> left behind by an earlier duplicate).
TsTest::ok('the catalog derives a de-prefixed display name', str_contains((string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Catalog/TemplateCatalog.php'), 'displayName'));
TsTest::ok('the list row reads the display name field', str_contains($ui, 'displayName'));
TsTest::ok('a duplicate without an explicit name re-derives the container name', str_contains((string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Service/TemplateWriter.php'), "preg_replace('/\\.xml\$/i'")
    && str_contains((string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Service/TemplateWriter.php'), "preg_replace('/^my-/i'"));

/*
 * List usability round (long-text truncation, New button, origin casing,
 * batch-delete confirmation list, editor button consolidation, compare-as-
 * select, XML formatting, recovery paging).
 */
TsTest::section('packaging: list usability round');

// Long repository/filename values must truncate with an ellipsis and expose
// the full string on hover, instead of stretching the column and squeezing
// the row actions out of shape.
TsTest::ok('long values truncate via an ellipsis class', str_contains($css, '.ts-ellipsis') && str_contains($css, 'text-overflow: ellipsis'));
TsTest::ok('the list uses fixed table layout so widths are binding', str_contains($css, '.ts-table-list') && str_contains($css, 'table-layout: fixed'));
TsTest::ok('the repository cell exposes the full value on hover', str_contains($ui, 'title='));
// Origin is rendered uppercase (USER/SYSTEM) in the list column.
TsTest::ok('the origin column value is uppercased', str_contains($ui, 'strtoupper'));
// The toolbar button is a single word "New" with a native-style class.
TsTest::ok('the toolbar button is labelled New', str_contains($ui, '">New</a>'));
TsTest::ok('the New button uses a native-styled class', str_contains($ui, 'ts-btn-new') && str_contains($css, '.ts-btn-new'));
// The editor keeps a focused action row: Save / Format XML / Preview /
// Advanced validation / Compare, with Duplicate and Download left to the list.
// (Duplicate/Download still exist in listRow; the edit-view HTML is asserted
// separately in the dev harness ts-phase2.php, which renders the editor.)
TsTest::ok('the editor offers a Format XML action', str_contains($ui, 'data-action="format-xml"'));
TsTest::ok('Compare is a native select, not a datalist', str_contains($ui, '<select class="ts-input ts-compare-select"') && !str_contains($ui, '<datalist id='));
// The Add Template page is a chooser of five cards; each mode then renders one
// bordered panel. A mode page shows exactly one thing, so a collapsible
// <details> there would offer to hide the only content on the page.
TsTest::ok('the Add Template page is a card chooser', str_contains($ui, 'class="ts-mode-grid"') && str_contains($css, '.ts-mode-grid'));
TsTest::ok('a mode page renders one panel', str_contains($ui, 'class="ts-panel-body"') && str_contains($css, '.ts-panel-body'));
// Recovery (deleted templates) is paginated like the list and activity.
TsTest::ok('the recovery panel paginates', str_contains($ui, "'recovery'"));
// Batch delete confirmation lists names instead of joining them into one string.
TsTest::ok('the confirm dialog renders a name list', str_contains($js, 'options.list') && str_contains($js, "createElement('li')"));

/*
 * Follow-up polish round: theme-correct buttons, centred repository, 10-row
 * panels, and a quieter advanced-validation summary.
 */
TsTest::section('packaging: follow-up polish');

// The accent button must reuse the SAME theme variables the native WebGUI
// button uses (--button-border / --button-text-color / --button-background /
// --button-background-size), not --brand-red/orange: the native button is a
// red→orange gradient outline in white/black but a plain grey outline in
// gray/azure, and only the --button-* variables capture that per-theme switch.
TsTest::ok('the accent button reuses the native button theme variables',
    str_contains($css, 'var(--button-border)')
    && str_contains($css, 'var(--button-text-color)')
    && str_contains($css, 'var(--button-background)')
    && str_contains($css, 'var(--button-background-size)'));
TsTest::ok('the accent button applies the native uppercase treatment', str_contains($css, '.ts-btn-new') && str_contains($css, 'text-transform: uppercase'));
TsTest::ok('the accent button does not hard-code a brand colour', !str_contains($css, 'var(--brand-red') && !str_contains($css, 'var(--brand-orange'));
TsTest::ok('the repository cell clips instead of centring',
    str_contains($ui, 'class="ts-mono"><div class="ts-ellipsis"') && str_contains($css, '.ts-center { text-align: center'));
// Activity and recovery panels use a smaller page size than the main list.
TsTest::ok('a distinct panel page size exists', str_contains($config, 'PANEL_PAGE_SIZE'));
TsTest::ok('the activity panel uses the panel page size', str_contains($ui, "Config::PANEL_PAGE_SIZE, 'activity'"));
TsTest::ok('the recovery panel uses the panel page size', str_contains($ui, "Config::PANEL_PAGE_SIZE, 'recovery'"));
// Advanced validation hides layers that merely passed ("checked") and only
// shows layers with findings or a disabled layer.
TsTest::ok('advanced validation hides passing layers', str_contains($js, "layer.state !== 'disabled'") && str_contains($js, "findings.length === 0"));
