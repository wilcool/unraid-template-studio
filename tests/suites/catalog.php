<?php
declare(strict_types=1);
/*
 * Catalog: two roots, stable IDs, revision, origin, shadowing, search,
 * invalid-file reporting. Uses real files in temp directories.
 */

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Fs\PathPolicy;

TsTest::section('catalog: two roots');

$base   = TsTest::tempDir('catalog');
$user   = $base . '/user';
$system = $base . '/system';
@mkdir($user, 0700, true);
@mkdir($system, 0700, true);

copy(TsTest::fixture('path-only.xml'), $user . '/alpha.xml');
copy(TsTest::fixture('real-world/plex.xml'), $user . '/beta.xml');
copy(TsTest::fixture('malformed-unclosed.xml'), $user . '/broken.xml');
copy(TsTest::fixture('path-only.xml'), $system . '/alpha.xml');
copy(TsTest::fixture('device-only.xml'), $system . '/sys-one.xml');

$fs      = new FilesystemAdapter(['user' => $user, 'system' => $system]);
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);

$rows = $catalog->list();
TsTest::eq('lists both roots', 5, count($rows));
TsTest::eq('user templates sort first', ['user', 'user', 'user'], array_column(array_slice($rows, 0, 3), 'origin'));
TsTest::eq(
    'system templates follow',
    ['system', 'system'],
    array_column(array_slice($rows, 3), 'origin')
);

$alphaUser   = null;
$alphaSystem = null;
foreach ($rows as $row) {
    if ($row['filename'] === 'alpha.xml' && $row['origin'] === 'user') {
        $alphaUser = $row;
    }
    if ($row['filename'] === 'alpha.xml' && $row['origin'] === 'system') {
        $alphaSystem = $row;
    }
}
TsTest::ok('user copy of a colliding filename is not shadowed', $alphaUser !== null && $alphaUser['shadowed'] === false);
TsTest::ok('system copy of a colliding filename is marked shadowed', $alphaSystem !== null && $alphaSystem['shadowed'] === true);
TsTest::ok('user templates are writable', $alphaUser['writable'] === true);
TsTest::ok('system templates are not writable', $alphaSystem['writable'] === false);

$ids = array_column($rows, 'id');
TsTest::eq('ids are unique', count($ids), count(array_unique($ids)));
$allMatch = true;
foreach ($ids as $id) {
    if (!PathPolicy::isSafeId($id)) {
        $allMatch = false;
    }
}
TsTest::ok('ids match the u-/s- hex pattern', $allMatch);

TsTest::eq(
    'id is deterministic from origin + filename',
    TemplateCatalog::idFor('user', 'alpha.xml'),
    $alphaUser['id']
);
TsTest::ok(
    'same filename has different ids per origin',
    $alphaUser['id'] !== $alphaSystem['id']
);
TsTest::ok('id does not leak the filesystem path', !str_contains($alphaUser['id'], '/'));

$again = $catalog->list();
TsTest::eq('ids are stable across scans', $ids, array_column($again, 'id'));

TsTest::section('catalog: metadata and status');

$byName = [];
foreach ($rows as $row) {
    $byName[$row['origin'] . '/' . $row['filename']] = $row;
}

TsTest::eq('name read from XML', 'binhex-plex', $byName['user/beta.xml']['name']);
TsTest::eq('repository read from XML', 'ghcr.io/binhex/arch-plex', $byName['user/beta.xml']['repository']);
TsTest::eq('config count read from XML', 14, $byName['user/beta.xml']['configCount']);
TsTest::ok('revision is a sha256 hex digest', preg_match('/^[a-f0-9]{64}$/', $byName['user/beta.xml']['revision']) === 1);
TsTest::ok('modifiedAt is an ISO timestamp', str_starts_with($byName['user/beta.xml']['modifiedAt'], '2'));
TsTest::eq('malformed template is listed as invalid', 'invalid', $byName['user/broken.xml']['validationStatus']);
TsTest::ok('malformed template still appears with a size', $byName['user/broken.xml']['size'] > 0);
TsTest::eq('valid template is listed ok', 'ok', $byName['user/alpha.xml']['validationStatus']);

TsTest::section('catalog: lookup');

TsTest::eq('search matches name', 1, count($catalog->list('plex')));
TsTest::eq('search is case-insensitive', 1, count($catalog->list('BINHEX')));
TsTest::eq('search matches filename', 1, count($catalog->list('sys-one')));
TsTest::eq('search without match is empty', 0, count($catalog->list('no-such-template')));

$found = $catalog->findByFilename('alpha.xml');
TsTest::eq('findByFilename prefers the user copy', 'user', $found['origin'] ?? '');

$doc = $catalog->document($byName['user/beta.xml']['id']);
TsTest::eq('document() returns the parsed model', 'binhex-plex', $doc->container()['name']);

TsTest::throwsCode(
    'unknown id is NOT_FOUND',
    'NOT_FOUND',
    fn() => $catalog->get('u-000000000000')
);
TsTest::throwsCode(
    'path-like id is NOT_FOUND, not resolved as a path',
    'NOT_FOUND',
    fn() => $catalog->get('../../etc/passwd')
);
