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
TsTest::ok('the page body mentions the format=json branch', str_contains($page, 'format'));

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

$embedded = substr_count($plg, '<FILE Name=');
$sourceFiles = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('plugin/source', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile()) {
        $sourceFiles++;
    }
}
TsTest::eq('every source file is embedded in the plg', $sourceFiles, $embedded);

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

TsTest::ok('no query-only href is emitted', !preg_match('/href="\?/', $ui));
TsTest::ok('the URL helper prefixes the page path', str_contains($ui, 'Config::PAGE_PATH'));
TsTest::ok('JS navigation uses an absolute path', !preg_match("/location\\.href\\s*=\\s*'\\?/", $js));
TsTest::ok('the page path starts with a slash', str_contains((string)file_get_contents('plugin/source/usr/local/emhttp/plugins/template-studio/src/Config.php'), "PAGE_PATH = '/"));

// The plg "launch" attribute must point at the same URL the card uses, and
// must not contain a space: it lands in an href unescaped.
$launch = [];
preg_match('/<!ENTITY launch\s+"([^"]*)">/', $plg, $launch);
TsTest::eq('the plg launch target is the page path without a space', 'Tools/TemplateStudio', $launch[1] ?? '');

TsTest::section('packaging: confirmations stay in the page');

TsTest::ok('no browser confirm() is used', !str_contains($js, 'window.confirm'));
TsTest::ok('the shell renders an in-page dialog', str_contains($ui, 'id="ts-dialog"'));
TsTest::ok('the dialog uses a method="dialog" form', str_contains($ui, 'method="dialog"'));
