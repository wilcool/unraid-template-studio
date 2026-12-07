<?php
declare(strict_types=1);
/*
 * API router, CSRF, JSON envelope and page rendering.
 *
 * The router is called with plain arrays, so this suite exercises the exact
 * code path the HTTP shell uses without a web server.
 */

use TemplateStudio\Api\Csrf;
use TemplateStudio\Api\JsonResponse;
use TemplateStudio\Api\Router;
use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\TemplateWriter;
use TemplateStudio\Ui\PageView;

TsTest::section('api: CSRF');

TsTest::ok('matching token accepted', Csrf::verify('abc123', 'abc123'));
TsTest::ok('wrong token rejected', !Csrf::verify('abc124', 'abc123'));
TsTest::ok('missing token rejected', !Csrf::verify(null, 'abc123'));
TsTest::ok('missing expected token fails closed', !Csrf::verify('abc123', null));
TsTest::ok('empty expected token fails closed', !Csrf::verify('', ''));
TsTest::ok('POST is a mutation', Csrf::isMutation('POST'));
TsTest::ok('GET is not a mutation', !Csrf::isMutation('GET'));
TsTest::eq('token read from form field', 'tok', Csrf::provided(['csrf_token' => 'tok']));
TsTest::eq('header-style token is not accepted', null, Csrf::provided(['X-Csrf-Token' => 'tok']));
TsTest::eq('token read from $var', 'fromvar', Csrf::expected(['csrf_token' => 'fromvar']));

// The export regression, and the wrong fix that looked right.
//
// A native <form> submit cannot send X-TS-CSRF, and the prepend unsets
// `csrf_token`, so export was 401 by construction. The first attempt made the
// check accept "the prepend must have verified this", detected via
// function_exists('csrf_terminate'). That is only proof the prepend was
// *loaded*: under CLI it is loaded and never runs, so a token-less POST was
// waved through (measured: the on-device harness went from 7 passes to 7
// failures). The fix must give our own comparison something to read.
TsTest::eq(
    'the form can send a token the prepend does not consume',
    'tok-alt',
    Csrf::provided(['ts_csrf_token' => 'tok-alt'])
);
TsTest::ok('the names differ, or the prepend would eat this one', Csrf::FIELD !== Csrf::FIELD_ALT);
TsTest::ok(
    'a bare field still wins when both are present',
    Csrf::provided(['csrf_token' => 'first', 'ts_csrf_token' => 'second']) === 'first'
);

$endpointSource = (string)file_get_contents(
    'plugin/source/usr/local/emhttp/plugins/template-studio/src/Api/Endpoint.php'
);
TsTest::ok(
    'guardMutation verifies a token this class could actually read',
    str_contains($endpointSource, 'Csrf::verify(Csrf::provided($_POST), Csrf::expected('),
    'the guard must not infer that someone else already checked'
);
TsTest::ok(
    'the guard does not trust "the prepend ran" as a reason to skip',
    !str_contains($endpointSource, 'prependEnforced'),
    'loaded is not the same as executed; CLI loads it and never checks'
);

$appJs = (string)file_get_contents(
    'plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js'
);
TsTest::ok(
    'the export form sends the token twice, under both names',
    str_contains($appJs, "['csrf_token', csrf]")
    && str_contains($appJs, "['ts_csrf_token', csrf]")
);

TsTest::section('api: envelope and status');

$okEnvelope = JsonResponse::ok(['a' => 1], 'req1');
TsTest::ok('success envelope shape', $okEnvelope['ok'] === true && $okEnvelope['data']['a'] === 1 && $okEnvelope['requestId'] === 'req1');
$failEnvelope = JsonResponse::fail('NOT_FOUND', 'gone', [], 'req2');
TsTest::ok('error envelope shape', $failEnvelope['ok'] === false && $failEnvelope['error']['code'] === 'NOT_FOUND');
TsTest::eq('404 mapping', 404, JsonResponse::statusFor('NOT_FOUND'));
TsTest::eq('409 mapping', 409, JsonResponse::statusFor('REVISION_CONFLICT'));
TsTest::eq('403 mapping', 403, JsonResponse::statusFor('FORBIDDEN'));
TsTest::eq('422 mapping', 422, JsonResponse::statusFor('VALIDATION_FAILED'));
TsTest::eq('unknown code maps to 500', 500, JsonResponse::statusFor('SOMETHING_ELSE'));

TsTest::section('api: router');

$base    = TsTest::tempDir('api');
$user    = $base . '/user';
$system  = $base . '/system';
$bkRoot  = $base . '/backups';
$logPath = $base . '/logs/operations.jsonl';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);

copy(TsTest::fixture('path-only.xml'), $system . '/sys.xml');
copy(TsTest::fixture('malformed-unclosed.xml'), $user . '/broken.xml');

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system]);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($bkRoot);
$log     = new AuditLog($logPath);
$writer  = new TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);
$router  = new Router($fs, $catalog, $writer, $parser, new TemplateValidator(), $backup, $log);

$list = $router->handle('GET', 'list', []);
TsTest::eq('list counts the two roots', 2, $list['counts']['total']);
TsTest::ok('list reports the invalid template', $list['counts']['invalid'] >= 1);
TsTest::ok('list never includes template values', !str_contains(json_encode($list), '/mnt/user/appdata'));

TsTest::eq('search narrows the list', 1, count($router->handle('GET', 'list', ['search' => 'sys'])['templates']));

// The list exposes a display name that drops the my- prefix and .xml suffix,
// so my-alpha.xml reads "alpha" regardless of the <Name> stored inside.
$myTpl = $router->handle('POST', 'create', ['filename' => 'my-alpha.xml', 'xml' => '<?xml version="1.0"?><Container version="2"><Name>alpha</Name><Repository>r/x</Repository><Network>bridge</Network></Container>']);
$myRow = null;
foreach ($router->handle('GET', 'list', [])['templates'] as $r) {
    if ($r['filename'] === 'my-alpha.xml') {
        $myRow = $r;
    }
}
TsTest::ok('list includes a displayName field', $myRow !== null && isset($myRow['displayName']));
TsTest::eq('displayName drops the my- prefix', 'alpha', $myRow['displayName'] ?? null);

$xssXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>&lt;script&gt;alert(1)&lt;/script&gt;</Name>'
    . '<Repository>example/xss</Repository><Network>bridge</Network>'
    . '<Overview>line1&#13;line2</Overview>'
    . '<Config Name="Data" Target="/data" Default="/mnt/user/x" Mode="rw" Description="" Type="Path" Display="always" Required="true" Mask="false"/>'
    . '</Container>';
$created = $router->handle('POST', 'create', ['filename' => 'xss.xml', 'xml' => $xssXml]);
TsTest::ok('create returns a user id', str_starts_with((string)$created['id'], 'u-'));
TsTest::ok('created file exists', $fs->exists('user', 'xss.xml'));

// A taken filename is an error, never a silent overwrite: plain create has no
// revision to check and no backup has been taken yet (AGENTS rules 8 and 9).
TsTest::throwsCode(
    'create refuses a filename that already exists',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'create', ['filename' => 'xss.xml', 'xml' => $xssXml])
);

$get = $router->handle('GET', 'get', ['id' => $created['id']]);
TsTest::eq('get returns the model name', '<script>alert(1)</script>', $get['model']['container']['name']);
TsTest::eq('get includes validation', true, $get['validation']['valid']);
TsTest::eq('get lists backups (none yet)', 0, count($get['backups']));

$export = $router->handle('GET', 'export', ['id' => $created['id']]);
TsTest::eq('export is byte-exact source', hash_file('sha256', $user . '/xss.xml'), hash('sha256', (string)$export['xml']));

$batchXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>batch-a</Name><Repository>example/batch</Repository><Network>bridge</Network>'
    . '<Category>Tools: MediaApp:Video</Category><VendorNote keep="yes">preserve</VendorNote></Container>';
$batchA = $router->handle('POST', 'create', ['filename' => 'batch-a.xml', 'xml' => $batchXml]);
$batchXmlB = str_replace('<Name>batch-a</Name>', '<Name>batch-b</Name>', $batchXml);
$batchB = $router->handle('POST', 'create', ['filename' => 'batch-b.xml', 'xml' => $batchXmlB]);
$batchItems = [
    ['id' => $batchA['id'], 'revision' => $batchA['revision']],
    ['id' => $batchB['id'], 'revision' => $batchB['revision']],
];
$batchAdded = $router->handle('POST', 'batch-category', [
    'operation' => 'add',
    'values' => json_encode(['Tools:', 'Utilities:']),
    'items' => json_encode($batchItems),
]);
TsTest::eq('batch category add updates each selected template', 2, $batchAdded['counts']['succeeded']);
TsTest::eq('batch category add is idempotent for existing values', 'Tools: MediaApp:Video Utilities:', $batchAdded['results'][0]['category']);
TsTest::ok('batch category edits keep unknown XML nodes', str_contains((string)file_get_contents($user . '/batch-a.xml'), '<VendorNote keep="yes">preserve</VendorNote>'));
$staleItems = [
    ['id' => $batchA['id'], 'revision' => str_repeat('a', 64)],
    ['id' => $batchB['id'], 'revision' => $batchAdded['results'][1]['revision']],
];
$batchReplace = $router->handle('POST', 'batch-category', [
    'operation' => 'replace',
    'values' => json_encode(['Productivity:', 'Tools:']),
    'items' => json_encode($staleItems),
]);
TsTest::eq('batch reports stale template as a per-item failure', 'REVISION_CONFLICT', $batchReplace['results'][0]['code']);
TsTest::eq('batch continues after a stale item', 1, $batchReplace['counts']['succeeded']);
TsTest::eq('batch replace writes the selected XML Category values', 'Productivity: Tools:', $batchReplace['results'][1]['category']);
$batchDelete = $router->handle('POST', 'batch-delete', [
    'confirmed' => '1',
    'items' => json_encode([['id' => $batchA['id'], 'revision' => $batchAdded['results'][0]['revision']]]),
]);
TsTest::ok('batch delete removes the selected user template', !$fs->exists('user', 'batch-a.xml'));
TsTest::ok('batch delete creates a recoverable backup', isset($batchDelete['results'][0]['backup'])
    && count($backup->list($batchA['id'])) === 2);
TsTest::throwsCode('batch delete requires explicit confirmation', 'INVALID_REQUEST',
    fn() => $router->handle('POST', 'batch-delete', ['items' => json_encode($batchItems)]));
TsTest::throwsCode('batch category rejects whitespace inside a tag path', 'INVALID_REQUEST',
    fn() => $router->handle('POST', 'batch-category', [
        'operation' => 'add', 'values' => json_encode(['not one token']),
        'items' => json_encode([['id' => $batchB['id'], 'revision' => $batchReplace['results'][1]['revision']]]),
    ]));
TsTest::throwsCode('batch actions require POST', 'INVALID_REQUEST',
    fn() => $router->handle('GET', 'batch-category', []));

TsTest::throwsCode(
    'create requires POST',
    'INVALID_REQUEST',
    fn() => $router->handle('GET', 'create', ['filename' => 'y.xml', 'xml' => $xssXml])
);
TsTest::throwsCode(
    'unknown action rejected',
    'INVALID_REQUEST',
    fn() => $router->handle('GET', 'drop-tables', [])
);
TsTest::throwsCode(
    'path-like id rejected before lookup',
    'INVALID_REQUEST',
    fn() => $router->handle('GET', 'get', ['id' => '../../etc/passwd'])
);
TsTest::throwsCode(
    'oversized xml rejected',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'save', [
        'id' => $created['id'],
        'revision' => $created['revision'],
        'xml' => '<Container>' . str_repeat('x', \TemplateStudio\Config::MAX_TEMPLATE_BYTES + 8) . '</Container>',
    ])
);
TsTest::throwsCode(
    'malformed revision rejected',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'save', ['id' => $created['id'], 'revision' => 'abc', 'xml' => $xssXml])
);

TsTest::section('api: validate');

$good = $router->handle('POST', 'validate', ['xml' => $xssXml]);
TsTest::ok('valid document reported valid', $good['validation']['valid'] === true);
TsTest::eq('summary reports config count', 1, $good['summary']['configCount']);
TsTest::ok('validate returns the indented XML for the preview', isset($good['xml']) && str_contains($good['xml'], "\n  <"));

$bad = $router->handle('POST', 'validate', ['xml' => '<?xml version="1.0"?><Container><Name>unclosed</Container>']);
TsTest::ok('malformed document is a validation result, not an exception', $bad['validation']['valid'] === false);
TsTest::eq('malformed result carries a code', 'malformed-xml', $bad['validation']['errors'][0]['code']);

TsTest::section('api: mutations');

$saved = $router->handle('POST', 'save', [
    'id'       => $created['id'],
    'revision' => $created['revision'],
    'xml'      => str_replace('example/xss', 'example/xss2', $xssXml),
]);
TsTest::ok('save returns a new revision', $saved['revision'] !== $created['revision']);
TsTest::ok('save returns a backup name', isset($saved['backup']) && $saved['backup'] !== '');

TsTest::throwsCode(
    'stale revision returns REVISION_CONFLICT',
    'REVISION_CONFLICT',
    fn() => $router->handle('POST', 'save', [
        'id' => $created['id'], 'revision' => $created['revision'], 'xml' => $xssXml,
    ])
);

$dup = $router->handle('POST', 'duplicate', ['id' => $created['id'], 'name' => 'copy name']);
TsTest::ok('duplicate creates a user template', $fs->exists('user', (string)$dup['filename']));
TsTest::eq('duplicate applies the new name', 'copy name', $router->handle('GET', 'get', ['id' => $dup['id']])['model']['container']['name']);

// Duplicating twice under the same name targets the same filename, so the
// writer allocates a free one (…-2.xml) instead of overwriting the first copy.
// Create is the opposite: an explicit filename that is taken is an error.
$dupAgain = $router->handle('POST', 'duplicate', ['id' => $created['id'], 'name' => 'copy name']);
TsTest::ok('the second duplicate gets its own filename', $dupAgain['filename'] !== $dup['filename']);
TsTest::ok(
    'both copies exist on disk',
    $fs->exists('user', (string)$dup['filename']) && $fs->exists('user', (string)$dupAgain['filename'])
);
TsTest::eq(
    'the first duplicate is not overwritten',
    'copy name',
    $router->handle('GET', 'get', ['id' => $dup['id']])['model']['container']['name']
);

// A duplicate without an explicit name re-derives the container name from the
// new filename (dropping .xml and the my- convention), so my-<x>-copy.xml no
// longer shows the source's stale <Name>.
$dupNoName = $router->handle('POST', 'duplicate', ['id' => $created['id']]);
TsTest::ok('duplicate without a name still creates a file', $fs->exists('user', (string)$dupNoName['filename']));
$dupName = $router->handle('GET', 'get', ['id' => $dupNoName['id']])['model']['container']['name'] ?? '';
TsTest::ok('a name-less duplicate derives a fresh container name', $dupName !== '' && $dupName !== 'xss');

$backups = $router->handle('GET', 'backups', ['id' => $created['id']]);
TsTest::ok('backups endpoint lists the save snapshot', count($backups['backups']) >= 1);
$restoreName = (string)$backups['backups'][0]['name'];
$restored = $router->handle('POST', 'restore', ['id' => $created['id'], 'backup' => $restoreName]);
TsTest::ok('restore returns a new revision', isset($restored['revision']));

TsTest::section('api: deleting a backup');

// Backups are the recovery path, so deletion is per-version and confirmed, and
// it never touches the template file itself.
$backupList = $router->handle('GET', 'backups', ['id' => $created['id']])['backups'];
$countBefore = count($backupList);
$victim = (string)$backupList[0]['name'];

TsTest::throwsCode(
    'deleting a backup requires confirmation',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'deletebackup', ['id' => $created['id'], 'backup' => $victim])
);

$removedBackup = $router->handle('POST', 'deletebackup', [
    'id' => $created['id'], 'backup' => $victim, 'confirmed' => '1',
]);
TsTest::ok('the backup file is gone from flash', !is_file($base . '/backups/' . $created['id'] . '/' . $victim));
TsTest::eq('the remaining versions are reported', $countBefore - 1, count($removedBackup['backups']));
TsTest::ok('the template file itself was not touched', $fs->exists('user', 'xss.xml'));

TsTest::throwsCode(
    'an unknown backup name is NOT_FOUND',
    'NOT_FOUND',
    fn() => $router->handle('POST', 'deletebackup', [
        'id' => $created['id'], 'backup' => '20000101T000000Z-0001-deadbeef-x.xml', 'confirmed' => '1',
    ])
);
TsTest::throwsCode(
    'a backup of a template that no longer exists cannot be deleted',
    'NOT_FOUND',
    fn() => $router->handle('POST', 'deletebackup', ['id' => 'u-aaaaaaaaaaaa', 'backup' => $victim, 'confirmed' => '1'])
);

$current = $fs->read('user', 'xss.xml');
TsTest::throwsCode(
    'delete requires explicit confirmation',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'delete', ['id' => $created['id'], 'revision' => $current['revision']])
);
$deleted = $router->handle('POST', 'delete', [
    'id' => $created['id'], 'revision' => $current['revision'], 'confirmed' => '1',
]);
TsTest::ok('confirmed delete removes the file', !$fs->exists('user', 'xss.xml'));
TsTest::ok('delete reports the backup', isset($deleted['backup']));

TsTest::section('api: system templates are read-only');

$sysId = TemplateCatalog::idFor('system', 'sys.xml');
$sysGet = $router->handle('GET', 'get', ['id' => $sysId]);
TsTest::ok('system template is readable', $sysGet['template']['origin'] === 'system');
TsTest::eq('batch category refuses read-only system templates', 'FORBIDDEN',
    $router->handle('POST', 'batch-category', [
        'operation' => 'add', 'values' => json_encode(['Tools:']),
        'items' => json_encode([['id' => $sysId, 'revision' => $sysGet['template']['revision']]]),
    ])['results'][0]['code']);
TsTest::throwsCode(
    'system template cannot be saved',
    'FORBIDDEN',
    fn() => $router->handle('POST', 'save', [
        'id' => $sysId, 'revision' => str_repeat('a', 64), 'xml' => $xssXml,
    ])
);
TsTest::throwsCode(
    'system template cannot be deleted',
    'FORBIDDEN',
    fn() => $router->handle('POST', 'delete', [
        'id' => $sysId, 'revision' => str_repeat('a', 64), 'confirmed' => '1',
    ])
);

TsTest::section('ui: rendering and escaping');

// Dedicated template: the duplicate above was renamed, so its Name no longer
// carries markup. This one keeps a script tag in <Name> to prove escaping.
$router->handle('POST', 'create', ['filename' => 'xss-escape.xml', 'xml' => $xssXml]);
TsTest::ok('template with a script tag name is stored', $fs->exists('user', 'xss-escape.xml'));

$page = PageView::render(['view' => 'list'], 'csrf-test', $catalog, $backup);
TsTest::ok('list page renders', str_contains($page, 'Template Studio'));
TsTest::ok('list page carries the CSRF token', str_contains($page, 'data-csrf="csrf-test"'));
TsTest::ok('list page has the search form', str_contains($page, 'name="search"'));
// FR-001 asks the list to show the category. The Configs column was shown for
// a while and then dropped by user request: the count is already in the row
// summary on the edit page, and in the list it only cost width.
TsTest::ok('list page shows the Category column and no Configs column',
    str_contains($page, 'ts-col-category') && str_contains($page, '>Category</th>')
    && !str_contains($page, 'ts-col-configs') && !str_contains($page, '>Configs</th>'));
TsTest::ok('list page renders user-template batch controls', str_contains($page, 'data-batch-item')
    && str_contains($page, 'data-action="batch-delete"')
    && str_contains($page, 'data-action="batch-category-add"')
    && str_contains($page, 'data-action="batch-category-replace"'));
TsTest::ok('list page shows origin badges', str_contains($page, 'ts-badge-user'));
TsTest::ok('list page flags the malformed template', str_contains($page, 'ts-status-bad'));
TsTest::ok('styles use the cacheable plugin asset URL', str_contains($page, '<link rel="stylesheet" href="/plugins/template-studio/assets/css/app.css?v='));
TsTest::ok('script uses the cacheable plugin asset URL', str_contains($page, '<script defer src="/plugins/template-studio/assets/js/app.js?v='));
TsTest::ok('page HTML no longer embeds CSS or JavaScript', !str_contains($page, '<style>') && !str_contains($page, 'Template Studio — UI actions.'));

$copyRow = null;
foreach ($catalog->list() as $row) {
    if ($row['name'] === 'copy name') {
        $copyRow = $row;
    }
}
TsTest::ok('duplicated template is listed', $copyRow !== null);

// The list now shows a display name derived from the filename (safe), but the
// editor title still shows the raw <Name>, which is untrusted file content and
// must be escaped there.
$escapedPage = PageView::render(['view' => 'list', 'search' => 'xss-escape'], 'csrf-test', $catalog, $backup);
TsTest::ok('raw script tag is not emitted in the list', !str_contains($escapedPage, '<script>alert(1)</script>'));

$xssEdit = PageView::render(['view' => 'edit', 'id' => TemplateCatalog::idFor('user', 'xss-escape.xml')], 'csrf-test', $catalog, $backup);
TsTest::ok('the editor title HTML-escapes the container name', str_contains($xssEdit, '&lt;script&gt;alert(1)&lt;/script&gt;'));
TsTest::ok('raw script tag is not emitted in the editor', !str_contains($xssEdit, '<script>alert(1)</script>'));

$edit = PageView::render(['view' => 'edit', 'id' => $created['id']], 'csrf-test', $catalog, $backup);
TsTest::ok('edit page handled a deleted template gracefully', str_contains($edit, 'not found') || str_contains($edit, 'Error code'));

$edit = PageView::render(['view' => 'edit', 'id' => (string)$copyRow['id']], 'csrf-test', $catalog, $backup);
TsTest::ok('edit page renders the XML textarea', str_contains($edit, 'id="ts-xml"'));
TsTest::ok('edit page carries the revision', str_contains($edit, 'name="revision"'));
// Validate was folded into Save: there is no separate Validate button any more,
// and Save validates before it writes.
TsTest::ok('edit page has a save action', str_contains($edit, 'data-action="save"'));
TsTest::ok('edit page has no separate validate button', !str_contains($edit, 'data-action="validate"'));

$sysEdit = PageView::render(['view' => 'edit', 'id' => $sysId], 'csrf-test', $catalog, $backup);
TsTest::ok('system template editor is read-only', str_contains($sysEdit, 'readonly'));
TsTest::ok('system template editor hides save', !str_contains($sysEdit, 'data-action="save"'));

$noCsrf = PageView::render(['view' => 'list'], null, $catalog, $backup);
TsTest::ok('missing CSRF token disables mutations', str_contains($noCsrf, 'disabled'));
TsTest::ok('missing CSRF token is explained', str_contains($noCsrf, 'No CSRF token'));

$diagnostics = PageView::render(['view' => 'diagnostics'], 'csrf-test', $catalog, $backup);
TsTest::ok('diagnostics view still renders', str_contains($diagnostics, 'Phase 0 Status'));

// `view=new` is now a chooser; the filename field, the starter XML and the
// .xml picker live in the modes it links to. Both halves are asserted, so the
// page cannot silently lose a way in.
$chooserPage = PageView::render(['view' => 'new'], 'csrf-test', $catalog, $backup);
TsTest::ok('the Add Template page is a chooser', str_contains($chooserPage, 'ts-mode-grid'));
TsTest::ok('the chooser offers every way in', substr_count($chooserPage, 'class="ts-mode-card"') === 5);

$newPage = PageView::render(['view' => 'new', 'mode' => 'manual'], 'csrf-test', $catalog, $backup);
TsTest::ok('manual creation has a filename field', str_contains($newPage, 'name="filename"'));
TsTest::ok('manual creation ships a valid starter XML', str_contains($newPage, 'my-container.xml') && str_contains($newPage, 'data-action="create"'));

$xmlPage = PageView::render(['view' => 'new', 'mode' => 'xml'], 'csrf-test', $catalog, $backup);
TsTest::ok('the xml import offers a picker', str_contains($xmlPage, 'id="ts-import"') && str_contains($xmlPage, 'type="file"'));

$createdFromStarter = $router->handle('POST', 'create', ['filename' => 'starter.xml', 'xml' => PageView::STARTER_XML]);
TsTest::eq('starter XML passes the compatibility profile', 'my-container', $router->handle('GET', 'get', ['id' => $createdFromStarter['id']])['model']['container']['name']);

TsTest::section('api: malformed template recovery');

$brokenId  = TemplateCatalog::idFor('user', 'broken.xml');
$brokenGet = $router->handle('GET', 'get', ['id' => $brokenId]);
TsTest::eq('get returns a null model for malformed XML', null, $brokenGet['model']);
TsTest::eq('get reports malformed-xml', 'malformed-xml', $brokenGet['validation']['errors'][0]['code']);
TsTest::ok('get still returns template metadata', $brokenGet['template']['filename'] === 'broken.xml');
TsTest::ok('get exposes a parse error message', isset($brokenGet['parseError']['message']));

$brokenPage = PageView::render(['view' => 'edit', 'id' => $brokenId], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('malformed template still opens in the editor', str_contains($brokenPage, 'id="ts-xml"'));
TsTest::ok('malformed template is flagged in the UI', str_contains($brokenPage, 'malformed-xml'));
TsTest::ok('malformed template keeps its raw source', str_contains($brokenPage, '&lt;Container'));
TsTest::ok('malformed template can be repaired and saved', str_contains($brokenPage, 'data-action="save"'));

$editNoCsrf = PageView::render(['view' => 'edit', 'id' => (string)$copyRow['id']], null, $catalog, $backup, $log);
TsTest::ok('save is disabled without a CSRF token', str_contains($editNoCsrf, 'data-action="save" disabled'));

TsTest::section('api: activity log');

$activity = $router->handle('GET', 'activity', []);
TsTest::ok('activity lists operations', count($activity['entries']) >= 3);
$actions = array_column($activity['entries'], 'action');
TsTest::ok('activity records create', in_array('create', $actions, true));
TsTest::ok('activity records save', in_array('save', $actions, true));
TsTest::ok('activity records delete', in_array('delete', $actions, true));
TsTest::ok('activity is newest first', ($activity['entries'][0]['action'] ?? '') === 'create');
TsTest::ok('activity names the template file', str_contains(json_encode($activity['entries']), 'xss.xml'));
TsTest::ok('activity never contains Config values', !str_contains(json_encode($activity), '/mnt/user/x'));
// The reader's whitelist is AuditLog::CONTEXT_KEYS, the same constant the
// writer filters on. A second hand-written array here drifted from it once.
$allowedKeys = array_merge(['ts', 'action'], \TemplateStudio\Service\AuditLog::CONTEXT_KEYS);
$keysOk = true;
foreach ($activity['entries'] as $entry) {
    if (array_diff(array_keys($entry), $allowedKeys) !== []) {
        $keysOk = false;
    }
}
TsTest::ok('activity entries expose only whitelisted keys', $keysOk);

TsTest::eq('activity limit is clamped to a minimum of 1', 1, count($router->handle('GET', 'activity', ['limit' => '0'])['entries']));

$activityPage = PageView::render(['view' => 'list'], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('list page shows recent activity', str_contains($activityPage, 'Recent activity'));
TsTest::ok('activity panel shows the action', str_contains($activityPage, 'ts-activity'));

TsTest::section('api: deleted templates stay recoverable');

$goneXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>api-gone</Name><Repository>example/api-gone</Repository><Network>bridge</Network></Container>';
$gone = $router->handle('POST', 'create', ['filename' => 'api-gone.xml', 'xml' => $goneXml]);
$router->handle('POST', 'delete', ['id' => $gone['id'], 'revision' => $gone['revision'], 'confirmed' => '1']);

$goneBackups = $router->handle('GET', 'backups', ['id' => $gone['id']]);
TsTest::ok('backups still lists after the delete', ($goneBackups['deleted'] ?? false) === true);
TsTest::eq('the deleted template has no catalog row', null, $goneBackups['template']);
TsTest::ok('the backup can be restored', ($goneBackups['recoverable'] ?? false) === true);

$recoverable = $router->handle('GET', 'recoverable', []);
$ids = array_column($recoverable['rows'], 'id');
TsTest::ok('recoverable lists the deleted template', in_array($gone['id'], $ids, true));
$goneRow = null;
foreach ($recoverable['rows'] as $row) {
    if ($row['id'] === $gone['id']) {
        $goneRow = $row;
    }
}
TsTest::eq('recoverable names the filename to restore', 'api-gone.xml', $goneRow['filename'] ?? null);
$liveIds = array_column($catalog->list(), 'id');
TsTest::ok('recoverable never lists a live template', array_intersect($ids, $liveIds) === []);

$notRecoverable = PageView::render(['view' => 'list'], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('list page offers the deleted template', str_contains($notRecoverable, 'data-recovered="1"'));
TsTest::ok('list page shows the recovery panel', str_contains($notRecoverable, 'Deleted templates'));

$recovered = $router->handle('POST', 'restore', ['id' => $gone['id'], 'backup' => $goneBackups['backups'][0]['name']]);
TsTest::eq('restore recreates the deleted file', 'api-gone.xml', $recovered['filename'] ?? null);
TsTest::ok('restore reports it was a recovery', ($recovered['recovered'] ?? false) === true);
TsTest::ok('the file is back on disk', is_file($user . '/api-gone.xml'));
TsTest::ok('recoverable no longer lists it', !in_array($gone['id'], array_column($router->handle('GET', 'recoverable', [])['rows'], 'id'), true));
TsTest::ok('the restored template is listed again', in_array($gone['id'], array_column($router->handle('GET', 'list', [])['templates'], 'id'), true));

TsTest::section('api: forget a deleted template (purge its backups)');

$forgetXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>api-forget</Name><Repository>example/api-forget</Repository><Network>bridge</Network></Container>';
$forget = $router->handle('POST', 'create', ['filename' => 'api-forget.xml', 'xml' => $forgetXml]);
$router->handle('POST', 'delete', ['id' => $forget['id'], 'revision' => $forget['revision'], 'confirmed' => '1']);

TsTest::ok('the forgotten candidate is recoverable', in_array($forget['id'], array_column($router->handle('GET', 'recoverable', [])['rows'], 'id'), true));

TsTest::throwsCode(
    'forgetting requires confirmation',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'purgedeleted', ['id' => $forget['id']])
);

$purged = $router->handle('POST', 'purgedeleted', ['id' => $forget['id'], 'confirmed' => '1']);
TsTest::ok('purge reports removed versions', ($purged['versions'] ?? 0) >= 1);
TsTest::ok('recoverable no longer lists the forgotten template', !in_array($forget['id'], array_column($router->handle('GET', 'recoverable', [])['rows'], 'id'), true));
TsTest::ok('forgotten backups are gone from disk', $router->handle('GET', 'backups', ['id' => $forget['id']])['backups'] === []);

TsTest::throwsCode(
    'a live template cannot be purged this way',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'purgedeleted', ['id' => $gone['id'], 'confirmed' => '1'])
);

$purgeUi = PageView::render(['view' => 'list'], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('the recovery panel offers a Delete action', str_contains($purgeUi, 'data-action="purgedeleted"'));

/*
 * "Clear plugin data".
 *
 * Uninstall keeps flash state on purpose (rule 8), so both list-view panels
 * come back populated after a reinstall. This action is the explicit way to
 * drop that state, and the two scopes must stay distinct: forgetting orphaned
 * backups may never cost a live template its restore points.
 */
TsTest::section('api: clear plugin data');

$orphanXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>api-orphan</Name><Repository>example/api-orphan</Repository><Network>bridge</Network></Container>';
$orphan = $router->handle('POST', 'create', ['filename' => 'api-orphan.xml', 'xml' => $orphanXml]);
$router->handle('POST', 'delete', ['id' => $orphan['id'], 'revision' => $orphan['revision'], 'confirmed' => '1']);

$liveXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>api-live</Name><Repository>example/api-live</Repository><Network>bridge</Network></Container>';
$live = $router->handle('POST', 'create', ['filename' => 'api-live.xml', 'xml' => $liveXml]);
$router->handle('POST', 'backup-create', ['id' => $live['id']]);

$dataUi = PageView::render(['view' => 'settings'], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('the settings page renders the plugin data panel', str_contains($dataUi, 'data-action="purge-plugin-data"'));
TsTest::ok('both purge scopes are offered', str_contains($dataUi, 'data-scope="orphans"') && str_contains($dataUi, 'data-scope="all"'));

TsTest::throwsCode(
    'clearing plugin data requires confirmation',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'purge-plugin-data', ['scope' => 'orphans'])
);
TsTest::throwsCode(
    'an unknown purge scope is rejected',
    'INVALID_REQUEST',
    fn() => $router->handle('POST', 'purge-plugin-data', ['scope' => 'everything', 'confirmed' => '1'])
);
TsTest::throwsCode(
    'clearing plugin data requires POST',
    'INVALID_REQUEST',
    fn() => $router->handle('GET', 'purge-plugin-data', ['confirmed' => '1'])
);

$log->record('save', ['filename' => 'api-live.xml']);
TsTest::ok('the log exists before the purge', is_file($logPath));

$orphanPurge = $router->handle('POST', 'purge-plugin-data', ['scope' => 'orphans', 'confirmed' => '1']);
TsTest::ok('the orphan scope forgot at least this deleted template', ($orphanPurge['templates'] ?? 0) >= 1);
TsTest::ok('the orphan scope reports removed versions', ($orphanPurge['versions'] ?? 0) >= 1);
TsTest::ok('the orphaned backups are gone', $router->handle('GET', 'backups', ['id' => $orphan['id']])['backups'] === []);
TsTest::ok('a live template keeps its backups', $router->handle('GET', 'backups', ['id' => $live['id']])['backups'] !== []);
TsTest::ok('the live template is still listed', in_array($live['id'], array_column($router->handle('GET', 'list', [])['templates'], 'id'), true));

$activityAfter = $log->tail(50);
TsTest::ok('every previous log entry is gone', $activityAfter === []);
// A single surviving line would be enough for AuditLog::tail() to return a row,
// which made the Recent activity panel reappear after a reinstall on hardware.
TsTest::ok('no audit line survives the purge itself', !file_exists($logPath) && $activityAfter === []);
TsTest::ok('the purge response names the empty recovery list',
    ($orphanPurge['rows'] ?? null) === (new \TemplateStudio\Service\RecoveryIndex($catalog, $backup))->rows());

$allPurge = $router->handle('POST', 'purge-plugin-data', ['scope' => 'all', 'confirmed' => '1']);
TsTest::ok('the all scope drops the live template backups too', $router->handle('GET', 'backups', ['id' => $live['id']])['backups'] === []);
TsTest::ok('the all scope leaves the template file itself alone', is_file($user . '/api-live.xml'));
TsTest::ok('the all scope reports the discarded versions', ($allPurge['versions'] ?? 0) >= 1);
// freedBytes must account for backup versions too: the first version reported
// 0 B while removing eight of them, which made the response self-contradictory.
TsTest::ok('freedBytes includes the removed backups',
    ($allPurge['freedBytes'] ?? 0) >= ($allPurge['backupBytes'] ?? 0)
    && ($allPurge['freedBytes'] ?? 0) > 0);
TsTest::ok('the purge summary counts a live template separately from a deleted one',
    isset($allPurge['summary']['liveTemplates']) && ($allPurge['summary']['orphanTemplates'] ?? -1) === 0);
// Nothing survives, so neither panel can render a leftover: this is the defect
// the on-device round found after the first version kept one audit line.
TsTest::ok('the recovery panel is gone after clearing', !str_contains(PageView::render(['view' => 'list'], 'csrf-test', $catalog, $backup, $log), 'Deleted templates'));
TsTest::ok('the activity panel is gone after clearing', !str_contains(PageView::render(['view' => 'list'], 'csrf-test', $catalog, $backup, $log), 'Recent activity'));
TsTest::ok('the purge leaves no log file behind', !file_exists($logPath) || filesize($logPath) === 0);

/*
 * The settings files live under the fixed plugin directory, which a test must
 * never write to. Exercise the purger directly with a temporary root so the
 * removal path is still covered.
 */
$purgeBase = TsTest::tempDir('purge');
@mkdir($purgeBase . '/backups', 0700, true);
@mkdir($purgeBase . '/logs', 0700, true);
file_put_contents($purgeBase . '/backups/retention.json', "{\"version\":1}\n");
file_put_contents($purgeBase . '/validation-settings.json', "{\"version\":1}\n");
file_put_contents($purgeBase . '/logs/operations.jsonl', "{\"ts\":\"x\",\"action\":\"save\"}\n");
file_put_contents($purgeBase . '/logs/operations.jsonl.1', "{\"ts\":\"x\",\"action\":\"save\"}\n");

$purgeLog   = new AuditLog($purgeBase . '/logs/operations.jsonl');
$purgeBack  = new BackupManager($purgeBase . '/backups');
$purger     = new \TemplateStudio\Service\PluginDataPurger($purgeBack, $purgeLog, $catalog, $purgeBase);
$purgeSummary = $purger->summary();
TsTest::eq('the summary counts the settings files it would drop', 2, $purgeSummary['settings']);
TsTest::ok('the summary counts the log bytes', $purgeSummary['logBytes'] > 0);

$purger->purge(\TemplateStudio\Service\PluginDataPurger::SCOPE_ORPHANS);
TsTest::ok('the retention policy is removed', !file_exists($purgeBase . '/backups/retention.json'));
TsTest::ok('the validation settings are removed', !file_exists($purgeBase . '/validation-settings.json'));
TsTest::ok('the rotated log is removed too', !file_exists($purgeBase . '/logs/operations.jsonl.1'));
TsTest::ok('no log is rewritten after the purge', !file_exists($purgeBase . '/logs/operations.jsonl')
    && $purgeLog->tail(10) === []);

TsTest::section('api: structured field edit (apply)');

$fieldsXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>api-fields</Name><Repository>example/api-fields</Repository><Network>bridge</Network>'
    . '<Config Name="Data" Target="/data" Default="/mnt/user/appdata/api" Mode="rw" Description="Data"'
    . ' Type="Path" Display="always" Required="true" Mask="false"/>'
    . '<VendorThing>keep</VendorThing></Container>';
$fieldsTpl = $router->handle('POST', 'create', ['filename' => 'api-fields.xml', 'xml' => $fieldsXml]);
$fieldsId  = (string)$fieldsTpl['id'];

$applied = $router->handle('POST', 'apply', [
    'id'       => $fieldsId,
    'revision' => (string)$fieldsTpl['revision'],
    'fields'   => json_encode(['container' => ['Name' => 'api-fields-2', 'Description' => 'set by fields']]),
]);
TsTest::eq('apply reports the new name in the model', 'api-fields-2', $applied['model']['container']['name'] ?? null);
TsTest::eq('apply model revision matches the saved revision', $applied['revision'], $applied['model']['source']['sha256'] ?? null);
TsTest::ok('apply produced a new revision', ($applied['revision'] ?? '') !== (string)$fieldsTpl['revision']);
$onDiskFields = (string)file_get_contents($user . '/api-fields.xml');
TsTest::ok('apply wrote the new name to flash', str_contains($onDiskFields, '<Name>api-fields-2</Name>'));
TsTest::ok('apply kept the unknown element', str_contains($onDiskFields, '<VendorThing>keep</VendorThing>'));

$configId = '';
foreach ($router->handle('GET', 'get', ['id' => $fieldsId])['model']['configs'] as $cfg) {
    if (($cfg['name'] ?? '') === 'Data') {
        $configId = (string)$cfg['id'];
    }
}
TsTest::ok('the config id is available for editing', $configId !== '');
$afterAttr = $router->handle('POST', 'apply', [
    'id'       => $fieldsId,
    'revision' => (string)$applied['revision'],
    'fields'   => json_encode(['attributes' => [['id' => $configId, 'attributes' => ['Target' => '/data/v2']]]]),
]);
TsTest::ok('apply can edit a config attribute', str_contains((string)file_get_contents($user . '/api-fields.xml'), 'Target="/data/v2"'));

$staleApply = null;
try {
    $router->handle('POST', 'apply', [
        'id'       => $fieldsId,
        'revision' => (string)$fieldsTpl['revision'],
        'fields'   => json_encode(['container' => ['Name' => 'stale']]),
    ]);
} catch (\TemplateStudio\Error\TemplateStudioException $e) {
    $staleApply = $e->errorCode;
}
TsTest::eq('apply rejects a stale revision', 'REVISION_CONFLICT', $staleApply);
TsTest::ok('the refused apply changed nothing', str_contains((string)file_get_contents($user . '/api-fields.xml'), '<Name>api-fields-2</Name>'));

$badField = null;
try {
    $router->handle('POST', 'apply', [
        'id'       => $fieldsId,
        'revision' => (string)$afterAttr['revision'],
        'fields'   => json_encode(['container' => ['NotAField' => 'x']]),
    ]);
} catch (\TemplateStudio\Error\TemplateStudioException $e) {
    $badField = $e->errorCode;
}
TsTest::eq('apply refuses a field outside the whitelist', 'INVALID_REQUEST', $badField);

$badJson = null;
try {
    $router->handle('POST', 'apply', ['id' => $fieldsId, 'revision' => (string)$afterAttr['revision'], 'fields' => 'not-json']);
} catch (\TemplateStudio\Error\TemplateStudioException $e) {
    $badJson = $e->errorCode;
}
TsTest::eq('apply refuses a non-JSON payload', 'INVALID_REQUEST', $badJson);

TsTest::section('api: preview is a dry run');

// Preview exists so the UI can show the resulting XML (and its validation)
// before a change becomes a backup plus a write. It must not touch anything.
$beforePreview  = (string)file_get_contents($user . '/api-fields.xml');
$backupsBefore  = count($backup->list($fieldsId));

$preview = $router->handle('POST', 'preview', [
    'id'     => $fieldsId,
    'fields' => json_encode(['container' => ['Name' => 'preview-only']]),
]);
TsTest::ok('preview returns the XML Apply would write', str_contains((string)$preview['xml'], '<Name>preview-only</Name>'));
// Apply formats the document, so the preview must show the same indented
// bytes the write would produce, not a single-line blob.
TsTest::ok('preview returns indented XML', str_contains((string)$preview['xml'], "\n  <Name>preview-only</Name>"));
TsTest::ok('preview reports the change as changed', ($preview['changed'] ?? null) === true);
TsTest::ok('preview reports the result as valid', ($preview['valid'] ?? null) === true);
TsTest::eq('preview wrote nothing to flash', $beforePreview, (string)file_get_contents($user . '/api-fields.xml'));
TsTest::eq('preview created no backup', $backupsBefore, count($backup->list($fieldsId)));

$diffBackupName = $backup->list($fieldsId)[0]['name'] ?? '';
$backupDiff = $router->handle('GET', 'diff', ['id' => $fieldsId, 'backup' => $diffBackupName]);
TsTest::ok('diff compares a template with a selected backup', ($backupDiff['removed'] ?? 0) > 0 && ($backupDiff['added'] ?? 0) > 0);
TsTest::eq('diff does not write to the current template', $beforePreview, (string)file_get_contents($user . '/api-fields.xml'));
$unsafeDiffCode = null;
try {
    $router->handle('GET', 'diff', ['id' => $fieldsId, 'backup' => '../outside.xml']);
} catch (\TemplateStudio\Error\TemplateStudioException $e) {
    $unsafeDiffCode = $e->errorCode;
}
TsTest::eq('diff refuses path-like backup names', 'PATH_NOT_ALLOWED', $unsafeDiffCode);

$existingConfig = $router->handle('GET', 'get', ['id' => $fieldsId])['model']['configs'][0] ?? null;
TsTest::ok('preview fixture has an existing Config entry', is_array($existingConfig));
if (is_array($existingConfig)) {
    $configPreview = $router->handle('POST', 'preview', [
        'id' => $fieldsId,
        'fields' => json_encode(['attributes' => [[
            'id' => $existingConfig['id'],
            'attributes' => ['Target' => '/preview-target'],
        ]]]),
    ]);
    TsTest::ok('preview includes changed existing Config attributes', str_contains((string)$configPreview['xml'], 'Target="/preview-target"'));
    TsTest::ok('existing Config attribute preview is marked changed', ($configPreview['changed'] ?? null) === true);
    TsTest::eq('existing Config preview remains a dry run', $beforePreview, (string)file_get_contents($user . '/api-fields.xml'));
}

$unchanged = $router->handle('POST', 'preview', ['id' => $fieldsId, 'fields' => json_encode([])]);
TsTest::ok('an empty change set is reported as unchanged', ($unchanged['changed'] ?? null) === false);

// Validation is computed from a fresh parse of the produced bytes, exactly
// like save() does, so a preview cannot promise something the write refuses.
$invalidPreview = $router->handle('POST', 'preview', [
    'id'     => $fieldsId,
    'fields' => json_encode(['container' => ['Name' => '']]),
]);
TsTest::ok('preview flags an invalid result', ($invalidPreview['valid'] ?? null) === false);
TsTest::ok('preview lists the error it found', count($invalidPreview['errors'] ?? []) > 0);

$previewGet = null;
try {
    $router->handle('GET', 'preview', ['id' => $fieldsId, 'fields' => '{}']);
} catch (\TemplateStudio\Error\TemplateStudioException $e) {
    $previewGet = $e->errorCode;
}
TsTest::eq('preview must be POST', 'INVALID_REQUEST', $previewGet);

$composeSource = "services:\n  app:\n    image: example/app\n    depends_on:\n      - db\n  db:\n    image: postgres:16\n";
$composePreview = $router->handle('POST', 'compose-preview', ['source' => $composeSource, 'prefix' => 'api-compose']);
TsTest::eq('Compose API previews separate services', 2, count($composePreview['services']));
TsTest::eq('Compose preview is read-only', false, file_exists($user . '/my-api-compose-app.xml'));
$composeCreate = $router->handle('POST', 'compose-import', [
    'source' => $composeSource, 'prefix' => 'api-compose', 'services' => '["app","db"]',
]);
TsTest::eq('Compose import creates each selected service independently', 2, $composeCreate['created']);
TsTest::ok('Compose import uses generated filenames', file_exists($user . '/my-api-compose-app.xml') && file_exists($user . '/my-api-compose-db.xml'));

// Guard against the two action lists drifting apart: anything that mutates
// must be POST-only, and preview rides along for the payload it carries.
$missingPostOnly = array_values(array_diff(\TemplateStudio\Api\Router::MUTATIONS, \TemplateStudio\Api\Router::POST_ONLY));
TsTest::eq('every mutation is POST-only', [], $missingPostOnly);
$notActions = array_values(array_diff(\TemplateStudio\Api\Router::POST_ONLY, \TemplateStudio\Api\Router::ACTIONS));
TsTest::eq('every POST-only action is routable', [], $notActions);
TsTest::ok('diff is a read action, not a mutation', in_array('diff', \TemplateStudio\Api\Router::ACTIONS, true)
    && !in_array('diff', \TemplateStudio\Api\Router::POST_ONLY, true));

$editFieldsPage = PageView::render(['view' => 'edit', 'id' => $fieldsId], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('the edit page offers the field editor', str_contains($editFieldsPage, 'id="ts-fields"'));
// One save action for the whole document. The panel writes into the source as
// the user types, so a second "Apply fields" button would offer the same write
// twice and disagree with the editor whenever the two were not in step.
TsTest::ok('the edit page has exactly one save action',
    str_contains($editFieldsPage, 'data-action="save"')
    && !str_contains($editFieldsPage, 'data-action="apply"')
    && !str_contains($editFieldsPage, 'data-action="preview"'));
TsTest::ok('the panel says its edits go into the XML',
    str_contains($editFieldsPage, 'written into the XML below'));
TsTest::ok('the field editor carries config ids for editing', str_contains($editFieldsPage, 'data-attribute="Target"'));
// The form must know each field's original value: the change set sends only
// what the user edited, so untouched attributes are never rewritten.
TsTest::ok('every container field records its original value', substr_count($editFieldsPage, 'data-original=') >= 12);
TsTest::ok('the field editor offers ordering and a single preview', str_contains($editFieldsPage, 'data-move="up"')
    && str_contains($editFieldsPage, 'data-action="source-preview"')
    && str_contains($editFieldsPage, '>Preview</button>')
    && !str_contains($editFieldsPage, 'Preview source XML'));
TsTest::ok('the field editor provides disabled undo and redo controls', str_contains($editFieldsPage, 'data-action="undo-fields" disabled')
    && str_contains($editFieldsPage, 'data-action="redo-fields" disabled'));
TsTest::ok('type-specific controls retain their hidden values in the form', str_contains($editFieldsPage, 'data-visible-types="Path,Port,Device"')
    && str_contains($editFieldsPage, 'data-visible-types="Variable" hidden'));
// "Add an entry" is gone: every card here is an entry of the document, and a
// new one is created by copying an existing card (which the server writes and
// the panel is re-rendered from). There is no skeleton, no `data-new`, and no
// second way to describe an entry that does not exist yet.
TsTest::ok('the panel no longer ships an add-entry skeleton',
    !str_contains($editFieldsPage, 'data-action="add-entry"')
    && !str_contains($editFieldsPage, 'id="ts-add-template"')
    && !str_contains($editFieldsPage, 'data-new='));
TsTest::ok('the entry list is still the panel body', str_contains($editFieldsPage, 'id="ts-config-list"'));
TsTest::ok('an entry can still be copied', str_contains($editFieldsPage, 'data-duplicate-entry'));
TsTest::ok('cards are addressed by document position, not a derived hash',
    str_contains($editFieldsPage, 'data-config-entry="#0"')
    && !preg_match('/data-config-entry="cfg-[a-f0-9]{12}"/', $editFieldsPage));
TsTest::ok('every entry can have its Name edited', str_contains($editFieldsPage, 'data-attribute="Name"'));
TsTest::ok('field feedback has a local flash target', str_contains($editFieldsPage, 'id="ts-flash-local"'));
TsTest::ok('the source buttons have their own flash target', str_contains($editFieldsPage, 'id="ts-flash-editor"'));
// The API cannot live on the page URL: nginx routes /Tools/... through
// webGui/template.php, which writes the page layout before the body is
// evaluated, so a JSON envelope arrives inside an HTML document.
TsTest::ok('the page exposes the API path to the script', str_contains($editFieldsPage, 'data-api="/plugins/template-studio/api.php"'));
// Duplicate/Download now live on the list page only (user request #7), so the
// editor must NOT emit an export link; the list page still offers Download via
// the same API path, keeping the download off the page URL.
TsTest::ok('the editor drops the download link (it lives on the list page)', !str_contains($editFieldsPage, 'action=export'));
TsTest::ok('the page renders an in-page confirm dialog', str_contains($editFieldsPage, 'id="ts-dialog"'));
TsTest::ok('every backup can be deleted from the page', str_contains($editFieldsPage, 'data-action="deletebackup"'));
TsTest::ok('the backup list offers comparison', str_contains($editFieldsPage, 'data-action="diff"')
    && str_contains($editFieldsPage, '>Compare</button>'));
TsTest::ok('backup comparison has its own dialog', str_contains($editFieldsPage, 'id="ts-diff-dialog"')
    && str_contains($editFieldsPage, 'ts-xmlbox-diff'));
$diffScript = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js');
$diffStyles = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/css/app.css');
TsTest::ok('backup comparison renders typed lines as text nodes', str_contains($diffScript, 'ts-diff-line-')
    && str_contains($diffScript, 'row.textContent =') && str_contains($diffScript, 'code.appendChild(row)')
    && !str_contains($diffScript, "createTextNode('\\n')"));
TsTest::ok('added and removed comparison lines have distinct highlight styles',
    str_contains($diffStyles, '.ts-diff-line-added') && str_contains($diffStyles, '.ts-diff-line-removed')
    && str_contains($diffStyles, 'background: rgba(34, 197, 94, .15)')
    && str_contains($diffStyles, 'background: rgba(239, 68, 68, .15)'));
TsTest::ok('preview opens in a dialog, not an inline panel', str_contains($editFieldsPage, 'id="ts-preview-dialog"')
    && str_contains($editFieldsPage, 'data-xmlbox') && !str_contains($editFieldsPage, 'id="ts-preview"'));
// A <form> cannot be nested in another, so the dialog lives in the shell.
preg_match('/<form id="ts-fields"[\s\S]*?<\/form>/', $editFieldsPage, $fieldsForm);
TsTest::ok('the preview dialog is not nested inside the fields form',
    $fieldsForm !== [] && !str_contains($fieldsForm[0], 'ts-preview-dialog'));

$savedPage = PageView::render(['view' => 'list', 'notice' => 'saved'], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('a completed save reports back on the list', str_contains($savedPage, 'Saved. The previous version is kept under Backups.'));
$unknownNotice = PageView::render(['view' => 'list', 'notice' => '<script>'], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('an unknown notice renders nothing', !str_contains($unknownNotice, '<script>alert'));
// Every link must be absolute, or Unraid's link guard opens a new window.
TsTest::ok('the edit page emits only absolute internal links', !preg_match('/href="\?/', $editFieldsPage));
TsTest::ok('internal links carry the page path', str_contains($editFieldsPage, 'href="/Tools/TemplateStudio?view=list"'));
$composePage = PageView::render(['view' => 'new', 'mode' => 'compose'], 'csrf-test', $catalog, $backup, $log);
TsTest::ok('the compose panel offers preview and selected creation', str_contains($composePage, 'id="ts-compose-file"')
    && str_contains($composePage, 'data-action="compose-preview"') && str_contains($composePage, 'data-compose-results'));
$composeScript = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js');
TsTest::ok('Compose preview renders service data as text', str_contains($composeScript, 'previewComposeImport')
    && str_contains($composeScript, 'summary.appendChild(document.createTextNode')
    && str_contains($composeScript, 'xml.textContent = service.xml'));
