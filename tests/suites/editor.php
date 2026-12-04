<?php
declare(strict_types=1);
/*
 * Phase 2: structured field editing.
 *
 * The browser sends changes, never XML, so these tests assert that the editor
 * touches only whitelisted nodes and that everything else in the document
 * (unknown elements, comments, attribute order) survives the round trip.
 */

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\TemplateEditor;
use TemplateStudio\Service\TemplateWriter;

TsTest::section('editor: container fields');

$base   = TsTest::tempDir('editor');
$user   = $base . '/user';
$system = $base . '/system';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system]);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($base . '/backups');
$log     = new AuditLog($base . '/logs/operations.jsonl');
$writer  = new TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);
$editor  = new TemplateEditor();

$xml = '<?xml version="1.0"?>'
    . "<!-- keep this comment -->\n"
    . '<Container version="2">'
    . '<Name>ed-1</Name><Repository>example/ed-1</Repository><Network>bridge</Network>'
    . '<Config Name="Data" Target="/data" Default="/mnt/user/appdata/ed1" Mode="rw"'
    . ' Description="Data" Type="Path" Display="always" Required="true" Mask="false"/>'
    . '<Config Name="Key" Target="API_KEY" Mode="ro" Description="Key" Type="Variable"'
    . ' Display="advanced" Required="false" Mask="true"/>'
    . '<VendorThing foo="bar">keep me</VendorThing>'
    . '</Container>';

$created = $writer->create('ed-1.xml', $xml);
$doc     = $catalog->document($created['id']);

$out = $editor->apply($doc, ['container' => ['Name' => 'ed-renamed', 'Description' => 'Edited by fields']]);
TsTest::ok('a container field edit changes the name', str_contains($out, '<Name>ed-renamed</Name>'));
TsTest::ok('a missing creatable field is inserted', str_contains($out, '<Description>Edited by fields</Description>'));
TsTest::ok('the unrelated vendor element survives', str_contains($out, '<VendorThing foo="bar">keep me</VendorThing>'));
TsTest::ok('the comment survives', str_contains($out, '<!-- keep this comment -->'));
// Apply is the only writer that appends nodes, so it is the one place that must
// normalise indentation: without it a new <Config> landed on the same line as
// its neighbour and the file was one long line.
TsTest::ok('field edits are written with indentation', str_contains($out, "\n  <Name>ed-renamed</Name>"));
TsTest::ok('each Config sits on its own indented line', (bool)preg_match('/\n  <Config [^\n]*Name="Data"/', $out));
TsTest::ok('indentation is not doubled', !str_contains($out, "\n\n  <Name>"));

TsTest::throwsCode(
    'an unknown container field is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['container' => ['Dangerous' => 'x']])
);
TsTest::throwsCode(
    'a known-but-not-creatable missing field is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['container' => ['PostArgs' => '-v']])
);
TsTest::throwsCode(
    'a control character in a value is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['container' => ['Name' => "bad\x01name"]])
);

TsTest::section('editor: config entries');

$doc = $catalog->document($created['id']);
$configs = $doc->configs();
TsTest::eq('the fixture has two config entries', 2, count($configs));
$dataId = $configs[0]->id;
$keyId  = $configs[1]->id;

$out = $editor->apply($doc, [
    'attributes' => [['id' => $dataId, 'attributes' => ['Target' => '/data2', 'Mode' => 'ro']]],
]);
TsTest::ok('an attribute edit changes Target', str_contains($out, 'Target="/data2"'));
TsTest::ok('an attribute edit changes Mode', (bool)preg_match('/Target="\/data2"[^>]*Mode="ro"/', $out));

$doc = $catalog->document($created['id']);
$out = $editor->apply($doc, ['values' => [['id' => $keyId, 'value' => 'secret-value']]]);
TsTest::ok('a current-value edit writes the text form', str_contains($out, '>secret-value</Config>'));

TsTest::throwsCode(
    'an undocumented config attribute is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['attributes' => [['id' => $dataId, 'attributes' => ['OnClick' => 'x']]]])
);
TsTest::throwsCode(
    'an invalid Mode is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['attributes' => [['id' => $dataId, 'attributes' => ['Mode' => 'rwx']]]])
);
TsTest::throwsCode(
    'an invalid Required value is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['attributes' => [['id' => $dataId, 'attributes' => ['Required' => 'yes']]]])
);
TsTest::throwsCode(
    'an empty Target is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['attributes' => [['id' => $dataId, 'attributes' => ['Target' => '  ']]]])
);
TsTest::throwsCode(
    'an unknown config id is refused',
    'NOT_FOUND',
    fn() => $editor->apply($catalog->document($created['id']), ['values' => [['id' => 'cfg-000000000000', 'value' => 'x']]])
);

TsTest::section('editor: add and remove');

$doc = $catalog->document($created['id']);
$out = $editor->apply($doc, ['add' => [[
    'attributes' => ['Name' => 'Port', 'Target' => '8080', 'Type' => 'Port', 'Description' => 'Web UI'],
    'value' => '8080',
]]]);
TsTest::ok('a new config is appended', substr_count($out, '<Config ') === 3);
// Mode follows the type: a Port is tcp, a Path is rw. Getting this wrong made
// every Port edit fail on a real server, because the form sends Mode back.
TsTest::ok('a new Port gets Mode="tcp"', (bool)preg_match('/Name="Port"[^>]*Mode="tcp"/', $out));
TsTest::ok('Required defaults to false', (bool)preg_match('/Name="Port"[^>]*Required="false"/', $out));
TsTest::ok('a new Config is indented like its neighbours', (bool)preg_match('/\n  <Config [^\n]*Name="Port"/', $out));

$pathAdded = $editor->apply($catalog->document($created['id']), ['add' => [[
    'attributes' => ['Name' => 'Cfg', 'Target' => '/cfg', 'Type' => 'Path'],
]]]);
TsTest::ok('a new Path gets Mode="rw"', (bool)preg_match('/Name="Cfg"[^>]*Mode="rw"/', $pathAdded));
$varAdded = $editor->apply($catalog->document($created['id']), ['add' => [[
    'attributes' => ['Name' => 'VAR', 'Target' => 'VAR', 'Type' => 'Variable'],
]]]);
TsTest::ok('a new Variable carries no Mode', (bool)preg_match('/Name="VAR"[^>]*Mode=""/', $varAdded));

// Existing templates in the wild carry both kinds of Mode, and the form sends
// every attribute back, so all documented Mode values must be accepted.
foreach (['rw', 'ro', 'tcp', 'udp', ''] as $mode) {
    $modeDoc = $catalog->document($created['id']);
    $modeId  = $modeDoc->configs()[0]->id;
    $modeOut = $editor->apply($modeDoc, ['attributes' => [['id' => $modeId, 'attributes' => ['Mode' => $mode]]]]);
    TsTest::ok(
        'Mode "' . ($mode === '' ? '(empty)' : $mode) . '" is accepted on an existing entry',
        $modeOut !== ''
    );
}
TsTest::throwsCode(
    'an undocumented Mode is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply(
        $catalog->document($created['id']),
        ['attributes' => [['id' => $catalog->document($created['id'])->configs()[0]->id, 'attributes' => ['Mode' => 'zfs']]]]
    )
);

TsTest::throwsCode(
    'a new config without a Target is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['add' => [['attributes' => ['Name' => 'X', 'Type' => 'Port']]]])
);
TsTest::throwsCode(
    'a new config with an undocumented type is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['add' => [['attributes' => ['Name' => 'X', 'Target' => '1', 'Type' => 'Widget']]]])
);

$doc = $catalog->document($created['id']);
$out = $editor->apply($doc, ['remove' => [$keyId]]);
TsTest::eq('a config can be removed', 1, substr_count($out, '<Config '));
TsTest::ok('the removed config is gone', !str_contains($out, 'API_KEY'));
TsTest::ok('the remaining config stays', str_contains($out, 'Target="/data"'));

TsTest::section('editor: field order');

// Order is what dockerMan shows in Add Container, so it must be editable
// without touching the XML — and moving nodes must not drop anything.
$doc     = $catalog->document($created['id']);
$configs = $doc->configs();
$dataId  = $configs[0]->id;
$keyId2  = $configs[1]->id;

$out = $editor->apply($doc, ['order' => [$keyId2, $dataId]]);
$posKey  = strpos($out, 'Target="API_KEY"');
$posData = strpos($out, 'Target="/data"');
TsTest::ok(
    'listing the second config first moves it ahead',
    $posKey !== false && $posData !== false && $posKey < $posData,
    'key=' . var_export($posKey, true) . ' data=' . var_export($posData, true)
);
TsTest::ok('reordering keeps both configs', substr_count($out, '<Config ') === 2);
TsTest::ok('reordering keeps the comment', str_contains($out, '<!-- keep this comment -->'));
TsTest::ok('reordering keeps the vendor element', str_contains($out, '<VendorThing foo="bar">keep me</VendorThing>'));

// A partial order is allowed: unlisted entries keep their relative position,
// which is what an "up/down" control produces after a single move.
$doc = $catalog->document($created['id']);
$out = $editor->apply($doc, ['order' => [$configs[1]->id]]);
TsTest::ok(
    'a partial order still places the listed entry first',
    strpos($out, 'Target="API_KEY"') < strpos($out, 'Target="/data"')
);

TsTest::throwsCode(
    'an order naming a config that does not exist is refused',
    'NOT_FOUND',
    fn() => $editor->apply($catalog->document($created['id']), ['order' => ['cfg-000000000000']])
);
TsTest::throwsCode(
    'an order listing the same id twice is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['order' => [$keyId2, $keyId2]])
);
TsTest::throwsCode(
    'an order entry that is not a string is refused',
    'INVALID_REQUEST',
    fn() => $editor->apply($catalog->document($created['id']), ['order' => [['not' => 'a string']]])
);

// Removing and reordering in one payload: the removed id is simply skipped,
// so the UI can send the order it currently shows.
$doc = $catalog->document($created['id']);
$out = $editor->apply($doc, ['remove' => [$keyId2], 'order' => [$keyId2, $dataId]]);
TsTest::ok('the removed config is gone', !str_contains($out, 'API_KEY'));
TsTest::ok('the remaining config is still there', str_contains($out, 'Target="/data"'));

TsTest::section('editor: through the write pipeline');

// An edit goes through save(), so revision checks and backups still apply.
$rev = $catalog->get($created['id'])['revision'];
$doc = $catalog->document($created['id']);
$fields = ['container' => ['Name' => 'ed-final']];
$saved = $writer->save($created['id'], $rev, $editor->apply($doc, $fields), TemplateValidator::PROFILE_COMPATIBILITY);
TsTest::ok('the edited template is stored', str_contains((string)file_get_contents($user . '/ed-1.xml'), '<Name>ed-final</Name>'));
TsTest::ok('the edit produced a new revision', $saved['revision'] !== $rev);
TsTest::ok('the edit kept the unknown element on disk', str_contains((string)file_get_contents($user . '/ed-1.xml'), 'VendorThing'));
TsTest::ok('the edit created a backup of the previous version', count($backup->list($created['id'])) >= 1);

TsTest::throwsCode(
    'an edit with a stale revision is refused',
    'REVISION_CONFLICT',
    fn() => $writer->save($created['id'], $rev, $editor->apply($catalog->document($created['id']), ['container' => ['Name' => 'stale']]), TemplateValidator::PROFILE_COMPATIBILITY)
);
TsTest::ok('the refused edit left the file alone', str_contains((string)file_get_contents($user . '/ed-1.xml'), '<Name>ed-final</Name>'));

TsTest::section('editor: malformed source is not field-editable');

file_put_contents($user . '/broken-edit.xml', '<Container><Name>x</Name>');
$catalog->refresh();
$brokenId = TemplateCatalog::idFor('user', 'broken-edit.xml');
TsTest::throwsCode(
    'a malformed template has no model to edit',
    'VALIDATION_FAILED',
    fn() => $catalog->document($brokenId)
);
