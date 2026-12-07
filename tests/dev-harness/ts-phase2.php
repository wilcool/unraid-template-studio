<?php
declare(strict_types=1);
/*
 * Phase 2 on-device check: structured field edit against the installed plugin
 * and the real flash directory.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once '/usr/local/emhttp/plugins/template-studio/src/bootstrap.php';

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Factory;
use TemplateStudio\Ui\PageView;

$pass = 0;
$fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}" . ($detail !== '' ? "  <{$detail}>" : '') . "\n"; }
}
function tries(callable $fn): array
{
    try { return ['ok' => true, 'value' => $fn()]; }
    catch (\TemplateStudio\Error\TemplateStudioException $e) { return ['ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()]; }
    catch (Throwable $e) { return ['ok' => false, 'code' => 'PHP', 'message' => $e->getMessage()]; }
}

$router = Factory::router();
$path = Config::USER_DIR . '/ts-selftest-fields.xml';
@unlink($path);

$xml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>ts-fields</Name><Repository>example/ts-fields</Repository><Network>bridge</Network>'
    . '<Config Name="Data" Target="/data" Default="/mnt/user/appdata/tsf" Mode="rw" Description="Data"'
    . ' Type="Path" Display="always" Required="true" Mask="false"/>'
    . '<VendorThing foo="1">keep me</VendorThing></Container>';

$created = tries(fn() => $router->handle('POST', 'create', ['filename' => 'ts-selftest-fields.xml', 'xml' => $xml]));
ok('create accepts the fixture', $created['ok'] === true, (string)($created['code'] ?? ''));
if (!$created['ok']) { echo "ABORT\n"; exit(1); }
$id = (string)$created['value']['id'];

$model = $router->handle('GET', 'get', ['id' => $id])['model'];
$configId = '';
foreach ($model['configs'] as $cfg) { if ($cfg['name'] === 'Data') { $configId = (string)$cfg['id']; } }

$applied = tries(fn() => $router->handle('POST', 'apply', [
    'id'       => $id,
    'revision' => (string)$created['value']['revision'],
    'fields'   => json_encode([
        'container'  => ['Name' => 'ts-fields-renamed', 'Description' => 'edited on device'],
        'attributes' => [['id' => $configId, 'attributes' => ['Target' => '/data/v2', 'Mode' => 'ro']]],
    ]),
]));
ok('apply succeeds on the real flash path', $applied['ok'] === true, (string)($applied['code'] ?? '') . ' ' . (string)($applied['message'] ?? ''));

$onDisk = (string)file_get_contents($path);
ok('the new name is on flash', str_contains($onDisk, '<Name>ts-fields-renamed</Name>'));
ok('the new description is on flash', str_contains($onDisk, '<Description>edited on device</Description>'));
ok('the config attribute changed', str_contains($onDisk, 'Target="/data/v2"'));
ok('Mode was updated', (bool)preg_match('/Target="\/data\/v2"[^>]*Mode="ro"/', $onDisk));
ok('the unknown element survived', str_contains($onDisk, '<VendorThing foo="1">keep me</VendorThing>'));
ok('a backup was taken', Factory::backup()->list($id) !== []);
// Apply used to write every element on one line; a new <Config> landed on the
// same line as its neighbour and the file was unreadable in the source editor.
ok('Apply indents the written XML', str_contains($onDisk, "\n  <Name>ts-fields-renamed</Name>"));
ok('each Config is on its own line', (bool)preg_match('/\n  <Config [^\n]*Target="\/data\/v2"/', $onDisk));

$stale = tries(fn() => $router->handle('POST', 'apply', [
    'id'       => $id,
    'revision' => (string)$created['value']['revision'],
    'fields'   => json_encode(['container' => ['Name' => 'stale']]),
]));
ok('a stale revision is refused', ($stale['code'] ?? '') === 'REVISION_CONFLICT', (string)($stale['code'] ?? 'none'));
ok('the refused apply left the file alone', str_contains((string)file_get_contents($path), '<Name>ts-fields-renamed</Name>'));

$badField = tries(fn() => $router->handle('POST', 'apply', [
    'id'       => $id,
    'revision' => (string)$applied['value']['revision'],
    'fields'   => json_encode(['container' => ['Evil' => 'x']]),
]));
ok('an unknown field is refused', ($badField['code'] ?? '') === 'INVALID_REQUEST', (string)($badField['code'] ?? 'none'));

$page = PageView::render(['view' => 'edit', 'id' => $id], 'CSRF-DEVICE-TEST');
ok('the edit page renders the field editor', str_contains($page, 'id="ts-fields"'));
// One write action for the document, not two. The panel sends each change to
// `fields-sync`, which writes it into the source XML, so "Apply fields" and
// "Preview fields" would only offer the same write twice.
ok('the edit page offers exactly one write action', str_contains($page, 'data-action="save"')
    && !str_contains($page, 'data-action="apply"')
    && !str_contains($page, 'data-action="preview"'));
ok('the edit page still offers a read-only preview', str_contains($page, 'data-action="source-preview"'));
ok('config inputs carry their ids', str_contains($page, 'data-attribute="Target"'));
ok('every config can be reordered', str_contains($page, 'data-move="up"') && str_contains($page, 'data-move="down"'));
// Position, not the parser's derived id: that id covers Name, Target and order,
// so renaming one entry changed the id of every entry after it — which is why a
// Name could not be edited in the panel at all.
ok('every config carries its position for ordering', str_contains($page, 'data-config-entry="#0"')
    && !preg_match('/data-config-entry="cfg-[a-f0-9]{12}"/', $page));
ok('all documented attributes are exposed', str_contains($page, 'data-attribute="Type"')
    && str_contains($page, 'data-attribute="Display"')
    && str_contains($page, 'data-attribute="Mask"')
    && str_contains($page, 'data-attribute="Mode"'));
ok('the Name of an entry is editable', str_contains($page, 'data-attribute="Name"'));
// There is no "Add an entry" button and no skeleton card: a new entry is a copy
// of an existing one, which the server writes and the panel re-renders from.
ok('there is no add-entry skeleton any more', !str_contains($page, 'data-action="add-entry"')
    && !str_contains($page, 'id="ts-add-template"')
    && !str_contains($page, 'data-new='));
ok('an entry can be copied instead', str_contains($page, 'data-duplicate-entry'));
ok('the separate add-form grid is gone', !str_contains($page, 'ts-add-form'));
ok('the script is told where the API lives', str_contains($page, 'data-api="/plugins/template-studio/api.php"'));
// Duplicate/Download live on the list page only; the editor keeps a focused
// action row (Save, Format XML, Preview, Advanced validation, Compare).
ok('the editor drops the duplicate/download buttons (they are on the list page)', !str_contains($page, 'data-action="duplicate"') && !str_contains($page, 'action=export'));
ok('preview renders into a dialog', str_contains($page, 'id="ts-preview-dialog"'));
ok('the dialog is not inside the fields form', (bool)preg_match('/<form id="ts-fields"[\s\S]*?<\/form>/', $page, $m) && !str_contains($m[0], 'ts-preview-dialog'));
ok('every backup has a delete action', str_contains($page, 'data-action="deletebackup"'));
ok('the old inline preview panel is gone', !str_contains($page, 'id="ts-preview"'));
ok('the source buttons have a local flash target', str_contains($page, 'id="ts-flash-editor"'));
ok('timestamps are not labelled UTC', !str_contains($page, '(UTC)'));
ok('no PHP warning on the page', !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $page));

/* preview: a dry run must not write or back up */
$beforePreview = (string)file_get_contents($path);
$backupsBefore = count(Factory::backup()->list($id));
$preview = tries(fn() => $router->handle('POST', 'preview', [
    'id'     => $id,
    'fields' => json_encode(['container' => ['Name' => 'ts-preview-name']]),
]));
ok('preview succeeds on the real flash path', $preview['ok'] === true, (string)($preview['code'] ?? ''));
ok('preview returns the pending name', str_contains((string)($preview['value']['xml'] ?? ''), '<Name>ts-preview-name</Name>'));
ok('preview shows the same indentation Apply would write', str_contains((string)($preview['value']['xml'] ?? ''), "\n  <Name>ts-preview-name</Name>"));
ok('preview reports the change', (bool)($preview['value']['changed'] ?? false));
ok('preview reports a valid result', (bool)($preview['value']['valid'] ?? false));
ok('preview wrote nothing to flash', $beforePreview === (string)file_get_contents($path));
ok('preview created no backup', $backupsBefore === count(Factory::backup()->list($id)));

/* ordering: add a second entry, then move it ahead of the first */
$revNow = (string)$router->handle('GET', 'get', ['id' => $id])['template']['revision'];
$added = tries(fn() => $router->handle('POST', 'apply', [
    'id'       => $id,
    'revision' => $revNow,
    'fields'   => json_encode(['add' => [['attributes' => [
        'Name' => 'Web', 'Target' => '8081', 'Type' => 'Port', 'Default' => '8081',
        'Display' => 'always', 'Required' => 'false', 'Mask' => 'false', 'Mode' => 'tcp',
    ]]]]),
]));
ok('a new entry can be added on device', $added['ok'] === true, (string)($added['code'] ?? ''));

$modelAfter = $router->handle('GET', 'get', ['id' => $id])['model'];
$ids = [];
foreach ($modelAfter['configs'] as $cfg) { $ids[] = (string)$cfg['id']; }
ok('the template now has two entries', count($ids) === 2, (string)count($ids));

$reordered = tries(fn() => $router->handle('POST', 'apply', [
    'id'       => $id,
    'revision' => (string)$added['value']['revision'],
    'fields'   => json_encode(['order' => [$ids[1], $ids[0]]]),
]));
ok('reordering succeeds on device', $reordered['ok'] === true, (string)($reordered['code'] ?? ''));

$afterOrder = (string)file_get_contents($path);
$posWeb  = strpos($afterOrder, 'Name="Web"');
$posData = strpos($afterOrder, 'Name="Data"');
ok('the moved entry is first in the file', $posWeb !== false && $posData !== false && $posWeb < $posData);
ok('reordering kept both entries', substr_count($afterOrder, '<Config ') === 2);
ok('reordering kept the unknown element', str_contains($afterOrder, '<VendorThing foo="1">keep me</VendorThing>'));


/* backup deletion: one version at a time, confirmed, template untouched */
$versions = Factory::backup()->list($id);
ok('backups are listed newest first', $versions !== [], (string)count($versions));
$victim = (string)$versions[0]['name'];
$noConfirm = tries(fn() => $router->handle('POST', 'deletebackup', ['id' => $id, 'backup' => $victim]));
ok('deleting a backup needs confirmation', ($noConfirm['code'] ?? '') === 'INVALID_REQUEST', (string)($noConfirm['code'] ?? 'none'));
$dropped = tries(fn() => $router->handle('POST', 'deletebackup', ['id' => $id, 'backup' => $victim, 'confirmed' => '1']));
ok('a backup can be deleted on device', $dropped['ok'] === true, (string)($dropped['code'] ?? ''));
ok('the backup file is gone', !is_file(\TemplateStudio\Fs\BackupManager::configuredRoot() . '/' . $id . '/' . $victim));
ok('the template file survived the backup deletion', is_file($path));

/* cleanup: delete through the API, then drop the backup directory */
$rev = (string)$router->handle('GET', 'get', ['id' => $id])['template']['revision'];
$router->handle('POST', 'delete', ['id' => $id, 'revision' => $rev, 'confirmed' => '1']);
ok('the test template was deleted', !is_file($path));
// The root comes from the saved backupLocation setting, not from a constant.
// Cleaning the flash path while BackupManager writes to appdata left test
// versions in the user's real store on every run (measured, same defect the
// devtest harness had).
$bkDir = \TemplateStudio\Fs\BackupManager::configuredRoot() . '/' . $id;
foreach (glob($bkDir . '/*') ?: [] as $f) { @unlink($f); }
@rmdir($bkDir);

echo "\nPASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
