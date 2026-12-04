<?php
declare(strict_types=1);
/*
 * End-to-end CSRF enforcement, using the real var.ini token that the WebGUI
 * puts in $var['csrf_token'] (verified on 7.4.1). Runs the HTTP shell
 * (Api\Endpoint::run) rather than the router, so header/status handling is
 * exercised too.
 *
 * Output is buffered per case: printing before http_response_code() would make
 * CLI warn about headers already sent, which a real request never does.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once '/usr/local/emhttp/plugins/template-studio/src/bootstrap.php';

use TemplateStudio\Api\Endpoint;
use TemplateStudio\Config;

$ini   = (array)@parse_ini_file('/var/local/emhttp/var.ini');
$token = (string)($ini['csrf_token'] ?? '');

$pass = 0;
$fail = 0;
$lines = [];
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $lines;
    if ($cond) { $pass++; $lines[] = "PASS  {$label}"; }
    else { $fail++; $lines[] = "FAIL  {$label}" . ($detail !== '' ? "  <{$detail}>" : ''); }
}

function call(string $method, array $get, array $post): array
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REMOTE_ADDR']    = '127.0.0.1';
    $_GET  = $get;
    $_POST = $post;
    unset($_SERVER['CONTENT_LENGTH'], $_SERVER['CONTENT_TYPE']);

    ob_start();
    Endpoint::run();
    $body = (string)ob_get_clean();
    $status = http_response_code();

    return ['status' => (int)$status, 'body' => $body, 'json' => json_decode($body, true)];
}

$lines[] = 'csrf token present: ' . ($token !== '' ? 'yes' : 'no');

$xml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>csrf-probe</Name><Repository>example/csrf-probe</Repository><Network>bridge</Network></Container>';
$file = Config::USER_DIR . '/ts-csrf-probe.xml';
@unlink($file);

/* --------------------------------------------------- mutation without token */
$noToken = call('POST', [], ['action' => 'create', 'filename' => 'ts-csrf-probe.xml', 'xml' => $xml]);
ok('POST without a token is 401', $noToken['status'] === 401, (string)$noToken['status']);
ok('POST without a token writes nothing', !is_file($file));

/* ------------------------------------------------------ mutation, bad token */
$badToken = call('POST', [], ['action' => 'create', 'filename' => 'ts-csrf-probe.xml', 'xml' => $xml, 'csrf_token' => 'DEADBEEFDEADBEEF']);
ok('POST with a wrong token is 401', $badToken['status'] === 401, (string)$badToken['status']);
ok('POST with a wrong token writes nothing', !is_file($file));
ok('the rejection carries a stable error code', ($badToken['json']['error']['code'] ?? '') === 'UNAUTHORIZED', (string)($badToken['json']['error']['code'] ?? ''));

/* ------------------------------------------------- mutation with the token */
$withToken = call('POST', [], ['action' => 'create', 'filename' => 'ts-csrf-probe.xml', 'xml' => $xml, 'csrf_token' => $token]);
ok('POST with the real var.ini token succeeds', $withToken['status'] === 200 && ($withToken['json']['ok'] ?? false) === true, (string)$withToken['status']);
ok('the file was created', is_file($file));

/* ------------------------------------------------------------- method rules */
$getMutation = call('GET', ['action' => 'create', 'filename' => 'ts-csrf-probe-2.xml', 'xml' => $xml], []);
ok('a mutation over GET is refused', $getMutation['status'] >= 400, (string)$getMutation['status']);
ok('GET created nothing', !is_file(Config::USER_DIR . '/ts-csrf-probe-2.xml'));

/* -------------------------------------------------------- read is unguarded */
$read = call('GET', ['format' => 'json', 'action' => 'list'], []);
ok('GET list works without a token', $read['status'] === 200 && ($read['json']['ok'] ?? false) === true, (string)$read['status']);

/* --------------------------------------------------------------- header-only */
$_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
$headerOnly = call('POST', [], ['action' => 'delete', 'id' => 'u-000000000000', 'revision' => str_repeat('a', 64), 'confirmed' => '1']);
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
ok('a token supplied only as a header is not accepted', $headerOnly['status'] === 401, (string)$headerOnly['status']);

/* ------------------------------------------------------------------ cleanup */
$del = call('POST', [], ['action' => 'list'], []);
$entry = null;
$listBody = call('GET', ['format' => 'json', 'action' => 'list'], []);
foreach (($listBody['json']['data']['templates'] ?? []) as $row) {
    if (($row['filename'] ?? '') === 'ts-csrf-probe.xml') { $entry = $row; }
}
ok('the created template is listed', $entry !== null);
if ($entry !== null) {
    $removed = call('POST', [], [
        'action'    => 'delete',
        'id'        => $entry['id'],
        'revision'  => $entry['revision'],
        'confirmed' => '1',
        'csrf_token' => $token,
    ]);
    ok('delete with the token succeeds', $removed['status'] === 200, (string)$removed['status']);
    ok('the probe file is gone', !is_file($file));
}

echo implode("\n", $lines), "\n";
echo "\nsummary: PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
