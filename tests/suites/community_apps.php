<?php
declare(strict_types=1);
/*
 * Community Applications metadata contract.
 *
 * A CA submission is rejected (or reviewed away) when the repository metadata
 * drifts from the plugin manifest: a <PluginURL> that does not match the .plg
 * installs an old build, a <MinVer> that contradicts the .plg min attribute
 * advertises untested support, and a dead icon URL leaves a blank listing.
 *
 * These assertions mirror what the CA Validate + Scan step checks, so a local
 * `php tests/run.php` catches the problem before the portal does.
 */

$caRawPrefix = 'https://raw.githubusercontent.com/wilcool/unraid-template-studio/main/';

$caLoad = static function (string $path): ?DOMDocument {
    if (!is_file($path)) {
        return null;
    }
    $doc  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok   = $doc->load($path, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    return $ok ? $doc : null;
};

$caText = static function (?DOMDocument $doc, string $tag): string {
    if ($doc === null) {
        return '';
    }
    $node = $doc->getElementsByTagName($tag)->item(0);

    return $node === null ? '' : trim($node->textContent);
};

/* Maps a raw.githubusercontent.com URL in this repository to a local path. */
$caRepoPath = static function (string $url) use ($caRawPrefix): ?string {
    return str_starts_with($url, $caRawPrefix) ? substr($url, strlen($caRawPrefix)) : null;
};

$caIsPng = static function (string $path): bool {
    $head = @file_get_contents($path, false, null, 0, 8);

    return is_string($head) && $head === "\x89PNG\r\n\x1a\n";
};

$caIsSvg = static function (string $path): bool {
    $head = @file_get_contents($path, false, null, 0, 512);

    return is_string($head) && (str_contains($head, '<svg') || str_contains($head, '<?xml'));
};

$caPlaceholders = [
    'example.com',
    'YOUR_GITHUB_USERNAME',
    'YOUR_REPO_NAME',
    'YOUR_PLUGIN_REPO',
    'YOUR_SUPPORT_TOPIC',
    'example-plugin',
];

$plgDoc = $caLoad('plugin/template-studio.plg');
$plg    = $plgDoc?->documentElement;
$plgAttr = static function (string $name) use ($plg): string {
    return $plg instanceof DOMElement ? $plg->getAttribute($name) : '';
};

$profile = $caLoad('ca_profile.xml');

TsTest::section('community apps: repository profile');

TsTest::ok('ca_profile.xml exists at the repository root', is_file('ca_profile.xml'));
TsTest::ok('ca_profile.xml parses as XML', $profile !== null);
TsTest::ok('the root element is CommunityApplications', $profile?->documentElement?->nodeName === 'CommunityApplications');
TsTest::ok('the profile is non-empty (CA blocks finalization without it)', strlen($caText($profile, 'Profile')) >= 80);
TsTest::ok('the profile names the repository web page', str_starts_with($caText($profile, 'WebPage'), 'https://github.com/wilcool/'));

$profileIcon = $caText($profile, 'Icon');
$profileIconPath = $caRepoPath($profileIcon);

TsTest::ok('the profile icon points into this repository', $profileIconPath !== null, $profileIcon);
TsTest::ok('the profile icon file exists', $profileIconPath !== null && is_file($profileIconPath));
// CA's scan flags a repository profile whose icon does not follow the starter
// layout: icon.svg at the repository root.
TsTest::ok('the profile icon is the repository-root icon.svg', $profileIconPath === 'icon.svg', (string)$profileIconPath);
TsTest::ok('the profile icon is real SVG', $profileIconPath !== null && $caIsSvg($profileIconPath));

$wrapperPath = 'plugins/template-studio.xml';
$wrapper     = $caLoad($wrapperPath);

TsTest::section('community apps: plugin wrapper');

TsTest::ok('plugins/template-studio.xml exists', is_file($wrapperPath));
TsTest::ok('the wrapper parses as XML', $wrapper !== null);
TsTest::ok('the wrapper root element is Plugin', $wrapper?->documentElement?->nodeName === 'Plugin');
TsTest::ok('the wrapper declares a display name', $caText($wrapper, 'Name') === 'Template Studio');
TsTest::ok('the wrapper declares an author', $caText($wrapper, 'PluginAuthor') !== '');
TsTest::ok('the wrapper has a reviewable overview', strlen($caText($wrapper, 'Overview')) >= 80);
TsTest::ok('the wrapper declares a category path', str_contains($caText($wrapper, 'Category'), ':'));
TsTest::ok('the wrapper declares the MIT license', $caText($wrapper, 'License') === 'MIT');

$wrapperIcon = $caText($wrapper, 'Icon');
$wrapperIconPath = $caRepoPath($wrapperIcon);

TsTest::ok('the wrapper icon points into this repository', $wrapperIconPath !== null, $wrapperIcon);
TsTest::ok('the wrapper icon file exists', $wrapperIconPath !== null && is_file($wrapperIconPath));
TsTest::ok('the wrapper icon is a real PNG', $wrapperIconPath !== null && $caIsPng($wrapperIconPath));
// The plugin listing keeps the PNG the plugin itself installs, so the CA card
// and the Unraid Plugins row show the same image. The repository profile uses
// icon.svg; they are different surfaces and must not be forced into one file.
TsTest::ok('the wrapper icon is the PNG the plugin installs',
    $wrapperIconPath !== null && str_ends_with($wrapperIconPath, '/images/template-studio.png'), (string)$wrapperIconPath);

TsTest::section('community apps: manifest consistency');

// The install URL, support link and minimum version must be identical in both
// places: CA reads the wrapper for the listing but Unraid installs the .plg.
TsTest::ok('the wrapper PluginURL equals the plg pluginURL',
    $caText($wrapper, 'PluginURL') !== '' && $caText($wrapper, 'PluginURL') === $plgAttr('pluginURL'),
    $caText($wrapper, 'PluginURL'));
TsTest::ok('the wrapper PluginURL ends with the published manifest',
    str_ends_with($caText($wrapper, 'PluginURL'), '/plugin/template-studio.plg'));
TsTest::ok('the wrapper MinVer equals the plg min attribute',
    $caText($wrapper, 'MinVer') !== '' && $caText($wrapper, 'MinVer') === $plgAttr('min'),
    $caText($wrapper, 'MinVer') . ' vs ' . $plgAttr('min'));
TsTest::ok('the wrapper Support equals the plg support attribute',
    $caText($wrapper, 'Support') === $plgAttr('support'));
TsTest::ok('the wrapper Project equals the plg project attribute',
    $caText($wrapper, 'Project') === $plgAttr('project'));
TsTest::ok('the declared minimum is not an untested release line',
    version_compare($plgAttr('min'), '7.0.0', '>='));

$version = $plgAttr('version');
$versionFile = trim((string)@file_get_contents('plugin/VERSION'));

TsTest::section('community apps: release version');

TsTest::ok('the plg declares a version', $version !== '');
TsTest::ok('the version is the YYYY.MM.DD.HHMMSS build time', preg_match('/^\d{4}\.\d{2}\.\d{2}\.\d{6}$/', $version) === 1, $version);
TsTest::ok('plugin/VERSION matches the plg version (single source of truth)', $versionFile === $version, $versionFile . ' vs ' . $version);
TsTest::ok('CHANGELOG.md records this version', str_contains((string)file_get_contents('CHANGELOG.md'), '## [' . $version . ']'));

TsTest::section('community apps: no template metadata leaks');

$metadata = (string)file_get_contents('ca_profile.xml') . (string)@file_get_contents($wrapperPath);

foreach ($caPlaceholders as $token) {
    TsTest::ok('no "' . $token . '" in the CA metadata', !str_contains($metadata, $token));
}

// An icon URL that only works on a developer machine is the most common CA
// scan failure: the URL must resolve to a file that is actually committed.
TsTest::ok('the icon is committed, not generated at build time',
    $wrapperIconPath !== null && str_starts_with($wrapperIconPath, 'plugin/source/'));

/*
 * CA walks every *.xml file in the repository and treats each one as a
 * submittable app. A template fixture therefore becomes a reported Docker app:
 * `malformed-unclosed.xml` is a parse failure, `plex.xml` is a duplicate of
 * binhex's Plex, and every `example/…` fixture is an unpullable image.
 *
 * The scan has no include-list, so the only defence is to keep the repository
 * free of stray XML. Fixtures live as `*.xml.fixture`; this asserts nobody
 * adds a `.xml` back outside the two paths CA is meant to read.
 */
TsTest::section('community apps: no stray XML in the repository');

$caAllowedXml = static function (string $relative): bool {
    if ($relative === 'ca_profile.xml') {
        return true;
    }
    // Plugin wrappers: one file per plugin, directly under plugins/.
    return str_starts_with($relative, 'plugins/') && substr_count($relative, '/') === 1;
};

$strayXml = [];
$caRoot   = str_replace('\\', '/', realpath(TsTest::root()) ?: TsTest::root());
$caWalker = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($caRoot, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($caWalker as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'xml') {
        continue;
    }
    $relative = str_replace('\\', '/', $file->getPathname());
    $relative = ltrim(substr($relative, strlen($caRoot)), '/');
    // .git holds history, not repository content; .tools is a local runtime;
    // .workbuddy and plugin/archive are ignored build/agent state.
    if (preg_match('#^(\.git|\.tools|\.workbuddy|plugin/archive)/#', $relative) === 1) {
        continue;
    }
    if (!$caAllowedXml($relative)) {
        $strayXml[] = $relative;
    }
}

TsTest::ok(
    'only ca_profile.xml and plugins/*.xml are readable as CA apps',
    $strayXml === [],
    implode(', ', $strayXml)
);

// The fixtures must still exist — renaming them out of the scan must not be
// mistaken for deleting coverage.
TsTest::ok('the fixture corpus is still present', count(TsTest::corpus()) >= 16, 'count=' . count(TsTest::corpus()));
TsTest::ok(
    'no fixture is stored with a bare .xml suffix',
    glob('tests/fixtures/xml/*.xml') === [] && glob('tests/fixtures/xml/real-world/*.xml') === []
);
