<?php
declare(strict_types=1);
/*
 * The API lives on api.php, not on the page URL.
 *
 * The page URL is routed by nginx to webGui/template.php, which writes the
 * entire page layout before the body is evaluated, so anything the body echoes
 * arrives inside an HTML document. Served that way, the JSON envelope was
 * never parseable by the browser and every button reported "Network or server
 * error". This harness keeps that rule honest from both sides.
 *
 * Usage: php ts-webgui-json.php api    -> api.php?action=list returns JSON
 *        php ts-webgui-json.php page   -> the page renders HTML and no envelope
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$mode = $argv[1] ?? 'api';

$docroot = '/usr/local/emhttp';
chdir($docroot);
$_SERVER['DOCUMENT_ROOT'] = $docroot;
$_SERVER['REQUEST_URI']    = '/Tools/TemplateStudio';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';

require_once "$docroot/webGui/include/Helpers.php";
require_once "$docroot/webGui/include/PageBuilder.php";
require_once "$docroot/webGui/include/Translations.php";
require_once "$docroot/webGui/include/MarkdownExtra.inc.php";

$pass = 0;
$fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}" . ($detail !== '' ? "  <{$detail}>" : '') . "\n"; }
}

$var = (array)@parse_ini_file('state/var.ini');
$GLOBALS['var'] = $var;

ob_start();
if ($mode === 'page') {
    $site = [];
    build_pages('plugins/template-studio/*.page');
    $page = $site['TemplateStudio'];
    $md = $page['Markdown'] ?? '';
    $content = (empty($md) || $md == 'true') ? Markdown(parse_text((string)$page['text'])) : parse_text((string)$page['text']);

    $_GET = [];
    eval('?>' . $content);
    $out = (string)ob_get_clean();

    ok('[page] the page renders the editor shell', str_contains($out, 'id="ts-app"'));
    ok('[page] the page does not answer the API', !str_contains($out, '"ok":true'));
    ok('[page] the page points the script at api.php', str_contains($out, 'data-api="/plugins/template-studio/api.php"'));
    ok('[page] the download link uses api.php', str_contains($out, 'api.php?action=export'));
} else {
    $_GET = ['action' => 'list'];
    require '/usr/local/emhttp/plugins/template-studio/api.php';
    $out = (string)ob_get_clean();
    $decoded = json_decode($out, true);

    ok("[$mode] output is valid JSON", is_array($decoded), substr($out, 0, 160));
    ok("[$mode] envelope has ok=true", ($decoded['ok'] ?? false) === true);
    ok("[$mode] list returns templates", count($decoded['data']['templates'] ?? []) > 0);
    ok("[$mode] list never exposes a filesystem path", !str_contains($out, '/boot/config/plugins/dockerMan'));
    ok("[$mode] no PHP warning in the payload", !preg_match('/(Warning|Notice|Fatal error)\b/', $out));
}

echo "\nsummary $mode: PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
