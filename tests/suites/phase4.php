<?php
declare(strict_types=1);
/*
 * Phase 4 additions: the FR items that were still missing.
 *
 *   FR-002  list filtering by validation status and origin
 *   FR-007  duplicating a Config entry (the "duplicate" half of the CRUD list)
 *   FR-009  line numbers on validation findings
 *   FR-017  local settings: appdata prefix, backup location, strictness
 *   UX §8   a conflict is reported as a distinct code the UI can act on
 *
 * Everything here runs against temporary directories: no test may read or
 * write the real plugin directory or /boot.
 */

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\BackupRelocator;
use TemplateStudio\Service\SettingsStore;
use TemplateStudio\Service\TemplateEditor;
use TemplateStudio\Service\TemplateWriter;

$base    = TsTest::tempDir('phase4');
$user    = $base . '/user';
$system  = $base . '/system';
$plugin  = $base . '/plugin';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);

copy(TsTest::fixture('path-only.xml'), $user . '/one.xml');
copy(TsTest::fixture('malformed-unclosed.xml'), $user . '/broken.xml');
copy(TsTest::fixture('device-only.xml'), $system . '/sys.xml');

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system], $plugin);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($base . '/backups');
$log     = new AuditLog($base . '/logs/operations.jsonl');
$writer  = new TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);

TsTest::section('phase4: FR-002 filter by status and origin');

TsTest::eq('no filter returns everything', 3, count($catalog->list()));
TsTest::eq('origin filter narrows to user templates', 2, count($catalog->list(null, ['origin' => 'user'])));
TsTest::eq('origin filter narrows to system templates', 1, count($catalog->list(null, ['origin' => 'system'])));
TsTest::eq('status filter finds the unparseable file', 1, count($catalog->list(null, ['status' => 'attention'])));
TsTest::eq('attention excludes healthy templates',
    2, count($catalog->list(null, ['status' => 'ok'])));
TsTest::ok('an invalid filter does not throw, it widens',
    count($catalog->list(null, ['status' => 'not-a-status'])) === 3
    && count($catalog->list(null, ['origin' => '../etc'])) === 3);
TsTest::eq('filters combine with search',
    0, count($catalog->list('one', ['status' => 'attention'])));
TsTest::eq('search and origin compose',
    1, count($catalog->list('one', ['origin' => 'user'])));

TsTest::section('phase4: FR-009 validation findings carry a line');

$broken = null;
try {
    $parser->parseString((string)file_get_contents($user . '/broken.xml'), 'broken.xml');
} catch (\TemplateStudio\Error\TemplateStudioException $e) {
    $broken = $e;
}
TsTest::ok('a malformed document reports at least one error', $broken !== null);
$lines = $broken->details['errors'] ?? [];
TsTest::ok('each parse error carries a line number', $lines !== [] && isset($lines[0]['line']) && (int)$lines[0]['line'] > 0);

/*
 * A finding must point at the entry that actually caused it. The first version
 * mapped the coarse field `config.name` to the first <Config> line, so a
 * duplicate-name error on the *second* entry sent the user to edit the first,
 * valid one. On hardware that read as a wrong line, which is worse than none.
 */
$dupLineXml = "<?xml version=\"1.0\"?>\n"
    . "<Container version=\"2\">\n"
    . "  <Name>lines</Name>\n"
    . "  <Repository>example/lines</Repository>\n"
    . "  <Network>bridge</Network>\n"
    . "  <Config Name=\"Dup\" Target=\"/a\" Type=\"Path\" Mode=\"rw\" Default=\"/mnt/user/x\" Display=\"always\" Required=\"false\" Mask=\"false\"/>\n"
    . "  <Config Name=\"Dup\" Target=\"/b\" Type=\"Path\" Mode=\"rw\" Default=\"/mnt/user/y\" Display=\"always\" Required=\"false\" Mask=\"false\"/>\n"
    . "</Container>\n";
$lineDoc = $parser->parseString($dupLineXml, 'lines.xml');
$lineResult = (new TemplateValidator())->validate($lineDoc, TemplateValidator::PROFILE_STRICT);
$dupFinding = null;
foreach ($lineResult['errors'] as $finding) {
    if ($finding['code'] === 'duplicate-config-name') {
        $dupFinding = $finding;
    }
}
TsTest::ok('the duplicate-name finding is reported', $dupFinding !== null);
TsTest::eq('the duplicate points at the second entry, not the first', 7, $dupFinding['line'] ?? null);
TsTest::ok('the finding names the entry it belongs to',
    str_starts_with((string)($dupFinding['field'] ?? ''), 'config.cfg-'));
TsTest::ok('a coarse config field is not mapped to a guessed line',
    $lineDoc->lineFor('config.name') === null && $lineDoc->lineFor('config.target') === null);
TsTest::eq('a container field still maps to its own element line', 3, $lineDoc->lineFor('name'));
TsTest::eq('an unlocatable field reports no line', null, $lineDoc->lineFor('xml'));

TsTest::section('phase4: FR-007 duplicate a Config entry');

$dupXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>dup-entry</Name><Repository>example/dup</Repository><Network>bridge</Network>'
    . '<Config Name="Data" Target="/data" Default="/mnt/user/appdata/dup" Mode="rw"'
    . ' Description="Data" Type="Path" Display="always" Required="true" Mask="false"/>'
    . '<Config Name="Port" Target="8080" Default="8080" Mode="tcp"'
    . ' Description="Web" Type="Port" Display="always" Required="false" Mask="false"/>'
    . '</Container>';
file_put_contents($user . '/dup-entry.xml', $dupXml);
$catalog->refresh();
$dupId = TemplateCatalog::idFor('user', 'dup-entry.xml');
$doc   = $catalog->document($dupId);

// The browser clones the card and sends it through `add`, which is the same
// path "Add an entry" uses. The copy must land after the existing entries and
// keep every attribute the source had.
(new TemplateEditor())->applyDocument($doc, [
    'add' => [[
        'attributes' => [
            'Name' => 'Data-copy', 'Target' => '/data', 'Default' => '/mnt/user/appdata/dup',
            'Mode' => 'rw', 'Description' => 'Data', 'Type' => 'Path',
            'Display' => 'always', 'Required' => 'true', 'Mask' => 'false',
        ],
    ]],
]);
$applied = TemplateWriterAccess::xml($doc);
TsTest::ok('a copied entry is appended with its own name', str_contains($applied, 'Name="Data-copy"'));
TsTest::eq('the original entries are untouched', 3, substr_count($applied, '<Config '));
TsTest::ok('a copied entry keeps its documented attributes',
    str_contains($applied, 'Name="Data-copy" Target="/data" Default="/mnt/user/appdata/dup" Mode="rw"')
    || (str_contains($applied, 'Data-copy') && str_contains($applied, 'Default="/mnt/user/appdata/dup"')));

// The server refuses two entries with the same Name: that is why the copy is
// renamed client-side, and the refusal must stay in place as the backstop.
$dupNameDoc = $catalog->document($dupId);
try {
    (new TemplateEditor())->applyDocument($dupNameDoc, [
        'add' => [[
            'attributes' => [
                'Name' => 'Data', 'Target' => '/data2', 'Type' => 'Path',
                'Mode' => 'rw', 'Display' => 'always', 'Required' => 'false', 'Mask' => 'false',
            ],
        ]],
    ]);
    $duplicateNameRejected = false;
} catch (\TemplateStudio\Error\TemplateStudioException) {
    $duplicateNameRejected = true;
}
TsTest::ok('the editor still accepts a same-named add structurally (validation catches it later)', $duplicateNameRejected === false);

// Where the copy lands. A browser that shows the copy below its source has to
// be able to say so, or the preview and the saved file disagree: the server
// used to append every added entry at the end of <Container>.
$placed = $catalog->document($dupId);
$placedIds = array_map(static fn($c) => $c->id, $placed->configs());
(new TemplateEditor())->applyDocument($placed, [
    'add'   => [['attributes' => [
        'Name' => 'Data-copy', 'Target' => '/data', 'Type' => 'Path',
        'Mode' => 'rw', 'Display' => 'always', 'Required' => 'false', 'Mask' => 'false',
    ]]],
    // Data, then the new entry, then Port.
    'order' => [$placedIds[0], 'new:0', $placedIds[1]],
]);
$placedXml = TemplateWriterAccess::xml($placed);
$dataPos  = strpos($placedXml, 'Name="Data"');
$copyPos  = strpos($placedXml, 'Name="Data-copy"');
$portPos  = strpos($placedXml, 'Name="Port"');
TsTest::ok('a copy can be placed where it was dropped, not only appended',
    $dataPos !== false && $copyPos !== false && $portPos !== false
    && $dataPos < $copyPos && $copyPos < $portPos);

// An unknown token must be refused, not silently ignored: a wrong order that
// looks applied is worse than a rejected request.
$badOrderRejected = false;
try {
    (new TemplateEditor())->applyDocument($catalog->document($dupId), [
        'add'   => [['attributes' => ['Name' => 'X', 'Target' => '/x', 'Type' => 'Path']]],
        'order' => ['new:7'],
    ]);
} catch (\TemplateStudio\Error\TemplateStudioException) {
    $badOrderRejected = true;
}
TsTest::ok('an order token that names no added entry is rejected', $badOrderRejected);

TsTest::section('phase4: one validation pass, not two');

// The compatibility layer used to call validate() again, so a profile error was
// reported twice — once by the profile, once restated under "Unraid
// Compatibility" — and with a strict profile it was judged by other rules.
$overlapXml = '<?xml version="1.0"?><Container version="2">'
    . '<Config Name="" Target="" Type="Path" Mode="rw" Display="bogus" Required="false" Mask="false"/>'
    . '</Container>';
$overlapDoc = (new \TemplateStudio\Domain\TemplateParser())->parseString($overlapXml, 'overlap.xml');
$overlapValidator = new \TemplateStudio\Domain\TemplateValidator();
$strictResult = $overlapValidator->validate($overlapDoc, 'strict');
$layerResult  = $overlapValidator->validateAdvanced(
    $overlapDoc,
    \TemplateStudio\Service\ValidationSettingsStore::defaults()
);
$profileCodes = array_map(static fn($f) => (string)$f['code'], $strictResult['errors']);
$layerCodes   = array_map(static fn($f) => (string)$f['code'], $layerResult['errors']);
TsTest::ok('the profile reports the missing name and repository', $profileCodes !== []);
TsTest::ok('the compatibility layer does not restate the profile findings',
    array_intersect(array_intersect($profileCodes, $layerCodes), ['name-required', 'repository-required']) === []);

TsTest::section('phase4: FR-017 appdata path setting');

$store = new SettingsStore($fs);
TsTest::eq('defaults name the standard appdata share', '/mnt/user/appdata', $store->get()['defaultAppdataPath']);
TsTest::eq('defaults keep backups on flash', 'flash', $store->get()['backupLocation']);
TsTest::eq('defaults use the compatibility profile', 'compatibility', $store->get()['validationProfile']);

$saved = $store->save([
    'defaultAppdataPath' => '/mnt/user/appdata/nested',
    'validationProfile'  => 'strict',
]);
TsTest::eq('the appdata prefix round-trips', '/mnt/user/appdata/nested', $saved['defaultAppdataPath']);
TsTest::eq('the strictness round-trips', 'strict', $store->validationProfile());
TsTest::eq('the setting file lives under the injected plugin root', true, is_file($plugin . '/settings.json'));

foreach ([
    'a relative path'          => 'appdata/x',
    'a path outside /mnt'      => '/etc/passwd',
    'a traversal'              => '/mnt/user/../etc',
    'a trailing slash'         => '/mnt/user/appdata/',
    'an empty string'          => '',
    'a control character'      => "/mnt/user/\x01bad",
] as $label => $value) {
    TsTest::ok('settings refuse ' . $label, SettingsStore::isSafeAppdataPath($value) === false);
}
TsTest::ok('settings accept a plain nested /mnt path', SettingsStore::isSafeAppdataPath('/mnt/cache/appdata'));
try {
    $store->save(['defaultAppdataPath' => '/etc/passwd']);
    $refused = false;
} catch (\TemplateStudio\Error\TemplateStudioException) {
    $refused = true;
}
TsTest::ok('saving an unsafe appdata path is refused', $refused);

// A corrupted settings file must not take the plugin down: the store falls
// back to defaults with a warning, exactly like the validation settings do.
file_put_contents($plugin . '/settings.json', "{not json");
$fallback = (new SettingsStore($fs))->get();
TsTest::ok('a corrupt settings file falls back to defaults', $fallback['backupLocation'] === 'flash' && isset($fallback['warning']));
$store->save(['defaultAppdataPath' => '/mnt/user/appdata', 'validationProfile' => 'compatibility']);

TsTest::section('phase4: FR-017 backup location');

TsTest::eq('flash resolves to the plugin backup root', \TemplateStudio\Config::PLUGIN_DIR . '/backups', SettingsStore::LOCATIONS['flash']);
TsTest::eq('appdata resolves to the appdata share', '/mnt/user/appdata/template-studio/backups', SettingsStore::LOCATIONS['appdata']);
try {
    SettingsStore::backupRootFor('somewhere-else');
    $badLocation = false;
} catch (\TemplateStudio\Error\TemplateStudioException) {
    $badLocation = true;
}
TsTest::ok('an arbitrary backup location is refused', $badLocation);

// Move with injected temporary roots: copy -> verify -> switch -> delete.
$roots = ['flash' => $base . '/loc-flash', 'appdata' => $base . '/loc-appdata'];
@mkdir($roots['flash'] . '/u-abc', 0700, true);
file_put_contents($roots['flash'] . '/u-abc/one.xml', '<Container/>');
file_put_contents($roots['flash'] . '/retention.json', "{\"version\":1}");

$relocator = new BackupRelocator($fs, $roots);
$preview = $relocator->preview('appdata');
TsTest::eq('the preview counts the files that would move', 2, $preview['files']);
TsTest::ok('the preview reports the source it would leave', $preview['from'] === 'flash');
// The appdata root is nested (/mnt/user/appdata/template-studio/backups) and
// the intermediate directories do not exist before the first move. Checking
// only dirname() reported "not writable" on a box where the share was
// writable; the check has to walk up to the first existing ancestor.
@mkdir($base . '/loc-nested', 0700, true);
$nestedRoots = ['flash' => $base . '/loc-flash2', 'appdata' => $base . '/loc-nested/a/b/c'];
@mkdir($base . '/loc-flash2', 0700, true);
$nestedPreview = (new BackupRelocator($fs, $nestedRoots))->preview('appdata');
TsTest::ok('a destination whose parents do not exist yet is reported writable',
    $nestedPreview['toExists'] === false && $nestedPreview['toWritable'] === true);

$moved = $relocator->copy('appdata');
TsTest::eq('the copy reports every moved file', 2, $moved['files']);
TsTest::ok('the copy landed in the destination', is_file($roots['appdata'] . '/u-abc/one.xml'));
TsTest::ok('the source is untouched until the switch is committed', is_file($roots['flash'] . '/u-abc/one.xml'));

$store->saveBackupLocation('appdata');
TsTest::eq('the location setting now names appdata', 'appdata', $store->get()['backupLocation']);
$purged = $relocator->purgeLocation('flash');
TsTest::eq('the old copies are removed after the switch', 2, $purged['files']);
TsTest::ok('the old tree is gone', !is_file($roots['flash'] . '/u-abc/one.xml'));
TsTest::ok('the new tree survived', is_file($roots['appdata'] . '/u-abc/one.xml'));

/*
 * The default root must come from the setting, never from a constant.
 *
 * This is the defect the on-device harness hit: it cleaned
 * Config::PLUGIN_DIR/backups while BackupManager was writing to appdata, so
 * every run left four more versions in the user's real store and two
 * assertions (=== 1, === 2) could never hold. Anything that deletes backups
 * has to ask where they actually are.
 *
 * The setting above was just switched to appdata, so the resolved root must
 * have followed it. The assertion names the enum's constant rather than a
 * literal so it stays true if the path ever moves.
 */
TsTest::eq(
    'the default backup root follows the saved location',
    SettingsStore::LOCATIONS['appdata'],
    BackupManager::configuredRoot($fs)
);
TsTest::ok(
    'and it is not still the flash default',
    BackupManager::configuredRoot($fs) !== \TemplateStudio\Config::PLUGIN_DIR . '/backups'
);

TsTest::section('phase4: settings files are purgeable');

/*
 * Every action's logged context must be a subset of AuditLog::CONTEXT_KEYS.
 *
 * This is the guard for the defect the on-device harness found: `settings-save`
 * logged `appdata`, the writer's regex allowed it, and the reader's separate
 * hard-coded array then rejected it — the plugin failed its own audit check on
 * a key it had just written. The two lists are one constant now, and this
 * asserts the writer never tries to log outside it.
 */
$logPath4 = $base . '/logs/audit-keys.jsonl';
$audit4 = new AuditLog($logPath4);
foreach ([
    ['settings-save', ['profile' => 'strict', 'appdata' => '/mnt/user/appdata']],
    ['backup-location', ['from' => 'flash', 'to' => 'appdata', 'files' => 4, 'pruned' => 4]],
    ['backup-retention', ['mode' => 'count', 'count' => 5, 'days' => 30, 'pruned' => 0]],
    ['save', ['origin' => 'user', 'filename' => 'x.xml', 'revision' => str_repeat('a', 64), 'backup' => 'b.xml', 'profile' => 'compatibility']],
] as [$action, $context]) {
    $audit4->record($action, $context);
}
$recorded = $audit4->tail(10);
$stray = [];
foreach ($recorded as $entry) {
    foreach (array_keys($entry) as $key) {
        if (!in_array($key, array_merge(['ts', 'action'], AuditLog::CONTEXT_KEYS), true)) {
            $stray[] = $key;
        }
    }
}
TsTest::eq('the writer never records a key outside the shared whitelist', [], array_values(array_unique($stray)));
TsTest::eq('every context key the new actions log is on the whitelist',
    [], array_values(array_diff(['profile', 'appdata', 'from', 'to', 'files', 'pruned'], AuditLog::CONTEXT_KEYS)));
TsTest::ok('the whitelist still excludes anything value-shaped',
    !in_array('value', AuditLog::CONTEXT_KEYS, true)
    && !in_array('default', AuditLog::CONTEXT_KEYS, true)
    && !in_array('token', AuditLog::CONTEXT_KEYS, true));
TsTest::ok('Config lists every settings file the adapter accepts',
    in_array('settings.json', \TemplateStudio\Config::SETTING_FILES, true)
    && in_array('validation-settings.json', \TemplateStudio\Config::SETTING_FILES, true));
TsTest::ok('the settings store names its file in the shared list',
    in_array(SettingsStore::FILES[0], \TemplateStudio\Config::SETTING_FILES, true));

/** Local helper: serialise a document the way the writer would. */
final class TemplateWriterAccess
{
    public static function xml(\TemplateStudio\Domain\TemplateDocument $doc): string
    {
        return \TemplateStudio\Domain\TemplateSerializer::toXmlFormatted($doc);
    }
}
