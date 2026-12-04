<?php
declare(strict_types=1);
/*
 * JSON branch of the same URL, in a clean process so no output has preceded
 * the endpoint's own headers (the page probe echoes HTML first, which makes
 * http_response_code() warn in CLI).
 *
 * Usage: php ts-webgui-json.php page        -> ?format=json&action=list via the .page
 *        php ts-webgui-json.php api         -> api.php?format=json&action=list
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$mode = $argv[1] ?? 'page';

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
if ($mode === 'api') {
    $_GET = ['format' => 'json', 'action' => 'list'];
    require '/usr/local/emhttp/plugins/template-studio/api.php';
    $out = (string)ob_get_clean();
} else {
    $site = [];
    build_pages('plugins/template-studio/*.page');
    $page = $site['TemplateStudio'];
    $md = $page['Markdown'] ?? '';
    $content = (empty($md) || $md == 'true') ? Markdown(parse_text((string)$page['text'])) : parse_text((string)$page['text']);

    $_GET = ['format' => 'json', 'action' => 'list'];
    eval('?>' . $content);
    $out = (string)ob_get_clean();
}

$decoded = json_decode($out, true);
ok("[$mode] output is valid JSON", is_array($decoded), substr($out, 0, 160));
ok("[$mode] envelope has ok=true", ($decoded['ok'] ?? false) === true);
ok("[$mode] list returns templates", count($decoded['data']['templates'] ?? []) > 0);
ok("[$mode] list never exposes a filesystem path", !str_contains($out, '/boot/config/plugins/dockerMan'));
ok("[$mode] no PHP warning in the payload", !preg_match('/(Warning|Notice|Fatal error)\b/', $out));

echo "\nsummary $mode: PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
