<?php
declare(strict_types=1);
/*
 * Write transaction: revision checks, backup-before-write, atomic replace,
 * unknown-node preservation, delete recoverability, restore, system-template
 * duplication and audit redaction.
 */

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\RecoveryIndex;
use TemplateStudio\Service\TemplateWriter;

TsTest::section('writer: create');

$base    = TsTest::tempDir('writer');
$user    = $base . '/user';
$system  = $base . '/system';
$bkRoot  = $base . '/backups';
$logPath = $base . '/logs/operations.jsonl';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system]);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($bkRoot);
$log     = new AuditLog($logPath);
$writer  = new TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);

$xml = '<?xml version="1.0"?>'
    . '<Container version="2">'
    . '<Name>w1</Name><Repository>example/w1</Repository><Network>bridge</Network>'
    . '<Config Name="Data" Target="/data" Default="/mnt/user/appdata/w1" Mode="rw" Description="Data" Type="Path" Display="always" Required="true" Mask="false"/>'
    . '<VendorThing foo="bar">keep me</VendorThing>'
    . '</Container>';

$created = $writer->create('w1.xml', $xml);
TsTest::eq('create returns the filename', 'w1.xml', $created['filename']);
TsTest::ok('created file exists', $fs->exists('user', 'w1.xml'));
TsTest::eq('create returns the on-disk revision', hash_file('sha256', $user . '/w1.xml'), $created['revision']);
TsTest::eq('catalog sees the new template', 'w1', $catalog->get($created['id'])['name']);
TsTest::ok('create preserves the unknown element', str_contains((string)file_get_contents($user . '/w1.xml'), 'VendorThing'));

TsTest::throwsCode(
    'create refuses an existing filename instead of silently renaming',
    'INVALID_REQUEST',
    fn() => $writer->create('w1.xml', $xml)
);
TsTest::throwsCode(
    'create refuses an invalid template',
    'VALIDATION_FAILED',
    fn() => $writer->create('bad.xml', '<?xml version="1.0"?><Container version="2"><Name></Name><Repository></Repository></Container>')
);
TsTest::ok('invalid create writes nothing', !$fs->exists('user', 'bad.xml'));
TsTest::throwsCode(
    'create refuses a traversal filename',
    'PATH_NOT_ALLOWED',
    fn() => $writer->create('../evil.xml', $xml)
);

TsTest::section('writer: revision conflict');

$entry  = $catalog->get($created['id']);
$newXml = str_replace('<Name>w1</Name>', '<Name>w1b</Name>', $xml);
$before = (string)file_get_contents($user . '/w1.xml');

TsTest::throwsCode(
    'stale revision is rejected',
    'REVISION_CONFLICT',
    fn() => $writer->save($created['id'], str_repeat('0', 64), $newXml)
);
TsTest::eq('rejected save leaves the file untouched', $before, (string)file_get_contents($user . '/w1.xml'));
TsTest::eq('rejected save creates no backup', 0, count($backup->list($created['id'])));

TsTest::section('writer: save with backup');

$saved = $writer->save($created['id'], $created['revision'], $newXml);
TsTest::ok('save returns a new revision', $saved['revision'] !== $created['revision']);
TsTest::eq('save writes the new content', $saved['revision'], hash_file('sha256', $user . '/w1.xml'));
TsTest::ok('save keeps the unknown element', str_contains((string)file_get_contents($user . '/w1.xml'), 'VendorThing'));
TsTest::eq('save updates the catalog name', 'w1b', $catalog->get($created['id'])['name']);

$backups = $backup->list($created['id']);
TsTest::eq('save created exactly one backup', 1, count($backups));
TsTest::ok('backup name is safe', \TemplateStudio\Fs\PathPolicy::isSafeBackupName($backups[0]['name']));
TsTest::eq('backup holds the previous content', hash('sha256', $before), $backups[0]['sha256']);
$metadataOnly = $backup->list($created['id'], false);
TsTest::ok('metadata-only backup listing skips hashes', !array_key_exists('sha256', $metadataOnly[0]));

TsTest::section('writer: validation happens before backup');

$currentRevision = $saved['revision'];
$beforeInvalid   = (string)file_get_contents($user . '/w1.xml');
TsTest::throwsCode(
    'invalid save is rejected',
    'VALIDATION_FAILED',
    fn() => $writer->save($created['id'], $currentRevision, '<?xml version="1.0"?><Container version="2"><Name></Name><Repository></Repository></Container>')
);
TsTest::eq('invalid save leaves the file untouched', hash('sha256', $beforeInvalid), hash_file('sha256', $user . '/w1.xml'));
TsTest::eq('invalid save creates no extra backup', 1, count($backup->list($created['id'])));

TsTest::section('writer: masked values stay out of logs');

$maskedXml = '<?xml version="1.0"?><Container version="2"><Name>w1b</Name><Repository>example/w1</Repository>'
    . '<Config Name="TOKEN" Target="TOKEN" Default="" Mode="" Description="" Type="Variable" Display="always" Required="false" Mask="true">S3CR3T-VALUE</Config>'
    . '</Container>';
$masked = $writer->save($created['id'], $currentRevision, $maskedXml);
TsTest::ok('masked template saved', str_contains((string)file_get_contents($user . '/w1.xml'), 'S3CR3T-VALUE'));

$logContents = (string)file_get_contents($logPath);
TsTest::ok('audit log records the save', str_contains($logContents, '"action":"save"'));
TsTest::ok('audit log contains no template values', !str_contains($logContents, 'S3CR3T-VALUE'));
TsTest::ok('audit log contains no container path', !str_contains($logContents, '/mnt/user/appdata/w1'));

TsTest::section('audit log: tail');

$tail = $log->tail(5);
TsTest::ok('tail returns the newest entry first', ($tail[0]['action'] ?? '') === 'save');
TsTest::ok('tail repeats no template values', !str_contains(json_encode($tail), 'S3CR3T-VALUE'));
TsTest::ok('tail carries the filename but no path', str_contains(json_encode($tail), 'w1.xml') && !str_contains(json_encode($tail), '/mnt/user/appdata'));

// The rotation check runs before an append, so the file may sit just above
// the cap. tail() must still read it instead of blanking the activity panel.
$cappedPath = $base . '/logs/capped.jsonl';
$capped = new AuditLog($cappedPath, 120);
$capped->record('create', ['filename' => 'one.xml']);
$capped->record('save', ['filename' => 'two.xml']);
clearstatcache(); // the suite stat'ed the path during record()
TsTest::ok('the capped log may exceed its limit by one line', is_file($cappedPath) && (int)filesize($cappedPath) > 120);
TsTest::ok('tail reads a log that crossed the size cap', count($capped->tail(10)) >= 1);
TsTest::ok('tail skips the partially-read first line', (function () use ($capped): bool {
    $entries = $capped->tail(10);
    return count($entries) === 1 && ($entries[0]['filename'] ?? '') === 'two.xml';
})());

TsTest::section('writer: restore');

$restoreTarget = $saved['backup'];
$restored = $writer->restore($created['id'], $restoreTarget);
TsTest::ok('restore changes the revision', $restored['revision'] !== $masked['revision']);
TsTest::ok('restore brings back the pre-save content', str_contains((string)file_get_contents($user . '/w1.xml'), '<Name>w1</Name>'));
TsTest::ok('restore does not bring back the secret', !str_contains((string)file_get_contents($user . '/w1.xml'), 'S3CR3T-VALUE'));
TsTest::throwsCode(
    'unsafe backup name is refused',
    'PATH_NOT_ALLOWED',
    fn() => $writer->restore($created['id'], '../../../etc/passwd')
);
TsTest::throwsCode(
    'unknown backup is NOT_FOUND',
    'NOT_FOUND',
    fn() => $writer->restore($created['id'], '20200101T000000Z-deadbeef.xml')
);

TsTest::section('writer: delete is recoverable');

$current = $fs->read('user', 'w1.xml');
$deleted = $writer->delete($created['id'], $current['revision']);
TsTest::ok('delete removes the file', !$fs->exists('user', 'w1.xml'));
TsTest::ok('delete returns a backup name', \TemplateStudio\Fs\PathPolicy::isSafeBackupName($deleted['backup']));
$snapshot = $backup->read($created['id'], $deleted['backup']);
TsTest::eq('deleted content is recoverable from backup', hash('sha256', $current['bytes']), $snapshot['sha256']);
TsTest::throwsCode(
    'deleting an unknown id is NOT_FOUND',
    'NOT_FOUND',
    fn() => $writer->delete($created['id'], null)
);

TsTest::section('writer: duplicate, including system templates');

copy(TsTest::fixture('path-only.xml'), $system . '/sys-source.xml');
$catalog->refresh();
$sysId = TemplateCatalog::idFor('system', 'sys-source.xml');

$dup = $writer->duplicate($sysId, null, 'copied-name');
TsTest::eq('duplicate derives my-<name>.xml from the name', 'my-copied-name.xml', $dup['filename']);
TsTest::ok('duplicate lands in the user root', $fs->exists('user', 'my-copied-name.xml'));
TsTest::eq('duplicate applies the new name', 'copied-name', $catalog->get($dup['id'])['name']);
TsTest::ok(
    'system source is left untouched',
    hash_file('sha256', $system . '/sys-source.xml') === hash_file('sha256', TsTest::fixture('path-only.xml'))
);

$dup2 = $writer->duplicate($sysId);
TsTest::eq('unnamed duplicate keeps the -copy filename', 'sys-source-copy.xml', $dup2['filename']);

TsTest::throwsCode(
    'system templates cannot be saved in place',
    'FORBIDDEN',
    fn() => $writer->save($sysId, null, (string)file_get_contents($system . '/sys-source.xml'))
);
TsTest::throwsCode(
    'system templates cannot be deleted',
    'FORBIDDEN',
    fn() => $writer->delete($sysId, null)
);

TsTest::section('writer: backup retention');

$retentionBase = TsTest::tempDir('retention');
$smallBackup   = new BackupManager($retentionBase . '/backups', 3, 16777216);
for ($i = 0; $i < 6; $i++) {
    $smallBackup->create('u-0123456789ab', 'v.xml', '<Container version="2"><Name>v' . $i . '</Name></Container>');
    usleep(1000);
}
TsTest::eq('retention keeps only the configured number of versions', 3, count($smallBackup->list('u-0123456789ab')));
TsTest::throwsCode(
    'backup rejects an unsafe template id',
    'PATH_NOT_ALLOWED',
    fn() => $smallBackup->list('../escape')
);

TsTest::section('writer: a deletion stays recoverable');

$rcBase   = TsTest::tempDir('recovery');
$rcUser   = $rcBase . '/user';
$rcSystem = $rcBase . '/system';
@mkdir($rcUser, 0700, true);
@mkdir($rcSystem, 0700, true);

$rcFs      = new FilesystemAdapter(['user' => $rcUser, 'system' => $rcSystem]);
$rcParser  = new TemplateParser();
$rcCatalog = new TemplateCatalog($rcFs, $rcParser);
$rcBackup  = new BackupManager($rcBase . '/backups');
$rcLog     = new AuditLog($rcBase . '/logs/operations.jsonl');
$rcWriter  = new TemplateWriter($rcFs, $rcCatalog, $rcParser, new TemplateValidator(), $rcBackup, $rcLog);

$rcXml = '<?xml version="1.0"?><Container version="2">'
    . '<Name>gone</Name><Repository>example/gone</Repository><Network>bridge</Network></Container>';

$gone = $rcWriter->create('gone.xml', $rcXml);
$rcWriter->delete($gone['id'], $gone['revision']);
TsTest::ok('the deleted template is gone from the user root', !$rcFs->exists('user', 'gone.xml'));

$newest = $rcBackup->latest($gone['id']);
TsTest::eq('the backup name records the original filename', 'gone.xml', $rcBackup->filenameFor((string)$newest));

$rows = (new RecoveryIndex($rcCatalog, $rcBackup))->rows();
TsTest::eq('the recovery index lists exactly one deleted template', 1, count($rows));
TsTest::eq('the recovery row names the file it can restore', 'gone.xml', $rows[0]['filename'] ?? null);
TsTest::ok('the recovery row is marked recoverable', ($rows[0]['recoverable'] ?? false) === true);

$back = $rcWriter->restore($gone['id'], (string)$newest);
TsTest::eq('restore reports the recovered filename', 'gone.xml', $back['filename']);
TsTest::ok('restore reports that it recovered a deleted template', ($back['recovered'] ?? false) === true);
TsTest::ok('the file is back on disk', $rcFs->exists('user', 'gone.xml'));
TsTest::ok('the recovered file parses back to the same template', str_contains((string)file_get_contents($rcUser . '/gone.xml'), '<Name>gone</Name>'));
TsTest::ok('the catalog sees the recovered template again', $rcCatalog->has($gone['id']));
TsTest::ok('the recovery index is empty once it is restored', (new RecoveryIndex($rcCatalog, $rcBackup))->rows() === []);

// A backup written before filenames were recorded cannot guess a destination.
$legacyName = '20260101T000000Z-deadbeef.xml';
@mkdir($rcBase . '/backups/' . $gone['id'], 0755, true);
file_put_contents($rcBase . '/backups/' . $gone['id'] . '/' . $legacyName, $rcXml);
$rcWriter->delete($gone['id'], (string)$rcCatalog->get($gone['id'])['revision']);
TsTest::throwsCode(
    'a legacy backup without a filename is refused instead of guessing',
    'NOT_FOUND',
    fn() => $rcWriter->restore($gone['id'], $legacyName)
);
TsTest::ok('the refused legacy restore writes nothing', !$rcFs->exists('user', 'gone.xml'));

TsTest::eq('parseBackupName splits the sequence suffix', 2, (PathPolicy::parseBackupName('20260101T000000Z-abcdef12~2-x.xml')['seq'] ?? 0));
TsTest::eq('parseBackupName reads the filename', 'x.xml', PathPolicy::parseBackupName('20260101T000000Z-abcdef12~2-x.xml')['filename'] ?? null);
TsTest::ok('a legacy backup name is still accepted for listing', PathPolicy::isSafeBackupName('20260101T000000Z-abcdef12.xml'));
TsTest::ok('an unsafe backup name is rejected', !PathPolicy::isSafeBackupName('../../../etc/passwd'));

TsTest::section('writer: same-second backups keep their order');

$orderBase = TsTest::tempDir('order');
$orderBk   = new BackupManager($orderBase . '/backups');
$orderId   = 'u-0123456789ab';
$n1 = $orderBk->create($orderId, 'a.xml', '<Container version="2"><Name>v1</Name></Container>')['name'];
$n2 = $orderBk->create($orderId, 'a.xml', '<Container version="2"><Name>v2</Name></Container>')['name'];
$n3 = $orderBk->create($orderId, 'a.xml', '<Container version="2"><Name>v3</Name></Container>')['name'];

// The sequence is per second, so three creates that happen to straddle a
// second boundary legitimately restart at 1. Asserting "== 3" made this test
// fail about one run in twenty for a reason that is not a defect; the property
// that matters is that the stamps are non-decreasing and that, within one
// second, the sequence increases.
$p1 = PathPolicy::parseBackupName($n1);
$p2 = PathPolicy::parseBackupName($n2);
$p3 = PathPolicy::parseBackupName($n3);
$stampsOrdered = strcmp((string)$p1['stamp'], (string)$p3['stamp']) <= 0;
$seqIncreasesWithinSecond = $p1['stamp'] !== $p3['stamp']
    || (($p3['seq'] ?? 0) > ($p1['seq'] ?? 0));
TsTest::ok('the sequence keeps three same-second backups in order',
    $stampsOrdered && $seqIncreasesWithinSecond,
    json_encode([$p1['stamp'] ?? '', $p1['seq'] ?? 0, $p3['stamp'] ?? '', $p3['seq'] ?? 0]));
$ordered = array_column($orderBk->list($orderId), 'name');
TsTest::eq('the newest same-second backup is listed first', $n3, $ordered[0]);
TsTest::eq('the middle one follows', $n2, $ordered[1]);
TsTest::eq('the oldest is last', $n1, $ordered[2]);
TsTest::eq('latest() returns the newest by time, not by hash', $n3, $orderBk->latest($orderId));
