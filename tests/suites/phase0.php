<?php
declare(strict_types=1);
/*
 * Phase 0 regression suite: diagnostics page + legacy parser behaviour.
 * Kept separate so the Phase 1 suites can be read on their own.
 */

$srcRoot = TsTest::root() . '/plugin/source/usr/local/emhttp/plugins/template-studio/src';

if (!function_exists('_')) {
    function _($s) { return $s; }
}

TsTest::section('phase 0: diagnostics page');

ob_start();
require $srcRoot . '/Diagnostics.php';
$leaked = (string)ob_get_clean();
TsTest::ok('Diagnostics.php emits no output', $leaked === '', 'bytes=' . strlen($leaked));

ob_start();
require $srcRoot . '/DiagnosticsView.php';
$html = (string)ob_get_clean();

TsTest::ok('page renders without fatal', strlen($html) > 500, 'bytes=' . strlen($html));
foreach (['Managed Template Directory', 'System Template Directory', 'Summary', 'Phase 0 Status'] as $section) {
    TsTest::ok('section present: ' . $section, strpos($html, $section) !== false);
}
TsTest::ok('no PHP warning leaked into output', stripos($html, 'Warning:') === false);
TsTest::ok('system root marked never written', strpos($html, 'never written') !== false);
TsTest::ok('diagnostics renders positive checks in uppercase', str_contains($html, '>YES</span>'));
TsTest::ok('diagnostics does not render lowercase success labels', !str_contains($html, '>yes</span>') && !str_contains($html, '>ok</span>'));
$diagnosticsViewSource = (string)file_get_contents($srcRoot . '/DiagnosticsView.php');
TsTest::ok('diagnostics success branch uses uppercase OK', str_contains($diagnosticsViewSource, '<span class="ts-ok">OK</span>'));

TsTest::section('phase 0: fixture corpus');

$corpus = array_merge(
    glob(TsTest::root() . '/tests/fixtures/xml/*.xml') ?: [],
    glob(TsTest::root() . '/tests/fixtures/xml/real-world/*.xml') ?: []
);
TsTest::ok('corpus is non-empty', count($corpus) >= 16, 'count=' . count($corpus));

foreach ($corpus as $file) {
    $r    = ts_parse_template($file);
    $name = basename($file);
    if (strpos($name, 'malformed') !== false) {
        TsTest::ok($name . ' rejected as malformed', $r['parse'] === 'malformed', 'got ' . $r['parse']);
        continue;
    }
    TsTest::ok($name . ' parses', $r['parse'] === 'ok', 'got ' . $r['parse']);
    $noConfigs = ['empty-template.xml', 'xxe-probe.xml', 'xxe-network-probe.xml'];
    if (!in_array($name, $noConfigs, true)) {
        TsTest::ok($name . ' has Config entries', $r['configs'] > 0, 'configs=' . $r['configs']);
    }
}

TsTest::section('phase 0: XXE hardening');

foreach (['xxe-probe.xml', 'xxe-network-probe.xml'] as $name) {
    $r = ts_parse_template(TsTest::fixture($name));
    TsTest::ok($name . ' does not resolve entities', $r['parse'] === 'ok', 'got ' . $r['parse']);

    $doc  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    @$doc->loadXML((string)file_get_contents(TsTest::fixture($name)), LIBXML_NONET);
    libxml_use_internal_errors($prev);
    $text = '';
    $overview = $doc->getElementsByTagName('Overview')->item(0);
    if ($overview !== null) {
        $text = $overview->textContent;
    }
    TsTest::ok($name . ' leaks no local file content', !str_contains($text, 'root:') && !str_contains($text, '/bin/'));
}

TsTest::section('phase 0: edge cases');

$tmp = TsTest::tempDir('phase0');

$p = TsTest::write($tmp, 'empty.xml', '');
TsTest::ok('zero-byte file reported as empty, not fatal', ts_parse_template($p)['parse'] === 'empty');

$p = TsTest::write($tmp, 'whitespace.xml', "  \n\t\n");
TsTest::ok('whitespace-only file reported as empty', ts_parse_template($p)['parse'] === 'empty');

$p = TsTest::write($tmp, 'bom.xml', "\xEF\xBB\xBF" . '<?xml version="1.0"?><Container version="2"><Name>b</Name></Container>');
$r = ts_parse_template($p);
TsTest::ok('UTF-8 BOM tolerated', $r['parse'] === 'ok', 'got ' . $r['parse']);
TsTest::ok('BOM flagged', ($r['bom'] ?? false) === true);

$p = TsTest::write($tmp, 'oversized.xml', '<Container>' . str_repeat('x', TS_MAX_TEMPLATE_BYTES + 16) . '</Container>');
TsTest::ok('oversized file rejected before parse', ts_parse_template($p)['parse'] === 'too-large');

$dir = $tmp . '/directory.xml';
@mkdir($dir, 0700, true);
TsTest::ok('directory named *.xml is not read', ts_parse_template($dir)['parse'] === 'not-a-file');
TsTest::ok('missing file is not read', ts_parse_template($tmp . '/nope.xml')['parse'] === 'not-a-file');

if (function_exists('symlink') && @symlink(TsTest::fixture('path-only.xml'), $tmp . '/link.xml')) {
    $rows = ts_scan_dir($tmp, 'user');
    $link = array_values(array_filter($rows, fn($r) => $r['file'] === 'link.xml'));
    TsTest::ok('symlink is reported, not followed', ($link[0]['parse'] ?? '') === 'symlink-skipped');
} else {
    TsTest::skip('symlink test (not permitted on this platform)');
}
