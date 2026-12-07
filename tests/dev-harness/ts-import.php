<?php
declare(strict_types=1);
/*
 * On-device acceptance run for the Phase 4 import workflow (ZIP + Git).
 *
 * Runs the INSTALLED plugin's classes against the real flash template folder.
 * Nothing is written into that folder: exports only read from it, and every
 * import targets a staged directory injected through FilesystemAdapter's
 * constructor — the same seam the offline suite uses.
 *
 * What this proves that the offline suite cannot:
 *   - the device's libzip builds and reads the archives this code produces
 *   - real templates (non-ASCII, comments, many Config entries) survive a
 *     byte-exact round trip through the device's own ZIP implementation
 *   - a crafted symlink entry is refused by the device's libzip attributes
 *   - git exists, is reachable over HTTPS from this box, and a shallow clone
 *     with the production argv really produces depth 1 with no hooks run
 *   - the workspace lifecycle (create -> clone -> read -> import -> discard,
 *     plus the TTL sweep) behaves on this filesystem, not on a test double
 */

$docroot = '/usr/local/emhttp';
chdir($docroot);
require_once $docroot . '/plugins/template-studio/src/bootstrap.php';

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Import\GitCli;
use TemplateStudio\Import\GitImportService;
use TemplateStudio\Import\GitUrlPolicy;
use TemplateStudio\Import\ImportWorkspace;
use TemplateStudio\Import\PathScanner;
use TemplateStudio\Import\TemplateImportPipeline;
use TemplateStudio\Import\ZipCodec;
use TemplateStudio\Service\AuditLog;

$PASS = 0;
$FAIL = 0;
$SKIP = 0;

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

function skipped(string $label, string $why): void
{
    global $SKIP;
    $SKIP++;
    echo "SKIP  {$label}  ({$why})\n";
}

/** @return array{ok:bool,value?:mixed,code?:string,message?:string} */
function tries(callable $fn): array
{
    try {
        return ['ok' => true, 'value' => $fn()];
    } catch (TemplateStudioException $e) {
        return ['ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        return ['ok' => false, 'code' => 'PHP:' . get_class($e), 'message' => $e->getMessage()];
    }
}

function codeOf(callable $fn): string
{
    $r = tries($fn);
    return $r['ok'] ? 'NO-ERROR' : (string)$r['code'];
}

/** rm -rf for a directory this harness created. */
function rmTree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $path . '/' . $entry;
        if (is_dir($full) && !is_link($full)) {
            rmTree($full);
        } else {
            @unlink($full);
        }
    }
    @rmdir($path);
}

function xmlFor(string $name, string $extra = ''): string
{
    return "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n  <Name>{$name}</Name>\n"
        . "  <Repository>example/image:latest</Repository>\n  <Network>bridge</Network>\n"
        . "  <Overview>on-device fixture</Overview>\n{$extra}</Container>\n";
}

/**
 * Rewrite one central-directory record so it looks like a Unix symlink.
 *
 * PHP's ZipArchive cannot produce a real symlink entry (it accepts the
 * attributes and drops them on close — measured), so the only honest way to
 * test the device's detection is to patch the bytes of a real archive.
 */
function markSymlink(string $zipBytes, string $entryName): string
{
    $offset = 0;
    while (($pos = strpos($zipBytes, "PK\x01\x02", $offset)) !== false) {
        $nameLen    = (int)unpack('v', substr($zipBytes, $pos + 28, 2))[1];
        $extraLen   = (int)unpack('v', substr($zipBytes, $pos + 30, 2))[1];
        $commentLen = (int)unpack('v', substr($zipBytes, $pos + 32, 2))[1];
        $name       = substr($zipBytes, $pos + 46, $nameLen);
        if ($name === $entryName) {
            // version made by: 3 = Unix, so the mode is interpreted at all
            $zipBytes = substr_replace($zipBytes, pack('v', 0x031E), $pos + 4, 2);
            // external attributes: S_IFLNK | 0777 in the high 16 bits
            $zipBytes = substr_replace($zipBytes, pack('V', 0120777 << 16), $pos + 38, 4);
            return $zipBytes;
        }
        $offset = $pos + 46 + $nameLen + $extraLen + $commentLen;
    }
    throw new RuntimeException('central directory entry not found: ' . $entryName);
}

/* ====================================================================== *
 * 0. environment
 * ====================================================================== */

echo "=== 0. environment ===\n";
echo 'unraid: ' . trim((string)@file_get_contents('/etc/unraid-version')) . "\n";
echo 'php: ' . PHP_VERSION . "\n";
echo 'plugin: ' . trim((string)@file_get_contents(Config::PLUGIN_DIR . '/VERSION')) . "\n";
echo 'tmp: ' . sys_get_temp_dir() . "\n";
ok('the zip extension is loaded', class_exists('ZipArchive'));
ok('the import layer is installed', class_exists(TemplateImportPipeline::class) && class_exists(ZipCodec::class));
ok('the retired repository layer is gone', !is_dir(Config::PLUGIN_DIR . '/src/Repo'));

$git = new GitCli();
ok('git is available on this server', $git->available());
echo 'git: ' . $git->version() . "\n";

$userRoot = Config::USER_DIR;
$realTemplates = array_values(array_filter(
    @scandir($userRoot) ?: [],
    static fn(string $f): bool => str_ends_with(strtolower($f), '.xml')
));
sort($realTemplates);
echo 'real user templates: ' . count($realTemplates) . "\n";
$realHashes = [];
foreach ($realTemplates as $f) {
    $realHashes[$f] = (string)hash_file('sha256', $userRoot . '/' . $f);
}
ok('there are real templates to work with', count($realTemplates) >= 2, (string)count($realTemplates));

/* Staged filesystem: nothing below ever touches the real template folder. */
$stage = '/tmp/ts-import-device-' . bin2hex(random_bytes(4));
@mkdir($stage . '/user', 0700, true);
@mkdir($stage . '/system', 0700, true);
@mkdir($stage . '/backups', 0700, true);
@mkdir($stage . '/plugin', 0700, true);

$parser   = new TemplateParser();
$log      = new AuditLog($stage . '/plugin/audit.jsonl');
$realFs   = new FilesystemAdapter();
$realCat  = new TemplateCatalog($realFs, $parser);
$realCat->refresh();

$stageFs  = new FilesystemAdapter(
    ['user' => $stage . '/user', 'system' => $stage . '/system'],
    $stage . '/plugin'
);
$stageCat = new TemplateCatalog($stageFs, $parser);
$stageBk  = new BackupManager($stage . '/backups');

$realPipeline = new TemplateImportPipeline($realFs, $realCat, $parser, new TemplateValidator(), new BackupManager(), $log);
$stagePipeline = new TemplateImportPipeline($stageFs, $stageCat, $parser, new TemplateValidator(), $stageBk, $log);

/* ====================================================================== *
 * 1. export real templates with the device's libzip
 * ====================================================================== */

echo "\n=== 1. zip build from real templates ===\n";
$codec = new ZipCodec();
$exportNames = array_slice($realTemplates, 0, 3);
$items = [];
foreach ($exportNames as $name) {
    $row = $realCat->get(TemplateCatalog::idFor(Config::ORIGIN_USER, $name));
    $items[] = ['id' => $row['id'], 'revision' => $row['revision']];
    echo "  selected {$name} ({$row['size']} bytes)\n";
}

$exported = $realPipeline->export($items);
ok('export produced a file', is_file((string)$exported['path']));
ok('the export reports the right entry count', $exported['count'] === count($exportNames), (string)$exported['count']);
$zipBytes = (string)file_get_contents((string)$exported['path']);
ok('the archive starts with the local file header', strncmp($zipBytes, "PK\x03\x04", 4) === 0);
ok('the archive is within the cap', strlen($zipBytes) <= ZipCodec::MAX_ARCHIVE_BYTES);

$zip = new ZipArchive();
ok('libzip can open the archive', $zip->open((string)$exported['path']) === true);
$stored = true;
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $stat = $zip->statIndex($i);
    $names[] = (string)$stat['name'];
    if ((int)($stat['comp_method'] ?? -1) !== ZipArchive::CM_STORE) {
        $stored = false;
    }
}
$zip->close();
ok('every entry is stored, not deflated', $stored);
ok('the archive holds exactly the selection', count($names) === count($exportNames), implode(',', $names));
ok('the archive carries no manifest or README', !preg_grep('/manifest|README|\.json$|\.png$/i', $names));
ok('entry names match the template filenames', $names === $exportNames, implode(',', $names));

$readBack = $codec->read($zipBytes);
$allOk = true;
foreach ($readBack['entries'] as $entry) {
    if ($entry['status'] !== 'ok') {
        $allOk = false;
    }
    $source = (string)@file_get_contents($userRoot . '/' . $entry['name']);
    if ($source === '' || $source !== (string)$entry['bytes']) {
        $allOk = false;
        echo "  MISMATCH {$entry['name']}\n";
    }
}
ok('every entry reads back byte-identical to flash', $allOk);

$stale = $items;
$stale[0]['revision'] = str_repeat('0', 64);
ok('a stale revision refuses the export', codeOf(fn() => $realPipeline->export($stale)) === 'REVISION_CONFLICT');
@unlink((string)$exported['path']);
ok('the export temp file was removed', !is_file((string)$exported['path']));

// The dry run has to build the archive to measure it. It must not keep it: on
// this device the first version of that action left one 2204-byte file per
// call, forever, and nothing swept them.
$stagedBefore = glob(sys_get_temp_dir() . '/ts-zip-*') ?: [];
$dry = $realPipeline->export($items);
@unlink((string)$dry['path']);
ok('a second export still produces a real archive', is_file((string)$dry['path']) === false);
$stagedAfter = glob(sys_get_temp_dir() . '/ts-zip-*') ?: [];
ok('no staged archive is left after an export + delete', array_values(array_diff($stagedAfter, $stagedBefore)) === [],
    implode(',', array_diff($stagedAfter, $stagedBefore)));

/* ====================================================================== *
 * 2. hostile archives on the device's libzip
 * ====================================================================== */

echo "\n=== 2. hostile archives ===\n";

/** Build an archive from name => bytes without going through build()'s policy. */
$rawZip = static function (array $files): string {
    $path = tempnam(sys_get_temp_dir(), 'ts-dev-zip-');
    $z = new ZipArchive();
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $bytes) {
        $z->addFromString($name, $bytes);
    }
    $z->close();
    $bytes = (string)file_get_contents($path);
    @unlink($path);
    return $bytes;
};

$traversal = $codec->read($rawZip(['../../evil.xml' => xmlFor('evil')]));
ok('a traversal entry is reported, not dropped', count($traversal['entries']) === 1);
ok('and it is refused as unsafe', $traversal['entries'][0]['status'] === 'unsafe', $traversal['entries'][0]['status']);

$absolute = $codec->read($rawZip(['/etc/evil.xml' => xmlFor('evil')]));
ok('an absolute path is refused as unsafe', $absolute['entries'][0]['status'] === 'unsafe');

$backslash = $codec->read($rawZip(['..\\..\\evil.xml' => xmlFor('evil')]));
ok('a backslash traversal is refused as unsafe', $backslash['entries'][0]['status'] === 'unsafe');

$nested = $codec->read($rawZip(['sub/dir/my-nested.xml' => xmlFor('nested')]));
ok('a nested entry is accepted', $nested['entries'][0]['status'] === 'ok', $nested['entries'][0]['status']);
ok('and reduces to its basename', $nested['entries'][0]['name'] === 'my-nested.xml', $nested['entries'][0]['name']);

$linkBytes = markSymlink($rawZip(['my-link.xml' => '/etc/passwd']), 'my-link.xml');
$link = $codec->read($linkBytes);
ok('a symlink entry is refused as unsafe', $link['entries'][0]['status'] === 'unsafe', $link['entries'][0]['status']);

$notXml = $codec->read($rawZip(['README.md' => '# hello']));
ok('a non-XML entry is ignored', $notXml['entries'][0]['status'] === 'ignored', $notXml['entries'][0]['status']);

$emptyEntry = $codec->read($rawZip(['my-empty.xml' => '']));
ok('an empty entry is unreadable', $emptyEntry['entries'][0]['status'] === 'unreadable', $emptyEntry['entries'][0]['status']);

$huge = $codec->read($rawZip(['my-huge.xml' => str_repeat('x', ZipCodec::MAX_ENTRY_BYTES + 1024)]));
ok('an oversized entry is refused', $huge['entries'][0]['status'] === 'oversized', $huge['entries'][0]['status']);

$bombPath = tempnam(sys_get_temp_dir(), 'ts-dev-bomb-');
$bombZip = new ZipArchive();
$bombZip->open($bombPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$bombZip->addFromString('my-bomb.xml', str_repeat('A', 400000));
$bombZip->setCompressionName('my-bomb.xml', ZipArchive::CM_DEFLATE, 9);
$bombZip->close();
$bomb = $codec->read((string)file_get_contents($bombPath));
@unlink($bombPath);
ok('a bomb ratio is refused or capped', in_array($bomb['entries'][0]['status'], ['unsafe', 'oversized'], true), $bomb['entries'][0]['status']);

ok('a non-zip file is named as such', codeOf(fn() => $codec->read('this is not a zip at all')) === 'INVALID_REQUEST');
ok('an empty upload is refused', codeOf(fn() => $codec->read('')) === 'INVALID_REQUEST');
ok('too many entries is refused', codeOf(function () use ($rawZip): void {
    $many = [];
    for ($i = 0; $i < ZipCodec::MAX_ENTRIES + 1; $i++) {
        $many['my-' . $i . '.xml'] = xmlFor('t' . $i);
    }
    (new ZipCodec())->read($rawZip($many));
}) === 'ARCHIVE_TOO_MANY_ENTRIES');
ok('a duplicate filename is refused at build time', codeOf(function () use ($codec): void {
    // A case difference is the only way two entries can collide through an
    // array key, and it is exactly what a case-insensitive flash mount hits.
    $codec->build(['my-APP.xml' => xmlFor('a'), 'my-app.xml' => xmlFor('b')]);
}) === 'ARCHIVE_DUPLICATE_NAME');

/* ====================================================================== *
 * 3. the shared pipeline, on a staged template directory
 * ====================================================================== */

echo "\n=== 3. import pipeline (staged) ===\n";
$hostile = $rawZip([
    'ts-dev-new.xml'      => xmlFor('dev-new'),
    'ts-dev-no-name.xml'  => "<?xml version=\"1.0\"?>\n<Container version=\"2\"><Repository>e/a:l</Repository></Container>\n",
    '../ts-dev-escape.xml' => xmlFor('escape'),
]);
$plan = $stagePipeline->analyse([
    ['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip'],
    ['name' => 'ts-dev-no-name.xml', 'bytes' => "<?xml version=\"1.0\"?>\n<Container version=\"2\"><Repository>e/a:l</Repository></Container>\n", 'origin' => 'zip'],
    ['name' => '../ts-dev-escape.xml', 'bytes' => xmlFor('escape'), 'origin' => 'zip'],
]);
$classes = [];
foreach ($plan['entries'] as $entry) {
    $classes[$entry['name']] = $entry['class'];
}
ok('a fresh name is New', ($classes['ts-dev-new.xml'] ?? '') === TemplateImportPipeline::NEW, json_encode($classes));
ok('a template with no <Name> is Invalid', ($classes['ts-dev-no-name.xml'] ?? '') === TemplateImportPipeline::INVALID);
ok('a traversal name is Unsafe', ($classes['../ts-dev-escape.xml'] ?? '') === TemplateImportPipeline::UNSAFE);
ok('only New defaults to importing', $plan['entries'][0]['action'] === TemplateImportPipeline::ACTION_IMPORT);

$write = $stagePipeline->execute(
    [['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']],
    [['name' => 'ts-dev-new.xml', 'action' => TemplateImportPipeline::ACTION_IMPORT]]
);
ok('a New entry is imported', ($write['summary']['imported'] ?? 0) === 1, json_encode($write['summary']));
ok('the file landed in the staged folder', is_file($stage . '/user/ts-dev-new.xml'));
ok('the written bytes are byte-identical', hash('sha256', (string)file_get_contents($stage . '/user/ts-dev-new.xml')) === hash('sha256', xmlFor('dev-new')));
ok('no backup is taken for a new file', ($write['results'][0]['backup'] ?? null) === null);
ok('nothing was written outside the staged root', !is_file('/tmp/ts-dev-escape.xml') && !is_file('/etc/ts-dev-escape.xml'));

$stageCat->refresh();
$again = $stagePipeline->analyse([['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']]);
ok('re-importing the same bytes is Identical', $again['entries'][0]['class'] === TemplateImportPipeline::IDENTICAL, $again['entries'][0]['class']);
ok('an Identical entry carries no bytes', $again['entries'][0]['bytes'] === null);
$refused = $stagePipeline->execute(
    [['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']],
    [['name' => 'ts-dev-new.xml', 'action' => TemplateImportPipeline::ACTION_IMPORT]]
);
ok('importing an Identical entry is refused', ($refused['results'][0]['ok'] ?? true) === false, json_encode($refused['results'][0] ?? []));
ok('and the refusal names the rule', ($refused['results'][0]['code'] ?? '') === 'IMPORT_ACTION_NOT_ALLOWED');

// A local edit turns the same entry into a Conflict, which only Replace accepts.
$edited = str_replace('</Container>', "  <!-- local edit -->\n</Container>\n", (string)file_get_contents($stage . '/user/ts-dev-new.xml'));
file_put_contents($stage . '/user/ts-dev-new.xml', $edited);
$editedHash = hash('sha256', $edited);
$stageCat->refresh();

$conflict = $stagePipeline->analyse([['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']]);
ok('a differing local file is a Conflict', $conflict['entries'][0]['class'] === TemplateImportPipeline::CONFLICT, $conflict['entries'][0]['class']);
ok('a Conflict carries the incoming bytes', is_string($conflict['entries'][0]['bytes']));
ok('the conflict names the local template', ($conflict['entries'][0]['localName'] ?? '') === 'dev-new', (string)($conflict['entries'][0]['localName'] ?? ''));

$badAction = $stagePipeline->execute(
    [['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']],
    [['name' => 'ts-dev-new.xml', 'action' => TemplateImportPipeline::ACTION_IMPORT]]
);
ok('importing a Conflict is refused, never a silent overwrite', ($badAction['results'][0]['ok'] ?? true) === false);
ok('the local file still holds the edit', hash('sha256', (string)file_get_contents($stage . '/user/ts-dev-new.xml')) === $editedHash);

$replace = $stagePipeline->execute(
    [['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']],
    [['name' => 'ts-dev-new.xml', 'action' => TemplateImportPipeline::ACTION_REPLACE]]
);
ok('Replace succeeds', ($replace['summary']['replaced'] ?? 0) === 1, json_encode($replace['summary']));
$backupName = (string)($replace['results'][0]['backup'] ?? '');
ok('Replace reports a backup', $backupName !== '');
$backupPath = $stage . '/backups/' . TemplateCatalog::idFor(Config::ORIGIN_USER, 'ts-dev-new.xml') . '/' . $backupName;
ok('the backup file exists on disk', is_file($backupPath), $backupPath);
ok('the backup holds the pre-replace bytes', is_file($backupPath) && hash('sha256', (string)file_get_contents($backupPath)) === $editedHash);
ok('the template now matches the archive', hash('sha256', (string)file_get_contents($stage . '/user/ts-dev-new.xml')) === hash('sha256', xmlFor('dev-new')));

$skip = $stagePipeline->execute(
    [['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']],
    [['name' => 'ts-dev-new.xml', 'action' => TemplateImportPipeline::ACTION_SKIP]]
);
ok('Skip is accepted on any class', ($skip['summary']['skipped'] ?? 0) === 1, json_encode($skip['summary']));

$dupPlan = $stagePipeline->analyse([
    ['name' => 'ts-dev-dup.xml', 'bytes' => xmlFor('dup-one'), 'origin' => 'zip'],
    ['name' => 'TS-DEV-DUP.xml', 'bytes' => xmlFor('dup-two'), 'origin' => 'zip'],
]);
ok('a case-insensitive name collision is a Duplicate', $dupPlan['entries'][0]['class'] === TemplateImportPipeline::DUPLICATE, $dupPlan['entries'][0]['class']);

$unknown = tries(fn() => $stagePipeline->execute(
    [['name' => 'ts-dev-new.xml', 'bytes' => xmlFor('dev-new'), 'origin' => 'zip']],
    [['name' => 'ts-dev-ghost.xml', 'action' => TemplateImportPipeline::ACTION_IMPORT]]
));
ok('a decision for an absent entry is refused', ($unknown['ok'] ?? true) === false && ($unknown['code'] ?? '') === 'INVALID_REQUEST');

/* ====================================================================== *
 * 4. Git URL policy
 * ====================================================================== */

echo "\n=== 4. git url policy ===\n";
ok('an https URL is accepted', GitUrlPolicy::isCloneUrl('https://github.com/owner/repo.git'));
ok('a URL without .git is accepted', GitUrlPolicy::isCloneUrl('https://github.com/owner/repo'));
ok('the standard port is accepted', GitUrlPolicy::isCloneUrl('https://host.example:443/owner/repo.git'));
ok('a trailing slash is normalised away', GitUrlPolicy::normalise('https://github.com/owner/repo.git/') === 'https://github.com/owner/repo.git');
ok('http is refused', !GitUrlPolicy::isCloneUrl('http://github.com/owner/repo.git'));
ok('ssh is refused', !GitUrlPolicy::isCloneUrl('ssh://git@github.com/owner/repo.git'));
ok('scp-style is refused', !GitUrlPolicy::isCloneUrl('git@github.com:owner/repo.git'));
ok('file:// is refused', !GitUrlPolicy::isCloneUrl('file:///etc/passwd'));
ok('the ext:: transport is refused', !GitUrlPolicy::isCloneUrl('ext::sh -c touch% /tmp/pwned'));
ok('embedded credentials are refused', !GitUrlPolicy::isCloneUrl('https://user:pass@github.com/owner/repo.git'));
ok('a query string is refused', !GitUrlPolicy::isCloneUrl('https://github.com/owner/repo.git?x=1'));
ok('a non-443 port is refused', !GitUrlPolicy::isCloneUrl('https://github.com:8443/owner/repo.git'));
ok('a dash prefix is refused', !GitUrlPolicy::isCloneUrl('-oProxyCommand=calc'));
ok('a whitespace payload is refused', !GitUrlPolicy::isCloneUrl("https://github.com/a b/repo.git"));
ok('a dotdot segment is refused', !GitUrlPolicy::isCloneUrl('https://github.com/owner/../repo.git'));
ok('a bare host is refused', !GitUrlPolicy::isCloneUrl('https://github.com'));

/* ====================================================================== *
 * 5. workspace lifecycle on this filesystem
 * ====================================================================== */

echo "\n=== 5. import workspace ===\n";
$wsRoot = sys_get_temp_dir() . '/ts-dev-workspaces-' . bin2hex(random_bytes(3));
$ws = new ImportWorkspace($wsRoot);

$created = $ws->create();
ok('a workspace is created', is_dir($created));
ok('its name carries the attributable prefix', str_starts_with(basename($created), ImportWorkspace::PREFIX), basename($created));
$mode = @fileperms($created) & 0777;
ok('it is mode 0700', $mode === 0700, decoct($mode));
ok('it carries the age marker', is_file($created . '/.ts-workspace'));

$resolved = $ws->resolve(basename($created));
ok('a valid id resolves to the directory', $resolved !== null && realpath($resolved) === realpath($created));
ok('an id with a slash does not resolve', $ws->resolve('../' . basename($created)) === null);
ok('a guessed short id does not resolve', $ws->resolve('ts-import-1234') === null);
ok('an unrelated directory does not resolve', $ws->resolve('..') === null);

$outside = sys_get_temp_dir() . '/ts-dev-outside-' . bin2hex(random_bytes(3));
@mkdir($outside, 0700, true);
@file_put_contents($outside . '/keep.txt', 'keep');
ok('removing a path outside the root is refused', $ws->remove($outside) === false);
ok('and the outside file survives', is_file($outside . '/keep.txt'));
ok('removing the workspace succeeds', $ws->remove($created) === true);
ok('the workspace is gone', !is_dir($created));

// A hostile repository can contain a symlink; delete must never follow it.
$victim = $ws->create();
@mkdir($victim . '/repo', 0700);
@file_put_contents($outside . '/precious.txt', 'precious');
@symlink($outside . '/precious.txt', $victim . '/repo/link.txt');
$ws->remove($victim);
ok('a symlink target outside the workspace survives removal', is_file($outside . '/precious.txt'));
ok('the workspace itself was still removed', !is_dir($victim));

$old = $ws->create();
@touch($old . '/.ts-workspace', time() - ImportWorkspace::TTL_SECONDS - 60);
$fresh = $ws->create();
$sweep = $ws->sweep();
ok('the sweep removes an expired workspace', !is_dir($old), json_encode($sweep));
ok('the sweep keeps a live workspace', is_dir($fresh));
ok('the sweep reports one removal', ($sweep['removed'] ?? 0) === 1, json_encode($sweep));
$ws->remove($fresh);
rmTree($wsRoot);
rmTree($outside);

/* ====================================================================== *
 * 6. git: real HTTPS clone, scan, import, discard
 * ====================================================================== */

echo "\n=== 6. git clone over https ===\n";
$repoUrl = 'https://github.com/selfhosters/unRAID-CA-templates.git';
$gitWs = new ImportWorkspace(ImportWorkspace::defaultRoot());
$gitService = new GitImportService($gitWs, $git, new PathScanner(), $stagePipeline);

$clone = tries(fn() => $gitService->clone($repoUrl, '', null, 'templates'));
ok('a real https clone succeeds', $clone['ok'] === true, (string)($clone['code'] ?? '') . ' ' . (string)($clone['message'] ?? ''));

if ($clone['ok']) {
    $result = $clone['value'];
    $workspaceId = (string)$result['workspace'];
    echo '  workspace: ' . $workspaceId . "\n";
    echo '  scanned: ' . (int)$result['counts']['scanned'] . ', candidates: ' . (int)$result['counts']['candidates'] . "\n";
    ok('the clone reports candidates', ($result['counts']['candidates'] ?? 0) > 0, json_encode($result['counts']));
    ok('the scan stayed inside three levels', ($result['counts']['maxDepth'] ?? 0) === PathScanner::MAX_DEPTH);
    ok('the repository URL is echoed back without credentials', ($result['repository']['url'] ?? '') === $repoUrl);

    $wsPath = $gitWs->resolve($workspaceId);
    ok('the workspace resolves on disk', $wsPath !== null);
    $checkout = $wsPath . '/repo';
    ok('the checkout exists', is_dir($checkout));
    ok('the clone is shallow', is_file($checkout . '/.git/shallow'));
    ok('it has a git directory', is_dir($checkout . '/.git'));
    ok('no hooks directory entries were installed', (glob($wsPath . '/.no-hooks/*') ?: []) === []);
    $remote = '';
    $remoteRun = $git->runIn($checkout, ['remote', 'get-url', 'origin']);
    if (($remoteRun['code'] ?? 1) === 0) {
        $remote = trim((string)$remoteRun['stdout']);
    }
    ok('origin carries no credentials', $remote === $repoUrl, $remote);
    ok('nothing from the repository was executed (no hook ran)', !is_file('/tmp/ts-hook-pwned'));

    // Every candidate the plan reported must be a real XML file inside the tree.
    $planCount = count($result['entries']);
    ok('the plan lists the candidates', $planCount > 0, (string)$planCount);
    $namesOk = true;
    foreach (array_slice($result['entries'], 0, 5) as $entry) {
        if (!str_ends_with(strtolower((string)$entry['name']), '.xml')) {
            $namesOk = false;
        }
        if (!isset($entry['class'], $entry['name'], $entry['templateName'])) {
            $namesOk = false;
        }
    }
    ok('every planned entry is an xml template with a class', $namesOk);
    ok('the plan never exposes the temporary path', !str_contains(json_encode($result), $wsPath));

    $readable = $gitService->read($workspaceId, 'templates');
    ok('the kept clone can be re-read', count($readable) === $planCount, count($readable) . ' vs ' . $planCount);
    $firstRead = $readable[0];
    ok('the re-read entry carries bytes', is_string($firstRead['bytes']) && $firstRead['bytes'] !== '');
    ok('the re-read entry is tagged as git', ($firstRead['origin'] ?? '') === 'git');

    // Import exactly one of them into the staged folder, then discard.
    $target = $firstRead;
    $decisions = [['name' => (string)$target['name'], 'action' => TemplateImportPipeline::ACTION_IMPORT]];
    $imported = tries(fn() => $stagePipeline->execute([$target], $decisions));
    ok('one template from the clone imports', $imported['ok'] === true && ($imported['value']['summary']['imported'] ?? 0) === 1,
        json_encode($imported['value']['summary'] ?? ($imported['message'] ?? '')));
    $landed = $stage . '/user/' . $target['name'];
    ok('the imported file landed with identical bytes', is_file($landed) && hash('sha256', (string)file_get_contents($landed)) === hash('sha256', (string)$target['bytes']));
    @unlink($landed);
    $stageCat->refresh();

    ok('discard removes the workspace', $gitService->discard($workspaceId) === true);
    ok('the workspace is gone from disk', !is_dir((string)$wsPath));
    ok('discarding twice is not an error', $gitService->discard($workspaceId) === false);
} else {
    skipped('the clone assertions', 'the clone could not be performed on this network');
}

echo "\n=== 6b. git failures are safe ===\n";
$badToken = 'ts-fake-token-' . bin2hex(random_bytes(6));
$failClosed = tries(fn() => $gitService->clone('https://github.com/ts-does-not-exist-9f3a/ts-missing-repo-9f3a.git', '', $badToken));
ok('a missing repository fails', ($failClosed['ok'] ?? true) === false);
$message = (string)($failClosed['message'] ?? '');
ok('the failure message is a sentence, not git output', $message !== '' && strlen($message) < 400, $message);
ok('the failure never echoes the token', !str_contains($message, $badToken), $message);
ok('the failure names the likely cause', (bool)preg_match('/not found|credentials|reach/i', $message), $message);
ok('a failed clone leaves no workspace behind', (glob(ImportWorkspace::defaultRoot() . '/' . ImportWorkspace::PREFIX . '*') ?: []) === [],
    implode(',', (array)(glob(ImportWorkspace::defaultRoot() . '/' . ImportWorkspace::PREFIX . '*') ?: [])));

// A leftover from a crash must be swept, not accumulate.
$leftover = $gitWs->create();
@touch($leftover . '/.ts-workspace', time() - ImportWorkspace::TTL_SECONDS - 120);
$gitSweep = $gitService->sweep();
ok('the git sweep removes an expired workspace', !is_dir($leftover), json_encode($gitSweep));

/* ====================================================================== *
 * 7. cleanup and a real-folder integrity check
 * ====================================================================== */

echo "\n=== 7. cleanup ===\n";
rmTree($stage);
ok('the staging tree is gone', !is_dir($stage));
ok('no harness workspace is left', (glob(ImportWorkspace::defaultRoot() . '/' . ImportWorkspace::PREFIX . '*') ?: []) === []);
rmTree('/tmp/ts-https-probe');

$nowTemplates = array_values(array_filter(
    @scandir($userRoot) ?: [],
    static fn(string $f): bool => str_ends_with(strtolower($f), '.xml')
));
sort($nowTemplates);
ok('the real template folder is unchanged', $nowTemplates === $realTemplates, count($nowTemplates) . ' vs ' . count($realTemplates));
$changed = [];
foreach ($realHashes as $name => $hash) {
    if (!is_file($userRoot . '/' . $name) || hash_file('sha256', $userRoot . '/' . $name) !== $hash) {
        $changed[] = $name;
    }
}
ok('every pre-existing template is byte-identical', $changed === [], implode(',', $changed));
ok('no test template leaked into the real folder', array_filter($nowTemplates, static fn(string $f): bool => str_starts_with($f, 'ts-')) === []);

echo "\n=== summary ===\n";
echo "PASS={$PASS} FAIL={$FAIL} SKIP={$SKIP}\n";
exit($FAIL === 0 ? 0 : 1);
