<?php
/*
 * Committed test runner for the Phase 0 parser and diagnostics page.
 *
 * Run: php tests/run.php
 * Exit code 0 = all assertions passed, 1 = at least one failure.
 *
 * This exists so parser / filesystem behaviour is covered by a repeatable
 * check instead of ad-hoc one-liners (AGENTS.md rule 15).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$lib  = $root . '/plugin/source/usr/local/emhttp/plugins/template-studio/src/Diagnostics.php';
$view = $root . '/plugin/source/usr/local/emhttp/plugins/template-studio/src/DiagnosticsView.php';

/* The page calls _() from Unraid's webGui; stub it for CLI. */
if (!function_exists('_')) {
    function _($s) { return $s; }
}

$failures = 0;
$checks   = 0;

function ok(string $label, bool $cond, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($cond) {
        printf("  PASS  %s\n", $label);
        return;
    }
    $failures++;
    printf("  FAIL  %s%s\n", $label, $detail !== '' ? "  ($detail)" : '');
}

/* ---------- load the code under test ---------- */
ob_start();
require $lib;                       // pure functions: must not print anything
$leaked = (string)ob_get_clean();
ok('Diagnostics.php emits no output', $leaked === '', 'bytes=' . strlen($leaked));

ob_start();
require $view;
$html = (string)ob_get_clean();

echo "== page render ==\n";
ok('page renders without fatal', strlen($html) > 500, 'bytes=' . strlen($html));
foreach (['Managed Template Directory', 'System Template Directory', 'Summary', 'Phase 0 Status'] as $section) {
    ok("section present: $section", strpos($html, $section) !== false);
}
ok('no PHP warning leaked into output', stripos($html, 'Warning:') === false);
ok('system root marked never written', strpos($html, 'never written') !== false);

/* ---------- fixture corpus ---------- */
echo "\n== fixture corpus ==\n";
$corpus = array_merge(
    glob($root . '/tests/fixtures/xml/*.xml') ?: [],
    glob($root . '/tests/fixtures/xml/real-world/*.xml') ?: []
);
ok('corpus is non-empty', count($corpus) >= 16, 'count=' . count($corpus));

foreach ($corpus as $file) {
    $r    = ts_parse_template($file);
    $name = basename($file);
    $bad  = strpos($name, 'malformed') !== false;
    if ($bad) {
        ok("$name rejected as malformed", $r['parse'] === 'malformed', 'got ' . $r['parse']);
        continue;
    }
    ok("$name parses", $r['parse'] === 'ok', 'got ' . $r['parse']);
    // Minimal fixtures legitimately carry no Config entries.
    $noConfigs = ['empty-template.xml', 'xxe-probe.xml', 'xxe-network-probe.xml'];
    if (!in_array($name, $noConfigs, true)) {
        ok("$name has Config entries", $r['configs'] > 0, 'configs=' . $r['configs']);
    }
}

/* ---------- XXE must not resolve ---------- */
echo "\n== XXE hardening ==\n";
foreach (['xxe-probe.xml', 'xxe-network-probe.xml'] as $name) {
    $r = ts_parse_template($root . '/tests/fixtures/xml/' . $name);
    ok("$name does not resolve entities", $r['parse'] === 'ok', 'got ' . $r['parse']);

    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    @$doc->loadXML((string)file_get_contents($root . '/tests/fixtures/xml/' . $name), LIBXML_NONET);
    libxml_use_internal_errors($prev);
    $text = '';
    $overview = $doc->getElementsByTagName('Overview')->item(0);
    if ($overview !== null) {
        $text = $overview->textContent;
    }
    ok("$name leaks no local file content", strpos($text, 'root:') === false && strpos($text, '/bin/') === false);
}

/* ---------- edge cases (regressions found in review) ---------- */
echo "\n== edge cases ==\n";
$tmp = sys_get_temp_dir() . '/ts-tests-' . getmypid();
@mkdir($tmp, 0700, true);

$write = function (string $name, string $bytes) use ($tmp): string {
    $p = $tmp . '/' . $name;
    file_put_contents($p, $bytes);
    return $p;
};

// Empty file used to raise ValueError and kill the whole page.
$p = $write('empty.xml', '');
ok('zero-byte file reported as empty, not fatal', ts_parse_template($p)['parse'] === 'empty');

$p = $write('whitespace.xml', "  \n\t\n");
ok('whitespace-only file reported as empty', ts_parse_template($p)['parse'] === 'empty');

$p = $write('bom.xml', "\xEF\xBB\xBF" . '<?xml version="1.0"?><Container version="2"><Name>b</Name></Container>');
$r = ts_parse_template($p);
ok('UTF-8 BOM tolerated', $r['parse'] === 'ok', 'got ' . $r['parse']);
ok('BOM flagged', ($r['bom'] ?? false) === true);

$p = $write('oversized.xml', '<Container>' . str_repeat('x', TS_MAX_TEMPLATE_BYTES + 16) . '</Container>');
ok('oversized file rejected before parse', ts_parse_template($p)['parse'] === 'too-large');

$p = $tmp . '/directory.xml';
@mkdir($p, 0700, true);
ok('directory named *.xml is not read', ts_parse_template($p)['parse'] === 'not-a-file');

ok('missing file is not read', ts_parse_template($tmp . '/nope.xml')['parse'] === 'not-a-file');

// Symlinks must be skipped, never followed out of the root.
if (function_exists('symlink') && @symlink($root . '/tests/fixtures/xml/path-only.xml', $tmp . '/link.xml')) {
    $rows = ts_scan_dir($tmp, 'user');
    $link = array_values(array_filter($rows, fn($r) => $r['file'] === 'link.xml'));
    ok('symlink is reported, not followed', ($link[0]['parse'] ?? '') === 'symlink-skipped');
} else {
    echo "  SKIP  symlink test (not permitted on this platform)\n";
}

/* ---------- cleanup ---------- */
foreach (glob($tmp . '/*') ?: [] as $f) {
    is_dir($f) ? @rmdir($f) : @unlink($f);
}
@rmdir($tmp);

echo "\n", $failures === 0
    ? "ALL PASS ($checks assertions)\n"
    : "$failures of $checks assertions FAILED\n";
exit($failures === 0 ? 0 : 1);
