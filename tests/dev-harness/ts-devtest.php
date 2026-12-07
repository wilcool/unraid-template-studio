<?php
declare(strict_types=1);
/*
 * On-device acceptance run for Template Studio, executed against the
 * INSTALLED plugin under /usr/local/emhttp/plugins/template-studio and the
 * real flash paths in Config. Writes only files named ts-selftest-*.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

const BASE = '/usr/local/emhttp/plugins/template-studio';
require_once BASE . '/src/bootstrap.php';

use TemplateStudio\Api\Router;
use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Factory;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Ui\PageView;

$PASS = 0;
$FAIL = 0;

function ok(string $label, bool $cond, string $detail = ''): void
{
    global $PASS, $FAIL;
    if ($cond) {
        $PASS++;
        echo "PASS  {$label}\n";
    } else {
        $FAIL++;
        echo "FAIL  {$label}" . ($detail !== '' ? "  <{$detail}>" : '') . "\n";
    }
}

function codeOf(callable $fn): string
{
    try {
        $fn();
        return 'NO-ERROR';
    } catch (TemplateStudioException $e) {
        return $e->errorCode;
    } catch (Throwable $e) {
        return 'PHP:' . get_class($e) . ':' . $e->getMessage();
    }
}

function tries(callable $fn): mixed
{
    try {
        return ['ok' => true, 'value' => $fn()];
    } catch (TemplateStudioException $e) {
        return ['ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        return ['ok' => false, 'code' => 'PHP', 'message' => get_class($e) . ': ' . $e->getMessage()];
    }
}

echo "=== 0. environment ===\n";
echo 'unraid: ' . trim((string)@file_get_contents('/etc/unraid-version')) . "\n";
echo 'php: ' . PHP_VERSION . "\n";
echo 'user dir: ' . Config::USER_DIR . "\n";
echo 'plugin dir: ' . Config::PLUGIN_DIR . "\n";
ok('flash user dir is a real directory', is_dir(Config::USER_DIR));
ok('user dir is writable', is_writable(Config::USER_DIR));

/* ---------------------------------------------------------------- baseline */
echo "\n=== 1. baseline of existing user templates ===\n";

// Repeatable: remove anything a previous run of this harness left behind.
//
// The backup root is NOT Config::PLUGIN_DIR/backups: BackupManager resolves it
// from the saved backupLocation setting, and this device has it set to
// "appdata". Cleaning only the default path meant every run of this harness
// wrote four more versions into the user's real backup store and never removed
// them — measured: the counts grew 17 -> 21 per run while the default directory
// stayed empty, and two assertions (=== 1, === 2) could never hold.
// Resolving the configured root is what makes the harness idempotent.
$backupRoot = \TemplateStudio\Fs\BackupManager::configuredRoot();
echo 'backup root: ' . $backupRoot . "\n";
foreach (glob(Config::USER_DIR . '/ts-selftest-*.xml') ?: [] as $f) {
    @unlink($f);
}
foreach (glob($backupRoot . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $left = glob($dir . '/*') ?: [];
    $ours = false;
    foreach ($left as $f) {
        if (str_contains(basename($f), 'ts-selftest')) { $ours = true; }
    }
    if ($ours) {
        foreach ($left as $f) { @unlink($f); }
        @rmdir($dir);
    }
}

$before = [];
foreach (glob(Config::USER_DIR . '/*.xml') ?: [] as $f) {
    $before[basename($f)] = hash_file('sha256', $f);
}
echo 'existing user templates: ' . count($before) . "\n";
ok('baseline captured', count($before) > 0, (string)count($before));

$router = Factory::router();
$catalog = Factory::catalog();
$backup = Factory::backup();

/* ------------------------------------------------------------------- list */
echo "\n=== 2. list ===\n";
$list = $router->handle('GET', 'list', []);
ok('list action succeeds', isset($list['templates']) && is_array($list['templates']));
ok('list reports every existing template', (int)($list['counts']['total'] ?? 0) >= count($before), (string)($list['counts']['total'] ?? -1));
ok('counts.user matches catalogs', (int)($list['counts']['user'] ?? 0) >= count($before));
$sampleRow = $list['templates'][0] ?? null;
ok('rows expose id/origin/revision', isset($sampleRow['id'], $sampleRow['origin'], $sampleRow['revision']));
ok('rows never expose a filesystem path', !str_contains(json_encode($list), Config::USER_DIR));

/* ----------------------------------------------------------------- import */
echo "\n=== 3. import (create from XML) ===\n";
$fixture = (string)file_get_contents('/tmp/ts-import.xml');
$name = 'ts-selftest-import';
$res = tries(fn() => $router->handle('POST', 'create', ['filename' => $name . '.xml', 'xml' => $fixture]));
ok('create accepts the imported XML', $res['ok'] === true, (string)($res['code'] ?? '') . ' ' . (string)($res['message'] ?? ''));
if (!$res['ok']) { echo "\nABORT: import failed\n"; exit(1); }
$created = $res['value'];
$id = (string)$created['id'];
$path = Config::USER_DIR . '/' . $name . '.xml';
ok('id is a user origin id', str_starts_with($id, 'u-'), $id);
ok('file landed in templates-user', is_file($path));
ok('file is readable by the webgui (root)', is_readable($path));
$onDisk = (string)file_get_contents($path);
ok('name element preserved', str_contains($onDisk, '<Name>binhex-plex</Name>'));
ok('repository preserved', str_contains($onDisk, 'ghcr.io/binhex/arch-plex'));
ok('xml declaration preserved', str_starts_with(ltrim($onDisk), '<?xml'));

/* --------------------------------------------------------------- get/export */
echo "\n=== 4. get + export ===\n";
$get = $router->handle('GET', 'get', ['id' => $id]);
ok('get returns the model', ($get['model']['container']['name'] ?? '') === 'binhex-plex');
ok('get reports valid', ($get['validation']['valid'] ?? false) === true);
ok('get returns a 64-hex revision', preg_match('/^[a-f0-9]{64}$/', (string)($get['template']['revision'] ?? '')) === 1);
$rev1 = (string)$get['template']['revision'];

$export = $router->handle('GET', 'export', ['id' => $id]);
ok('export is byte-identical to flash content', ($export['xml'] ?? '') === $onDisk);

/* ------------------------------------------------------------------- save */
echo "\n=== 5. save (with revision check) ===\n";
$edited = str_replace('<Name>binhex-plex</Name>', '<Name>TS Selftest Saved</Name>', $onDisk);
$saved = tries(fn() => $router->handle('POST', 'save', ['id' => $id, 'revision' => $rev1, 'xml' => $edited]));
ok('save succeeds with the current revision', $saved['ok'] === true, (string)($saved['code'] ?? ''));
$rev2 = (string)($saved['value']['revision'] ?? '');
ok('revision changed after save', $rev2 !== '' && $rev2 !== $rev1);
$onDisk2 = (string)file_get_contents($path);
ok('flash content updated', str_contains($onDisk2, '<Name>TS Selftest Saved</Name>'));
$dup = tries(fn() => $router->handle('POST', 'create', ['filename' => $name . '.xml', 'xml' => $fixture]));
ok('existing filename refused instead of overwritten', ($dup['code'] ?? '') === 'INVALID_REQUEST', (string)($dup['code'] ?? 'none'));
ok('the existing file is untouched by the refused create', is_file($path));

$bkAfterSave = $backup->list($id);
ok('a backup was taken before overwriting', count($bkAfterSave) === 1, (string)count($bkAfterSave));
ok('backup holds the previous bytes', $bkAfterSave !== [] && $bkAfterSave[0]['sha256'] === hash('sha256', $onDisk));
ok('backup name records the original filename', $backup->filenameFor($bkAfterSave[0]['name']) === $name . '.xml', (string)($bkAfterSave[0]['name'] ?? ''));

/* ------------------------------------------------------- concurrent write */
echo "\n=== 6. stale revision is rejected (TOCTOU guard) ===\n";
$stale = tries(fn() => $router->handle('POST', 'save', ['id' => $id, 'revision' => $rev1, 'xml' => $edited]));
ok('stale save returns REVISION_CONFLICT', ($stale['code'] ?? '') === 'REVISION_CONFLICT', (string)($stale['code'] ?? 'none'));
ok('flash content untouched by the rejected write', (string)file_get_contents($path) === $onDisk2);

/* ---------------------------------------------------------------- restore */
echo "\n=== 7. restore from backup ===\n";
$restored = tries(fn() => $router->handle('POST', 'restore', ['id' => $id, 'backup' => $bkAfterSave[0]['name']]));
ok('restore succeeds', $restored['ok'] === true, (string)($restored['code'] ?? ''));
$onDisk3 = (string)file_get_contents($path);
ok('restore brought the original name back', str_contains($onDisk3, '<Name>binhex-plex</Name>'));
ok('restore snapshotted the replaced version', count($backup->list($id)) === 2, (string)count($backup->list($id)));

/* ----------------------------------------------------------------- delete */
echo "\n=== 8. delete ===\n";
$revNow = (string)$router->handle('GET', 'get', ['id' => $id])['template']['revision'];
$noConfirm = tries(fn() => $router->handle('POST', 'delete', ['id' => $id, 'revision' => $revNow]));
ok('delete without confirmation is refused', ($noConfirm['code'] ?? '') === 'INVALID_REQUEST', (string)($noConfirm['code'] ?? 'none'));
ok('file survived the refused delete', is_file($path));

$deleted = tries(fn() => $router->handle('POST', 'delete', ['id' => $id, 'revision' => $revNow, 'confirmed' => '1']));
ok('delete with confirmation succeeds', $deleted['ok'] === true, (string)($deleted['code'] ?? ''));
ok('file removed from templates-user', !is_file($path));

$backupsAfterDelete = $backup->list($id);
ok('backups survive the delete', count($backupsAfterDelete) >= 3, (string)count($backupsAfterDelete));
ok('the deleted bytes are still in a backup',
    in_array(hash('sha256', $onDisk3), array_column($backupsAfterDelete, 'sha256'), true));

/* ------------------------------------- can a deleted template be restored? */
echo "\n=== 9. a deletion must stay recoverable ===\n";
$backupsViaApi = tries(fn() => $router->handle('GET', 'backups', ['id' => $id]));
ok('backups still list after the delete', $backupsViaApi['ok'] === true, (string)($backupsViaApi['code'] ?? ''));
ok('backups marks the template as deleted', ($backupsViaApi['value']['deleted'] ?? false) === true);

$recoverable = tries(fn() => $router->handle('GET', 'recoverable', []));
ok('recoverable lists the deleted template', in_array($id, array_column($recoverable['value']['rows'] ?? [], 'id'), true));
$row = null;
foreach (($recoverable['value']['rows'] ?? []) as $r) {
    if ($r['id'] === $id) { $row = $r; }
}
ok('recoverable recovered the original filename', ($row['filename'] ?? null) === $name . '.xml', (string)($row['filename'] ?? 'null'));

$pageAfterDelete = PageView::render(['view' => 'list'], 'CSRF-DEVICE-TEST');
ok('list page offers the restore action', str_contains($pageAfterDelete, 'data-recovered="1"'));

$recovered = tries(fn() => $router->handle('POST', 'restore', ['id' => $id, 'backup' => (string)($row['backup'] ?? '')]));
ok('restore puts the deleted template back', $recovered['ok'] === true, (string)($recovered['code'] ?? ''));
ok('flash file exists again', is_file($path));
ok('recovered content is the snapshotted version', str_contains((string)file_get_contents($path), '<Name>binhex-plex</Name>'));
ok('the template is listed again', in_array($id, array_column($router->handle('GET', 'list', [])['templates'], 'id'), true));
ok('recoverable no longer lists it', !in_array($id, array_column($router->handle('GET', 'recoverable', [])['rows'], 'id'), true));

/* -------------------------------- second delete, this time as the final act */
$revNow = (string)$router->handle('GET', 'get', ['id' => $id])['template']['revision'];
$final = tries(fn() => $router->handle('POST', 'delete', ['id' => $id, 'revision' => $revNow, 'confirmed' => '1']));
ok('the recovered template can be deleted again', $final['ok'] === true, (string)($final['code'] ?? ''));
ok('file removed again', !is_file($path));

/* ------------------------------------------------------------------ audit */
echo "\n=== 10. audit log ===\n";
$log = Factory::log();
// Only this run's entries: the log on flash also holds runs from earlier
// sessions, and checking those would fail on a key an old build wrote.
$runWindowStart = time() - 300;
$entries = array_values(array_filter($log->tail(100), static function (array $e) use ($runWindowStart): bool {
    $stamp = strtotime((string)($e['ts'] ?? ''));
    return $stamp !== false && $stamp >= $runWindowStart;
}));
$actions = array_column($entries, 'action');
ok('audit log recorded the run', in_array('create', $actions, true) && in_array('save', $actions, true) && in_array('delete', $actions, true), implode(',', array_slice($actions, 0, 8)));
ok('audit log carries no file content', !str_contains(json_encode($entries), 'ghcr.io'));
// The whitelist is AuditLog::CONTEXT_KEYS — the same constant the writer uses.
// A hand-copied array here drifted once: settings-save logged `appdata`, the
// writer allowed it, and this assertion rejected a key the plugin itself wrote.
$allowedKeys = array_merge(['ts', 'action'], \TemplateStudio\Service\AuditLog::CONTEXT_KEYS);
$leak = null;
foreach ($entries as $e) {
    if (array_diff(array_keys($e), $allowedKeys) !== []) {
        $leak = implode(',', array_keys($e));
        break;
    }
}
ok('audit entries expose only whitelisted keys', $leak === null, (string)$leak);

/* ------------------------------------------------------------- validation */
echo "\n=== 11. hostile input on the real filesystem ===\n";
$trav = tries(fn() => $router->handle('POST', 'create', ['filename' => '../../etc/ts-evil.xml', 'xml' => $fixture]));
ok('traversal filename refused', in_array($trav['code'] ?? '', ['INVALID_REQUEST', 'PATH_NOT_ALLOWED'], true), (string)($trav['code'] ?? 'none'));
ok('nothing written outside the root', !is_file('/boot/config/plugins/dockerMan/ts-evil.xml'));

$broken = tries(fn() => $router->handle('POST', 'create', ['filename' => 'ts-selftest-broken.xml', 'xml' => "<Container><Name>x</Name>"]));
ok('malformed XML refused', in_array($broken['code'] ?? '', ['VALIDATION_FAILED', 'INVALID_REQUEST'], true), (string)($broken['code'] ?? 'none'));
ok('malformed template not written', !is_file(Config::USER_DIR . '/ts-selftest-broken.xml'));

/* the duplicate-filename case is asserted in section 5, while the file exists */

/* ------------------------------------------------------------------- page */
echo "\n=== 12. page rendering on device ===\n";
$pageList = tries(fn() => PageView::render(['view' => 'list'], 'CSRF-DEVICE-TEST'));
ok('list page renders', $pageList['ok'] === true, (string)($pageList['message'] ?? ''));
$html = (string)($pageList['value'] ?? '');
ok('page has no PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $html));
ok('page shows the real template count', str_contains($html, (string)count($before)));
$anyName = null;
foreach ($list['templates'] as $row) {
    if (($row['origin'] ?? '') === 'user' && ($row['displayName'] ?? '') !== '') { $anyName = (string)$row['displayName']; break; }
}
ok('page lists a real user template', $anyName !== null && str_contains($html, htmlspecialchars($anyName, ENT_QUOTES)));
ok('csrf token is embedded', str_contains($html, 'CSRF-DEVICE-TEST'));

$firstId = null;
foreach ($list['templates'] as $row) {
    if (($row['origin'] ?? '') === 'user') { $firstId = (string)$row['id']; break; }
}
$pageEdit = tries(fn() => PageView::render(['view' => 'edit', 'id' => (string)$firstId], 'CSRF-DEVICE-TEST'));
ok('edit page renders for a real template', $pageEdit['ok'] === true, (string)($pageEdit['message'] ?? ''));
$editHtml = (string)($pageEdit['value'] ?? '');
ok('edit page has no PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $editHtml));
ok('edit page shows the xml source', str_contains($editHtml, '&lt;Container'));

$pageNew = tries(fn() => PageView::render(['view' => 'new'], 'CSRF-DEVICE-TEST'));
ok('new page renders', $pageNew['ok'] === true, (string)($pageNew['message'] ?? ''));

/* --------------------------------------------------------------- untouched */
echo "\n=== 13. existing templates untouched ===\n";
$changed = [];
foreach ($before as $f => $hash) {
    $now = Config::USER_DIR . '/' . $f;
    if (!is_file($now) || hash_file('sha256', $now) !== $hash) { $changed[] = $f; }
}
ok('every pre-existing template is unchanged', $changed === [], implode(',', $changed));
$after = [];
foreach (glob(Config::USER_DIR . '/*.xml') ?: [] as $f) { $after[] = basename($f); }
ok('no leftover ts-selftest template', array_filter($after, fn($f) => str_starts_with($f, 'ts-selftest')) === []);

/* ---------------------------------------------------------------- cleanup */
echo "\n=== 14. cleanup ===\n";
$bkDir = $backupRoot . '/' . $id;
if (is_dir($bkDir)) {
    foreach (glob($bkDir . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($bkDir);
}
ok('test backup directory removed', !is_dir($bkDir));
echo '     leftovers in templates-user: ' . count(array_filter($after, fn($f) => str_starts_with($f, 'ts-selftest'))) . "\n";

echo "\n=== summary ===\n";
echo "PASS={$PASS} FAIL={$FAIL}\n";
exit($FAIL === 0 ? 0 : 1);
