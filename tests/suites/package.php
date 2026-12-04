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
