<?php
declare(strict_types=1);
/*
 * Filesystem adapter + path policy: allowlisted roots, containment,
 * symlink refusal, atomic write with verification gate.
 */

use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;

TsTest::section('filesystem: filename policy');

TsTest::ok('normal template name accepted', PathPolicy::isSafeFilename('my-plex.xml'));
TsTest::ok('space and dash accepted', PathPolicy::isSafeFilename('my plex-2.xml'));
TsTest::ok('traversal rejected', !PathPolicy::isSafeFilename('../evil.xml'));
TsTest::ok('path separator rejected', !PathPolicy::isSafeFilename('sub/evil.xml'));
TsTest::ok('backslash rejected', !PathPolicy::isSafeFilename('sub\\evil.xml'));
TsTest::ok('non-xml extension rejected', !PathPolicy::isSafeFilename('evil.php'));
TsTest::ok('hidden file rejected', !PathPolicy::isSafeFilename('.evil.xml'));
TsTest::ok('trailing dot rejected', !PathPolicy::isSafeFilename('evil.xml.'));
TsTest::ok('trailing space rejected', !PathPolicy::isSafeFilename('evil.xml '));
TsTest::ok('empty name rejected', !PathPolicy::isSafeFilename(''));
TsTest::ok('over-long name rejected', !PathPolicy::isSafeFilename(str_repeat('a', 70) . '.xml'));

TsTest::ok('containment accepts child', PathPolicy::isContainedIn('/boot/a/b.xml', '/boot/a'));
TsTest::ok('containment rejects sibling', !PathPolicy::isContainedIn('/boot/ab/x.xml', '/boot/a'));
TsTest::ok('containment rejects parent', !PathPolicy::isContainedIn('/boot/x.xml', '/boot/a'));
TsTest::ok('containment handles windows separators', PathPolicy::isContainedIn('C:\\boot\\a\\x.xml', 'C:\\boot\\a'));

TsTest::section('filesystem: adapter');

$base   = TsTest::tempDir('fs');
$user   = $base . '/user';
$system = $base . '/system';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);

$fs  = new FilesystemAdapter(['user' => $user, 'system' => $system]);
$xml = '<?xml version="1.0"?><Container version="2"><Name>fs</Name></Container>';

$rev = $fs->writeAtomic('user', 'fs-test.xml', $xml);
TsTest::eq('write returns sha256 of bytes', hash('sha256', $xml), $rev);

$read = $fs->read('user', 'fs-test.xml');
TsTest::eq('read returns identical bytes', $xml, $read['bytes']);
TsTest::eq('read revision matches write revision', $rev, $read['revision']);
TsTest::ok('exists() sees written file', $fs->exists('user', 'fs-test.xml'));
TsTest::ok('exists() is false for unknown', !$fs->exists('user', 'ghost.xml'));

TsTest::throwsCode(
    'read-only root refuses writes',
    'PATH_NOT_ALLOWED',
    fn() => $fs->writeAtomic('system', 'x.xml', $xml)
);
TsTest::throwsCode(
    'traversal filename refused before touching disk',
    'PATH_NOT_ALLOWED',
    fn() => $fs->writeAtomic('user', '../escape.xml', $xml)
);
TsTest::throwsCode(
    'missing template is NOT_FOUND',
    'NOT_FOUND',
    fn() => $fs->read('user', 'nope.xml')
);
TsTest::throwsCode(
    'unknown origin refused',
    'PATH_NOT_ALLOWED',
    fn() => $fs->read('bogus', 'x.xml')
);

// Verification gate: a failed post-write check must not replace the original.
$before = hash_file('sha256', $user . '/fs-test.xml');
TsTest::throwsCode(
    'failed verifier aborts the write',
    'WRITE_FAILED',
    fn() => $fs->writeAtomic('user', 'fs-test.xml', '<!-- replaced -->', fn(string $tmp): bool => false)
);
TsTest::eq('original file unchanged after failed write', $before, hash_file('sha256', $user . '/fs-test.xml'));
$leftovers = array_values(array_filter(
    scandir($user) ?: [],
    static fn(string $n): bool => str_contains($n, '.ts-')
));
TsTest::eq('no temp files left behind', [], $leftovers);

// Verifier runs against the temp file, before the rename.
$seen = '';
$fs->writeAtomic('user', 'fs-test.xml', $xml, function (string $tmp) use (&$seen): bool {
    $seen = (string)file_get_contents($tmp);
    return true;
});
TsTest::ok('verifier receives uncommitted temp content', str_contains($seen, '<Name>fs</Name>'));

// Size cap applies before reading.
TsTest::write($user, 'big.xml', str_repeat('x', 128));
TsTest::throwsCode(
    'oversized file refused before read',
    'INVALID_REQUEST',
    fn() => $fs->read('user', 'big.xml', 64)
);

// Missing user root is created only for the writable origin.
$nested = new FilesystemAdapter(['user' => $base . '/deep/nested/user', 'system' => $system]);
$nested->writeAtomic('user', 'a.xml', $xml);
TsTest::ok('missing user root created on demand', is_file($base . '/deep/nested/user/a.xml'));

// Symlinks must never be read, even when they point inside the root.
$outside = $base . '/outside';
@mkdir($outside, 0700, true);
file_put_contents($outside . '/target.xml', $xml);
if (function_exists('symlink') && @symlink($outside . '/target.xml', $user . '/link.xml')) {
    $names = array_column($fs->scan('user'), 'filename');
    TsTest::ok('scan skips symlinked template', !in_array('link.xml', $names, true));
    TsTest::throwsCode(
        'symlinked template refused on read',
        'PATH_NOT_ALLOWED',
        fn() => $fs->read('user', 'link.xml')
    );
} else {
    TsTest::skip('symlink refusal (not permitted on this platform)');
}

// Directory listing is filtered to safe *.xml entries only.
TsTest::write($user, 'notes.txt', 'ignore me');
$names = array_column($fs->scan('user'), 'filename');
TsTest::ok('scan lists only .xml files', !in_array('notes.txt', $names, true));
TsTest::ok('scan sees real templates', in_array('fs-test.xml', $names, true));

// Delete is user-root only.
$fs->delete('user', 'fs-test.xml');
TsTest::ok('deleted template is gone', !$fs->exists('user', 'fs-test.xml'));
TsTest::throwsCode(
    'system root refuses deletes',
    'PATH_NOT_ALLOWED',
    fn() => $fs->delete('system', 'anything.xml')
);
