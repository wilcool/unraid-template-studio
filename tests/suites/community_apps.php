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
TsTest::ok('the profile icon is a real PNG', $profileIconPath !== null && $caIsPng($profileIconPath));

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
TsTest::ok('both metadata files use the same icon', $wrapperIcon === $profileIcon);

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
