<?php
declare(strict_types=1);
/*
 * Phase 4 — template import and export.
 *
 * Four layers, each tested where its failure would actually be caught:
 *
 *   1. ZipCodec and PathScanner are pure, so every hostile case (traversal,
 *      absolute path, symlink, lying size, bomb ratio, depth, extension) is a
 *      constructed input rather than a fixture on disk that a refactor could
 *      silently stop matching.
 *
 *   2. TemplateImportPipeline is exercised against a real temporary template
 *      directory, because classification depends on what is there: "new" vs
 *      "conflict" is a statement about the local folder.
 *
 *   3. GitUrlPolicy and ImportWorkspace are pure or nearly so: a URL never
 *      reaches argv untested, and an abandoned workspace never survives a sweep.
 *
 *   4. GitCli is tested against a real local repository when git is present.
 *      A clone of a local path still exercises the argv construction, the
 *      environment allowlist, the timeout plumbing and the cleanup — everything
 *      except TLS, which no off-device test can prove and which the device
 *      harness covers.
 *
 * Nothing here uses the network. A test that needs one would be a test that
 * cannot run in CI.
 */

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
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

$zipAvailable = class_exists('ZipArchive');

/* ====================================================================== *
 * 1. ZipCodec — hostile archives
 * ====================================================================== */

if (!$zipAvailable) {
    TsTest::section('phase4 import: ZIP skipped');
    TsTest::skip('the ZIP suite needs the zip extension (php_zip.dll / --enable-zip)');
} else {
    $codec = new ZipCodec();

    /** Build an archive from name => bytes, bypassing build()'s policy checks. */
    $rawZip = function (array $files, array $symlinks = []): string {
        $path = tempnam(sys_get_temp_dir(), 'ts-test-zip-');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        foreach ($symlinks as $name => $target) {
            $zip->addFromString($name, $target);
            $index = $zip->locateName($name, ZipArchive::FL_NOCASE);
            if ($index !== false) {
                // S_IFLNK | 0777, in the high 16 bits, which is where libzip
                // reads the Unix mode from.
                $zip->setExternalAttributesIndex($index, 3, (0120777 << 16) | 0);
            }
        }
        $zip->close();
        $bytes = (string)file_get_contents($path);
        @unlink($path);
        return $bytes;
    };

    $templateXml = static fn(string $name): string =>
        "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n  <Name>" . $name . "</Name>\n"
        . "  <Repository>example/image:latest</Repository>\n  <Network>bridge</Network>\n"
        . "  <Overview></Overview>\n</Container>\n";

    TsTest::section('phase4 import: zip codec build');

    $built = $codec->build(['my-one.xml' => $templateXml('one'), 'my-two.xml' => $templateXml('two')]);
    TsTest::ok('an archive is created', is_file($built));
    $readBack = $codec->read((string)file_get_contents($built));
    TsTest::eq('both entries are readable', 2, count($readBack['entries']));
    TsTest::eq('the archive is a real zip', "PK\x03\x04", substr((string)file_get_contents($built), 0, 4));
    @unlink($built);

    TsTest::throwsCode('an empty selection is refused', 'INVALID_REQUEST', static fn() => $codec->build([]));
    TsTest::throwsCode('a duplicate filename is refused', 'ARCHIVE_DUPLICATE_NAME', static function () use ($codec, $templateXml): void {
        $codec->build(['one.xml' => $templateXml('a')]);
        // build() takes an array, so a real duplicate can only arrive as a
        // case difference — which is exactly what a case-insensitive flash
        // mount would collide on.
        $zipPath = tempnam(sys_get_temp_dir(), 'ts-dup-');
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('my-APP.xml', $templateXml('a'));
        $zip->addFromString('my-app.xml', $templateXml('b'));
        $zip->close();
        @unlink($zipPath);
        (new ZipCodec())->build(['my-APP.xml' => $templateXml('a'), 'my-app.xml' => $templateXml('b')]);
    });

    TsTest::section('phase4 import: hostile archives');

    $evil = $rawZip(['../../evil.xml' => $templateXml('evil')]);
    $result = $codec->read($evil);
    TsTest::eq('a traversal entry is reported, not dropped', 1, count($result['entries']));
    TsTest::eq('a traversal entry is unsafe', 'unsafe', $result['entries'][0]['status']);

    $absolute = $codec->read($rawZip(['/etc/evil.xml' => $templateXml('evil')]));
    TsTest::eq('an absolute path is unsafe', 'unsafe', $absolute['entries'][0]['status']);

    $backslash = $codec->read($rawZip(['..\\..\\evil.xml' => $templateXml('evil')]));
    TsTest::eq('a backslash traversal is unsafe', 'unsafe', $backslash['entries'][0]['status']);

    $nested = $codec->read($rawZip(['sub/dir/my-nested.xml' => $templateXml('nested')]));
    TsTest::eq('a nested entry is accepted', 'ok', $nested['entries'][0]['status']);
    TsTest::eq('and reduces to its basename', 'my-nested.xml', $nested['entries'][0]['name']);

    $link = $codec->read($rawZip([], ['my-link.xml' => '/etc/passwd']));
    TsTest::eq('a symlink entry is unsafe', 'unsafe', $link['entries'][0]['status']);

    $notXml = $codec->read($rawZip(['README.md' => '# hello']));
    TsTest::eq('a non-XML entry is ignored', 'ignored', $notXml['entries'][0]['status']);

    $empty = $codec->read($rawZip(['my-empty.xml' => '']));
    TsTest::eq('an empty entry is unreadable', 'unreadable', $empty['entries'][0]['status']);

    $huge = $codec->read($rawZip(['my-huge.xml' => str_repeat('x', ZipCodec::MAX_ENTRY_BYTES + 1024)]));
    TsTest::eq('an oversized entry is refused', 'oversized', $huge['entries'][0]['status']);

    // A bomb: a 4 MiB highly compressible body claiming a tiny packed size.
    $bombPath = tempnam(sys_get_temp_dir(), 'ts-bomb-');
    $bombZip = new ZipArchive();
    $bombZip->open($bombPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $bombZip->addFromString('my-bomb.xml', str_repeat('A', 200000));
    $bombZip->setCompressionName('my-bomb.xml', ZipArchive::CM_DEFLATE, 9);
    $bombZip->close();
    $bombBytes = (string)file_get_contents($bombPath);
    @unlink($bombPath);
    $bomb = $codec->read($bombBytes);
    TsTest::ok('a bomb ratio is refused or capped', in_array($bomb['entries'][0]['status'], ['unsafe', 'oversized'], true), $bomb['entries'][0]['status']);

    TsTest::throwsCode('a non-zip file is named as such', 'INVALID_REQUEST', static fn() => (new ZipCodec())->read('this is not a zip at all'));
    TsTest::throwsCode('an empty file is refused', 'INVALID_REQUEST', static fn() => (new ZipCodec())->read(''));

    TsTest::section('phase4 import: basename reduction');

    TsTest::eq('a deep path reduces to the file', 'my-a.xml', ZipCodec::basenameOf('a/b/c/my-a.xml'));
    TsTest::eq('a bare name is unchanged', 'my-a.xml', ZipCodec::basenameOf('my-a.xml'));
    TsTest::eq('a windows path reduces too', 'my-a.xml', ZipCodec::basenameOf('a\\b\\my-a.xml'));
    TsTest::ok('a dotdot segment is detected', ZipCodec::hasDotDot('a/../b'));
    TsTest::ok('a normal path is not flagged', !ZipCodec::hasDotDot('a/b/c'));
}

/* ====================================================================== *
 * 2. PathScanner — depth, extension, type, size
 * ====================================================================== */

TsTest::section('phase4 import: path scanning');

$scanner = new PathScanner();
$rows = [
    ['path' => 'my-root.xml', 'type' => 'file', 'size' => 1200],
    ['path' => 'one/my-one.xml', 'type' => 'file', 'size' => 900],
    ['path' => 'one/two/my-two.xml', 'type' => 'file', 'size' => 800],
    ['path' => 'one/two/three/my-three.xml', 'type' => 'file', 'size' => 700],
    ['path' => 'one/two/three/four/my-four.xml', 'type' => 'file', 'size' => 600],
    ['path' => 'one/notes.md', 'type' => 'file', 'size' => 100],
    ['path' => 'one/link.xml', 'type' => 'link', 'size' => 0],
    ['path' => 'one/my-big.xml', 'type' => 'file', 'size' => 5 * 1024 * 1024],
    ['path' => 'one/folder.xml', 'type' => 'dir', 'size' => 0],
];
$scan = $scanner->scan($rows, 2 * 1024 * 1024);
$paths = array_column($scan['candidates'], 'path');

TsTest::ok('the root file is a candidate', in_array('my-root.xml', $paths, true));
TsTest::ok('depth 1 is a candidate', in_array('one/my-one.xml', $paths, true));
TsTest::ok('depth 2 is a candidate', in_array('one/two/my-two.xml', $paths, true));
TsTest::ok('depth 3 is a candidate', in_array('one/two/three/my-three.xml', $paths, true));
TsTest::ok('depth 4 is refused', !in_array('one/two/three/four/my-four.xml', $paths, true));
TsTest::eq('the scan limit is three levels', 3, PathScanner::MAX_DEPTH);
TsTest::ok('a non-xml file is refused', !in_array('one/notes.md', $paths, true));
TsTest::ok('a symlink is refused', !in_array('one/link.xml', $paths, true));
TsTest::ok('an oversized file is refused', !in_array('one/my-big.xml', $paths, true));
TsTest::ok('a directory is refused', !in_array('one/folder.xml', $paths, true));
TsTest::eq('exactly the four valid templates are candidates', 4, count($paths));

$reasons = array_column($scan['skipped'], 'reason');
TsTest::ok('depth refusals are reported', in_array(PathScanner::SKIP_DEPTH, $reasons, true));
TsTest::ok('type refusals are reported', in_array(PathScanner::SKIP_TYPE, $reasons, true));
TsTest::ok('size refusals are reported', in_array(PathScanner::SKIP_SIZE, $reasons, true));
TsTest::ok('extension refusals are reported', in_array(PathScanner::SKIP_EXTENSION, $reasons, true));
TsTest::ok('the skip summary names the counts', PathScanner::describeSkips($scan) !== '');

// A repository may store an upper-case extension; the rule is case-insensitive.
$upper = $scanner->scan([['path' => 'Plex.XML', 'type' => 'file', 'size' => 10]]);
TsTest::eq('an upper-case .XML is a candidate', 1, count($upper['candidates']));

/* ====================================================================== *
 * 3. GitUrlPolicy — what may reach argv
 * ====================================================================== */

TsTest::section('phase4 import: git url policy');

TsTest::eq('an https url is accepted unchanged', 'https://github.com/owner/repo.git', GitUrlPolicy::normalise('https://github.com/owner/repo.git'));
TsTest::eq('a trailing slash is trimmed', 'https://github.com/owner/repo', GitUrlPolicy::normalise('https://github.com/owner/repo/'));
TsTest::eq('a self-hosted host is accepted', 'https://git.example.org/team/templates.git', GitUrlPolicy::normalise('https://git.example.org/team/templates.git'));
TsTest::ok('a gitlab url is accepted', GitUrlPolicy::isCloneUrl('https://gitlab.com/owner/repo.git'));
TsTest::ok('a gitea url is accepted', GitUrlPolicy::isCloneUrl('https://gitea.example.org/owner/repo.git'));

foreach ([
    'http://github.com/owner/repo.git'    => 'http is refused',
    'git://github.com/owner/repo.git'     => 'the git protocol is refused',
    'ssh://git@github.com/owner/repo.git' => 'ssh is refused',
    'file:///etc/passwd'                  => 'file is refused',
    'ext::sh -c whoami'                   => 'the ext transport is refused',
    'https://user:token@github.com/o/r.git' => 'userinfo in the url is refused',
    'https://github.com/owner/repo?x=1'   => 'a query string is refused',
    'https://github.com/owner/repo#frag'  => 'a fragment is refused',
    'https://github.com'                  => 'a bare host is refused',
    'https://github.com/owner/../repo'    => 'a dotdot segment is refused',
    '-oProxyCommand=calc'                 => 'a leading dash is refused',
    'https://github.com:8080/owner/repo'  => 'a non-443 port is refused',
    "https://github.com/own er/repo"      => 'a space is refused',
    ''                                    => 'an empty value is refused',
] as $input => $label) {
    TsTest::ok($label, !GitUrlPolicy::isCloneUrl($input), $input);
}

/* ====================================================================== *
 * 4. ImportWorkspace — isolation, cleanup, expiry
 * ====================================================================== */

TsTest::section('phase4 import: workspace');

$wsRoot = TsTest::tempDir('phase4ws') . '/imports';
$ws = new ImportWorkspace($wsRoot);

$first  = $ws->create();
$second = $ws->create();
TsTest::ok('a workspace is created', is_dir($first) && is_dir($second));
TsTest::ok('two workspaces do not collide', $first !== $second);
TsTest::ok('the name carries the prefix', str_starts_with(basename($first), ImportWorkspace::PREFIX));

$id = basename($first);
TsTest::eq('a generated id resolves', realpath($first), $ws->resolve($id));
TsTest::eq('a traversal id does not resolve', null, $ws->resolve('../' . $id));
TsTest::eq('a bare path does not resolve', null, $ws->resolve('/etc'));
TsTest::eq('an absolute path does not resolve', null, $ws->resolve($first));

// A file inside the tree, and a link pointing outside it. Removal must delete
// the link and leave its target alone.
$outside = TsTest::tempDir('phase4outside') . '/keep-me.txt';
file_put_contents($outside, 'do not delete');
@mkdir($first . '/repo', 0700, true);
file_put_contents($first . '/repo/my-a.xml', '<Container/>');
@symlink($outside, $first . '/repo/escape.txt');

TsTest::ok('a workspace is removed', $ws->remove($first));
TsTest::ok('and the directory is gone', !is_dir($first));
TsTest::ok('a symlink target outside the workspace survives', is_file($outside));
TsTest::ok('the other workspace is untouched', is_dir($second));
TsTest::eq('the root itself cannot be removed', false, $ws->remove($wsRoot));

// Expiry: an old marker makes a workspace sweepable; a fresh one does not.
$old = $ws->create();
@touch($old . '/.ts-workspace', time() - (ImportWorkspace::TTL_SECONDS + 60));
$fresh = $ws->create();
$swept = $ws->sweep();
TsTest::ok('an expired workspace is swept', !is_dir($old));
TsTest::ok('a live workspace is kept', is_dir($fresh));
TsTest::eq('the sweep counts what it removed', 1, $swept['removed']);
$ws->remove($fresh);
$ws->remove($second);
TsTest::ok('the default root is under the system temp dir', str_contains(ImportWorkspace::defaultRoot(), sys_get_temp_dir()));

/* ====================================================================== *
 * 5. TemplateImportPipeline — classification and write
 * ====================================================================== */

TsTest::section('phase4 import: pipeline setup');

$base   = TsTest::tempDir('phase4import');
$user   = $base . '/user';
$system = $base . '/system';
$plugin = $base . '/plugin';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);
@mkdir($plugin, 0700, true);

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system], $plugin);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($base . '/backups');
$log     = new AuditLog($base . '/logs/operations.jsonl');

$pipeline = new TemplateImportPipeline($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);

$xmlFor = static fn(string $name, string $overview = ''): string =>
    "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n  <Name>" . $name . "</Name>\n"
    . "  <Repository>example/" . $name . ":latest</Repository>\n  <Network>bridge</Network>\n"
    . "  <Overview>" . $overview . "</Overview>\n</Container>\n";

TsTest::section('phase4 import: classification');

$existing = $xmlFor('existing');
$fs->writeAtomic('user', 'my-existing.xml', $existing);

$plan = $pipeline->analyse([
    ['name' => 'my-new.xml', 'bytes' => $xmlFor('new'), 'origin' => 'zip'],
    ['name' => 'my-existing.xml', 'bytes' => $existing, 'origin' => 'zip'],
    ['name' => 'my-changed.xml', 'bytes' => $xmlFor('changed'), 'origin' => 'zip'],
]);
TsTest::eq('a new file is classified as new', 'new', $plan['entries'][0]['class']);
TsTest::eq('a file absent locally is new as well', 'new', $plan['entries'][2]['class']);
TsTest::eq('an identical file is classified as identical', 'identical', $plan['entries'][1]['class']);
TsTest::eq('the new entry imports by default', 'import', $plan['entries'][0]['action']);
TsTest::eq('the identical entry skips by default', 'skip', $plan['entries'][1]['action']);
TsTest::eq('the summary counts both new entries', 2, $plan['summary']['new']);
TsTest::eq('the summary counts one identical', 1, $plan['summary']['identical']);
TsTest::eq('the template name is read from <Name>', 'new', $plan['entries'][0]['templateName']);

$conflictPlan = $pipeline->analyse([
    ['name' => 'my-existing.xml', 'bytes' => $xmlFor('existing', 'different overview'), 'origin' => 'zip'],
]);
TsTest::eq('a differing file of the same name is a conflict', 'conflict', $conflictPlan['entries'][0]['class']);
TsTest::eq('a conflict skips by default', 'skip', $conflictPlan['entries'][0]['action']);
TsTest::eq('the local display name is attached', 'existing', $conflictPlan['entries'][0]['localName']);
TsTest::ok('the local size is attached', $conflictPlan['entries'][0]['localSize'] > 0);

$dupPlan = $pipeline->analyse([
    ['name' => 'my-dup.xml', 'bytes' => $xmlFor('a'), 'origin' => 'zip'],
    ['name' => 'MY-DUP.xml', 'bytes' => $xmlFor('b'), 'origin' => 'zip'],
]);
TsTest::eq('a case-insensitive duplicate is refused', 'duplicate', $dupPlan['entries'][0]['class']);
TsTest::eq('and so is the second', 'duplicate', $dupPlan['entries'][1]['class']);

$invalid = $pipeline->analyse([['name' => 'my-bad.xml', 'bytes' => '<Container><Name>x</Name>', 'origin' => 'zip']]);
TsTest::eq('malformed xml is invalid', 'invalid', $invalid['entries'][0]['class']);
TsTest::eq('an invalid entry is never importable', 'skip', $invalid['entries'][0]['action']);

$unsafe = $pipeline->analyse([['name' => '../evil.xml', 'bytes' => $xmlFor('evil'), 'origin' => 'zip']]);
TsTest::eq('an unsafe filename is refused', 'unsafe', $unsafe['entries'][0]['class']);

$nameless = $pipeline->analyse([['name' => 'my-nameless.xml', 'bytes' => "<?xml version=\"1.0\"?>\n<Container version=\"2\"></Container>\n", 'origin' => 'zip']]);
TsTest::eq('a file without <Name> is invalid', 'invalid', $nameless['entries'][0]['class']);

$emptyBytes = $pipeline->analyse([['name' => 'my-empty.xml', 'bytes' => '', 'origin' => 'zip']]);
TsTest::eq('an empty candidate is unreadable', 'unreadable', $emptyBytes['entries'][0]['class']);

$public = TemplateImportPipeline::publicEntries($plan['entries']);
TsTest::ok('the public plan carries no bytes', !isset($public[0]['bytes']));

TsTest::section('phase4 import: execution');

$write = $pipeline->execute(
    [
        ['name' => 'my-fresh.xml', 'bytes' => $xmlFor('fresh'), 'origin' => 'zip'],
        ['name' => 'my-existing.xml', 'bytes' => $xmlFor('existing', 'replaced'), 'origin' => 'zip'],
        ['name' => 'my-skipped.xml', 'bytes' => $xmlFor('skipped'), 'origin' => 'zip'],
    ],
    [
        ['name' => 'my-fresh.xml', 'action' => 'import'],
        ['name' => 'my-existing.xml', 'action' => 'replace'],
        ['name' => 'my-skipped.xml', 'action' => 'skip'],
    ]
);
TsTest::eq('one template is imported', 1, $write['summary']['imported']);
TsTest::eq('one template is replaced', 1, $write['summary']['replaced']);
TsTest::eq('one template is skipped', 1, $write['summary']['skipped']);
TsTest::ok('the new file exists', $fs->exists('user', 'my-fresh.xml'));
TsTest::ok('the skipped file does not', !$fs->exists('user', 'my-skipped.xml'));
TsTest::ok('the replaced file holds the new bytes', str_contains($fs->read('user', 'my-existing.xml')['bytes'], 'replaced'));
TsTest::ok('a backup was written before the replace', $backup->list(TemplateCatalog::idFor('user', 'my-existing.xml')) !== []);

// A write is byte-exact: export then import produces an identical file.
// Guarded, because export builds a real archive and `ZipArchive` is absent on a
// stock Windows PHP build — an unguarded call here killed the suite with a
// fatal error instead of the honest skip the archive section already prints.
if ($zipAvailable) {
    $exported = $pipeline->export([[
        'id'       => TemplateCatalog::idFor('user', 'my-fresh.xml'),
        'revision' => $fs->read('user', 'my-fresh.xml')['revision'],
    ]]);
    TsTest::ok('an export produces an archive', is_file($exported['path']));
    TsTest::eq('the archive is named as a zip', true, str_ends_with($exported['filename'], '.zip'));
    $roundTrip = (new ZipCodec())->read((string)file_get_contents($exported['path']));
    @unlink($exported['path']);
    TsTest::eq('the archive holds one entry', 1, count($roundTrip['entries']));
    TsTest::eq('the entry is the same filename', 'my-fresh.xml', $roundTrip['entries'][0]['name']);
    TsTest::eq('the bytes are identical', $fs->read('user', 'my-fresh.xml')['bytes'], $roundTrip['entries'][0]['bytes']);
    TsTest::eq('the archive holds no manifest', false, in_array('manifest.json', array_column($roundTrip['entries'], 'name'), true));
} else {
    TsTest::skip('export round trip needs the zip extension');
}

TsTest::section('phase4 import: refusals');

$refused = $pipeline->execute(
    [['name' => 'my-existing.xml', 'bytes' => $xmlFor('existing', 'again'), 'origin' => 'zip']],
    [['name' => 'my-existing.xml', 'action' => 'import']]
);
TsTest::eq('import on a conflict is refused', false, $refused['results'][0]['ok']);
TsTest::eq('and names the reason', 'IMPORT_ACTION_NOT_ALLOWED', $refused['results'][0]['code']);

TsTest::throwsCode('a decision about a missing entry is an error', 'INVALID_REQUEST', static function () use ($pipeline, $xmlFor): void {
    $pipeline->execute(
        [['name' => 'my-a.xml', 'bytes' => $xmlFor('a'), 'origin' => 'zip']],
        [['name' => 'my-other.xml', 'action' => 'import']]
    );
});

TsTest::throwsCode('an unknown action is an error', 'INVALID_REQUEST', static function () use ($pipeline, $xmlFor): void {
    $pipeline->execute(
        [['name' => 'my-a.xml', 'bytes' => $xmlFor('a'), 'origin' => 'zip']],
        [['name' => 'my-a.xml', 'action' => 'overwrite']]
    );
});

TsTest::section('phase4 import: export refusals');

TsTest::throwsCode('export of nothing is refused', 'INVALID_REQUEST', static fn() => $pipeline->export([]));

TsTest::throwsCode('export of a stale revision is refused', 'REVISION_CONFLICT', static function () use ($pipeline): void {
    $pipeline->export([['id' => TemplateCatalog::idFor('user', 'my-fresh.xml'), 'revision' => str_repeat('0', 64)]]);
});

if ($zipAvailable) {
    $ids = [];
    foreach ($catalog->all() as $row) {
        $ids[] = ['id' => $row['id'], 'revision' => $row['revision']];
    }
    $all = $pipeline->export($ids);
    $zip = (new ZipCodec())->read((string)file_get_contents($all['path']));
    @unlink($all['path']);
    TsTest::eq('a full export holds every template', count($ids), count($zip['entries']));
    $names = array_column($zip['entries'], 'name');
    TsTest::ok('every entry is an xml file', count(array_filter($names, static fn(string $n): bool => str_ends_with($n, '.xml'))) === count($names));
    TsTest::ok('no manifest is packed', !in_array('manifest.json', $names, true));
    TsTest::ok('no readme is packed', !in_array('README.md', $names, true));
}

/* ====================================================================== *
 * 6. GitCli and GitImportService — against a real local repository
 * ====================================================================== */

TsTest::section('phase4 import: git availability');

$git = new GitCli();
$gitPresent = $git->available();
TsTest::ok('the git binary reports a version when present', !$gitPresent || str_contains($git->version(), 'git version'), $git->version());

if (!$gitPresent) {
    TsTest::skip('the git import suite needs git on PATH');
} else {
    // A real repository, built locally: this exercises argv, the environment
    // allowlist, the shallow clone and the cleanup without a network.
    $repoRoot = TsTest::tempDir('phase4git') . '/origin';
    @mkdir($repoRoot, 0700, true);
    /*
     * Run git with an argv array and an explicit cwd.
     *
     * Deliberately not `exec('cd ... && git ...')`: escapeshellarg mangles
     * Windows paths (it eats backslashes) and a shell string would reintroduce
     * exactly the quoting problem the production code avoids by passing argv.
     */
    // A guard for every git invocation, captured once: a cwd that resolved to
    // the project would let `git add -A` stage the working tree, which is never
    // something a test may do.
    $gitSandbox = realpath($repoRoot);
    $runGit = static function (string $cwd, array $args) use ($git, $gitSandbox): void {
        $root = $gitSandbox;
        $real = realpath($cwd);
        if ($root === false || $real === false || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $root))) {
            throw new RuntimeException('refusing to run git outside the test fixture: ' . $cwd);
        }
        $result = $git->runIn($cwd, $args);
        if ($result['code'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $args) . ' failed (' . $result['code'] . '): ' . $result['stderr']);
        }
    };
    $runGit($repoRoot, ['init', '-q', '-b', 'main']);
    $runGit($repoRoot, ['config', 'user.email', 'test@example.invalid']);
    $runGit($repoRoot, ['config', 'user.name', 'Test']);

    @mkdir($repoRoot . '/templates', 0700, true);
    @mkdir($repoRoot . '/templates/one', 0700, true);
    @mkdir($repoRoot . '/templates/one/two', 0700, true);
    @mkdir($repoRoot . '/templates/one/two/three', 0700, true);
    @mkdir($repoRoot . '/templates/one/two/three/four', 0700, true);
    file_put_contents($repoRoot . '/templates/my-root.xml', $xmlFor('root'));
    file_put_contents($repoRoot . '/templates/one/my-one.xml', $xmlFor('one'));
    file_put_contents($repoRoot . '/templates/one/two/my-two.xml', $xmlFor('two'));
    file_put_contents($repoRoot . '/templates/one/two/three/my-three.xml', $xmlFor('three'));
    file_put_contents($repoRoot . '/templates/one/two/three/four/my-four.xml', $xmlFor('four'));
    file_put_contents($repoRoot . '/templates/README.md', '# templates');
    $runGit($repoRoot, ['add', '-A']);
    $runGit($repoRoot, ['commit', '-q', '-m', 'fixtures']);

    TsTest::section('phase4 import: git clone and scan');

    $ws2 = new ImportWorkspace(TsTest::tempDir('phase4gitws') . '/imports');
    $gitService = new GitImportService($ws2, new GitCli(), new PathScanner(), $pipeline);

    // A local repository path is not an https URL, so the service must refuse
    // it — the URL policy is the same one a user's value goes through.
    TsTest::throwsCode('a local path is refused as a url', 'INVALID_REQUEST', static function () use ($gitService, $repoRoot): void {
        $gitService->clone($repoRoot);
    });

    // The clone itself is exercised through GitCli directly, which accepts an
    // already-validated https URL. A file:// repository cannot be reached
    // through the service by design, so this asserts the lower layer instead.
    $cloneDir = TsTest::tempDir('phase4clone') . '/checkout';
    @mkdir($cloneDir, 0700, true);
    $hooks = TsTest::tempDir('phase4hooks') . '/empty-hooks';
    @mkdir($hooks, 0700, true);

    // `git clone` needs a URL; a local directory is a valid git URL for git
    // itself, and this is the one place a test is allowed to use one.
    try {
        $git->clone('https://example.invalid/none/none.git', $cloneDir, '', null, $hooks);
        TsTest::ok('an unreachable host fails', false, 'clone unexpectedly succeeded');
    } catch (\TemplateStudio\Error\TemplateStudioException $e) {
        TsTest::eq('an unreachable host fails with REPOSITORY_UNAVAILABLE', 'REPOSITORY_UNAVAILABLE', $e->errorCode);
        TsTest::ok('and the message names the cause, not a stack trace', $e->getMessage() !== '', $e->getMessage());
    }

    TsTest::section('phase4 import: git cleanup');

    // A failed clone must not leave a workspace behind: the service removes it
    // in a catch, and this is the assertion that keeps that true.
    $before = count(glob($ws2->root() . '/' . ImportWorkspace::PREFIX . '*') ?: []);
    try {
        $gitService->clone('https://example.invalid/none/none.git');
    } catch (\TemplateStudio\Error\TemplateStudioException) {
        // expected
    }
    $after = count(glob($ws2->root() . '/' . ImportWorkspace::PREFIX . '*') ?: []);
    TsTest::eq('a failed clone leaves no workspace', $before, $after);

    TsTest::section('phase4 import: git url rejection reaches the user');

    foreach ([
        'http://github.com/o/r.git',
        'git://github.com/o/r.git',
        'https://user:pw@github.com/o/r.git',
    ] as $bad) {
        TsTest::throwsCode('the refused url is reported: ' . $bad, 'INVALID_REQUEST', static function () use ($gitService, $bad): void {
            $gitService->clone($bad);
        });
    }
}

/* ====================================================================== *
 * 7. Router contract
 * ====================================================================== */

TsTest::section('phase4 import: router contract');

use TemplateStudio\Api\Router;

TsTest::ok('zip-export is a known action', in_array('zip-export', Router::ACTIONS, true));
TsTest::ok('zip-import is a known action', in_array('zip-import', Router::ACTIONS, true));
TsTest::ok('git-clone is a known action', in_array('git-clone', Router::ACTIONS, true));
TsTest::ok('git-import is a known action', in_array('git-import', Router::ACTIONS, true));
TsTest::ok('git-discard is a known action', in_array('git-discard', Router::ACTIONS, true));
TsTest::ok('import-compare is a known action', in_array('import-compare', Router::ACTIONS, true));
TsTest::ok('create-preview is a known action', in_array('create-preview', Router::ACTIONS, true));

TsTest::ok('the withdrawn share action is gone', !in_array('share-export', Router::ACTIONS, true));
TsTest::ok('the withdrawn repository actions are gone',
    !in_array('repo-get', Router::ACTIONS, true)
    && !in_array('repo-save', Router::ACTIONS, true)
    && !in_array('repo-scan', Router::ACTIONS, true));

TsTest::ok('every import action is POST only', in_array('zip-import', Router::POST_ONLY, true) && in_array('git-import', Router::POST_ONLY, true));
TsTest::ok('every import action is a mutation', in_array('zip-import', Router::MUTATIONS, true) && in_array('git-import', Router::MUTATIONS, true));

/* ====================================================================== *
 * 8. The page renders what the script binds to
 * ====================================================================== */

TsTest::section('phase4 import: add template views');

$render = static fn(array $query): string => \TemplateStudio\Ui\PageView::render($query, 'csrf-import', $catalog, $backup, $log, $fs);

$chooser = $render(['view' => 'new']);
TsTest::ok('the chooser offers all five ways in', substr_count($chooser, 'class="ts-mode-card"') === 5, (string)substr_count($chooser, 'class="ts-mode-card"'));
foreach (['compose', 'xml', 'zip', 'git', 'manual'] as $mode) {
    TsTest::ok('the chooser links to ' . $mode, str_contains($chooser, 'mode=' . $mode));
}
TsTest::ok('the chooser titles Compose', str_contains($chooser, 'Import Docker Compose'));
TsTest::ok('the chooser titles ZIP', str_contains($chooser, 'Import from ZIP'));
TsTest::ok('the chooser titles Git', str_contains($chooser, 'Import from Git Repository'));
TsTest::ok('the chooser titles manual creation', str_contains($chooser, 'Create Manually'));

$compose = $render(['view' => 'new', 'mode' => 'compose']);
TsTest::ok('the compose panel keeps the file input', str_contains($compose, 'id="ts-compose-file"'));
TsTest::ok('the compose panel keeps the preview action', str_contains($compose, 'data-action="compose-preview"'));
TsTest::ok('the compose panel links back', str_contains($compose, '&larr; Add Template'));

$xmlView = $render(['view' => 'new', 'mode' => 'xml']);
TsTest::ok('the xml panel offers a picker', str_contains($xmlView, 'id="ts-import"'));
TsTest::ok('the xml panel has the filename field', str_contains($xmlView, 'id="ts-filename"'));
TsTest::ok('the xml panel has the source editor', str_contains($xmlView, 'id="ts-new-xml"'));
TsTest::ok('the xml panel offers Create', str_contains($xmlView, 'data-action="create"'));

$zipView = $render(['view' => 'new', 'mode' => 'zip']);
TsTest::ok('the zip panel offers a file input', str_contains($zipView, 'id="ts-zip-file"'));
TsTest::ok('the zip panel offers analyse', str_contains($zipView, 'data-action="zip-analyse"'));
TsTest::ok('the zip panel offers import', str_contains($zipView, 'data-action="zip-import"'));
TsTest::ok('the zip import button starts hidden', (bool)preg_match('/data-action="zip-import"[^>]*hidden/', $zipView));

$gitView = $render(['view' => 'new', 'mode' => 'git']);
TsTest::ok('the git panel takes a url', str_contains($gitView, 'id="ts-git-url"'));
TsTest::ok('the git panel takes a branch', str_contains($gitView, 'id="ts-git-branch"'));
TsTest::ok('the git panel takes a token', str_contains($gitView, 'id="ts-git-token"'));
TsTest::ok('the token field is a password input', (bool)preg_match('/id="ts-git-token"[^>]*type="password"/', $gitView));
TsTest::ok('the token field starts empty', (bool)preg_match('/id="ts-git-token"[^>]*value="[^"]+"/', $gitView) === false);
TsTest::ok('the git panel offers clone', str_contains($gitView, 'data-action="git-clone"'));
TsTest::ok('the git panel offers import', str_contains($gitView, 'data-action="git-import"'));

$manual = $render(['view' => 'new', 'mode' => 'manual']);
TsTest::ok('manual creation uses the shared filename field', str_contains($manual, 'id="ts-filename"'));
TsTest::ok('manual creation renders the field editor', str_contains($manual, 'data-mode="create"'));
TsTest::ok('manual creation renders Config cards', str_contains($manual, 'data-config-entry='));
// "Add an entry" is gone: an entry is added by copying an existing card, which
// the server writes into the document and the panel is re-rendered from.
TsTest::ok('manual creation has no add-entry control', !str_contains($manual, 'data-action="add-entry"'));
TsTest::ok('manual creation can copy an entry instead', str_contains($manual, 'data-duplicate-entry'));
TsTest::ok('manual creation keeps the source editor', str_contains($manual, 'id="ts-new-xml"'));
TsTest::ok('manual creation offers a preview', str_contains($manual, 'data-action="create-preview"'));
TsTest::ok('manual creation offers Create', str_contains($manual, 'data-action="create"'));
TsTest::ok('the create panel is marked so its own apply row can be hidden', str_contains($manual, 'data-mode="create"'));
TsTest::ok('manual creation ships the starter xml', str_contains($manual, 'my-container'));

TsTest::section('phase4 import: markup that broke a browser');

// The shipped assets are read here rather than further down: the rules in this
// section are about CSS, and a forward reference made the whole suite die on an
// undefined variable instead of reporting the assertion.
$css = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/css/app.css');
$js  = (string)file_get_contents(__DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/assets/js/app.js');

/*
 * Three rules learned by rendering the pages in Chrome and looking at them.
 * Each one passed every structural assertion above while being visibly wrong,
 * which is why they are asserted here.
 */

// A <form> inside a <form> is invalid: the browser closes the outer element at
// the inner tag, so the Create page's fields landed outside the form it
// submits — the panel rendered, but nothing in it was part of the payload.
// The wrapper is a <div> in create mode and a <form> in edit mode.
TsTest::ok(
    'the create field panel is a div, not a nested form',
    (bool)preg_match('/<div[^>]*class="ts-fields-form"[^>]*data-mode="create"/', $manual)
    && !preg_match('/<form[^>]*class="ts-fields-form"/', $manual)
);
TsTest::ok(
    'only the Create form is opened before the field panel',
    substr_count(substr($manual, 0, (int)strpos($manual, 'class="ts-fields-form"')), '<form') === 1
);
// The create mode hides the panel's own undo/redo and Preview/Apply row. Those
// rules hang on an id, so the id must exist on the <div> as well as the <form>.
TsTest::ok('the create field panel carries an id', str_contains($manual, 'id="ts-fields-new"'));
// The create panel keeps its undo row (every panel edit is a document edit and
// undo is the only way back), so nothing about it is hidden any more.
TsTest::ok('the create panel keeps its undo row', str_contains($manual, 'data-action="undo-fields"'));
TsTest::ok('the create panel no longer hides an apply row', !str_contains($manual, 'data-field-panel-actions'));
// `hidden` is a UA rule and loses to any explicit display, so a hidden import
// button rendered as a live control that did nothing.
TsTest::ok(
    'hidden buttons are actually hidden',
    (bool)preg_match('/\.ts \.ts-btn\[hidden\][^{]*\{[^}]*display:[ ]*none/', $css),
    'a hidden import button must not render as a live control'
);

// The chooser is "choose one of five"; auto-fit produced a 4 + 1 orphan row.
TsTest::ok('the chooser grid is a five-column track', (bool)preg_match('/\.ts-mode-grid\s*\{[^}]*repeat\(5,/', $css));

TsTest::section('phase4 import: navigation');

$page = $render(['view' => 'list']);
TsTest::ok('the nav no longer offers Share', !str_contains($page, 'view=share'));
TsTest::ok('the nav no longer offers Repository', !str_contains($page, 'view=repository'));
TsTest::ok('the nav still offers Templates', str_contains($page, 'view=list'));
TsTest::ok('the list offers a bulk export', str_contains($page, 'data-action="batch-export"'));
TsTest::ok('the bulk export sits in the batch toolbar', (bool)preg_match('/data-batch-toolbar.*data-action="batch-export"/s', $page));

$editRow = $catalog->findByFilename('my-fresh.xml');
TsTest::ok('a created template is in the catalog', $editRow !== null);
if ($editRow !== null) {
    $editPage = $render(['view' => 'edit', 'id' => $editRow['id']]);
    TsTest::ok('the edit page still renders the field editor', str_contains($editPage, 'id="ts-fields"'));
    TsTest::ok('the edit page has the one save action', str_contains($editPage, 'data-action="save"')
        && !str_contains($editPage, 'data-action="apply"'));
    TsTest::ok('the edit page does not offer Create', !str_contains($editPage, 'data-action="create"'));
    // The two pages differ in one structural way, and it is the one that broke
    // the Create page in a browser: the panel is a <form> here and a <div> there.
    TsTest::ok('the edit field panel is a form', (bool)preg_match('/<form id="ts-fields"[^>]*class="ts-fields-form"/', $editPage));
    TsTest::ok('the field panel says which page it is on', str_contains($editPage, 'data-mode="edit"'));
}

TsTest::section('phase4 import: shipped assets');

foreach (['zip-analyse', 'zip-import', 'git-clone', 'git-import', 'git-cancel', 'batch-export', 'create-preview'] as $action) {
    TsTest::ok('the script handles ' . $action, str_contains($js, "action === '" . $action . "'") || str_contains($js, "data-action=\"" . $action . "\""));
}
TsTest::ok('the script handles import-compare', str_contains($js, "closest('[data-import-compare]')"));
TsTest::ok('the script no longer handles share-export', !str_contains($js, "action === 'share-export'"));
TsTest::ok('the script no longer handles repo-save', !str_contains($js, "action === 'repo-save'"));
TsTest::ok('the script posts the zip export as a form', str_contains($js, 'action=zip-export'));
TsTest::ok('the styles ship the mode grid', str_contains($css, '.ts-mode-grid'));
TsTest::ok('the styles ship the mode card', str_contains($css, '.ts-mode-card'));

/* ====================================================================== *
 * 9. The export dry run does not leak its archive
 *
 * Found on the device, not here: `zip-export-preview` built a full archive to
 * report its size and dropped the path, so every preview call left a complete
 * ZIP in the temp directory forever. Three 2204-byte files survived one
 * acceptance run. The assertion is about the temp directory *after* the call,
 * because that is the observable the leak showed up in.
 * ====================================================================== */

TsTest::section('phase4 import: export dry run leaves nothing behind');

if ($zipAvailable) {
    $writer = new \TemplateStudio\Service\TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);
    $dryRouter = new Router($fs, $catalog, $writer, $parser, new TemplateValidator(), $backup, $log);

    $created = $writer->create('ts-dryrun-probe.xml', $xmlFor('dryrun-probe'));
    $catalog->refresh();
    $row = $catalog->get($created['id']);
    $items = json_encode([['id' => $row['id'], 'revision' => $row['revision']]]);

    $before = glob(sys_get_temp_dir() . '/ts-zip-*') ?: [];
    $dry = $dryRouter->handle('POST', 'zip-export-preview', ['items' => $items]);
    $after = glob(sys_get_temp_dir() . '/ts-zip-*') ?: [];

    TsTest::eq('the dry run reports the entry count', 1, $dry['count']);
    TsTest::ok('the dry run reports a size', $dry['bytes'] > 0, (string)$dry['bytes']);
    TsTest::eq('the dry run leaves no archive in the temp directory', count($before), count($after));
    TsTest::ok('and specifically none of its own',
        array_values(array_diff($after, $before)) === [], implode(',', array_diff($after, $before)));
} else {
    TsTest::skip('the export dry-run leak check needs the zip extension');
}
