<?php
declare(strict_types=1);
/*
 * Build the fixtures `tests/browser/live-uipolish.js` needs.
 *
 * Run ON THE DEVICE, because the browser run measures that device:
 *
 *   php -d auto_prepend_file= tests/dev-harness/make-live-fixtures.php
 *   scp root@<server>:/tmp/ts-live-*.zip tests/browser/
 *   scp root@<server>:/tmp/ts-live-longline.xml tests/browser/
 *
 * Two reasons these are generated rather than committed:
 *
 *   1. The long-line template is the *subject* of the horizontal-scroll check,
 *      so its line length is part of the test. A committed file would drift the
 *      moment someone reformatted it.
 *   2. A ZIP is a binary, and the repository tracks no binaries beyond the
 *      plugin's own icon (see tests/fixtures/README.md: fixtures are stored as
 *      `*.xml.fixture` text precisely so a text diff stays readable and the
 *      Community Applications scan stays clean).
 *
 * The conflict archive is the important one. A Compare button is rendered only
 * for a row whose file already exists with different contents, so an all-new
 * archive renders the select alone — and the defect this round fixed ("the
 * rightmost button is cut out and does nothing") lives in that button.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$userRoot = getenv('TS_USER_ROOT') ?: '/boot/config/plugins/dockerMan/templates-user';
$outDir   = getenv('TS_FIXTURE_DIR') ?: '/tmp';

if (!is_dir($userRoot)) {
    fwrite(STDERR, "not an Unraid template root: {$userRoot}\n");
    fwrite(STDERR, "set TS_USER_ROOT to run this against a copy.\n");
    exit(1);
}
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "ext-zip is missing; the ZIP fixtures cannot be built here.\n");
    exit(1);
}

const FIXTURE_NAME = 'ts-live-longline';

// A very long Description: the same URL repeated, then a distinctive tail, which
// is what the browser check looks for after scrolling fully right, so a failure
// says "the end of the line is not on screen" rather than "scrolling moved
// something". The Config line it produces is 494 characters wide, measured on
// the 7.4.1 box (the Description is 208 of them).
$long = str_repeat('https://example.invalid/path/segment/', 8) . 'end-of-a-very-long-line';

$template = '<?xml version="1.0"?>' . "\n"
    . '<Container version="2">' . "\n"
    . '  <Name>' . FIXTURE_NAME . '</Name>' . "\n"
    . '  <Repository>ghcr.io/example/' . FIXTURE_NAME . ':latest</Repository>' . "\n"
    . '  <Network>bridge</Network>' . "\n"
    . '  <Config Name="Data" Target="/data" Default="" Mode="rw" Description="' . $long . '"'
    . ' Type="Path" Display="always" Required="false" Mask="false">'
    . '/mnt/user/appdata/' . FIXTURE_NAME . '</Config>' . "\n"
    . '  <Config Name="Web" Target="8080" Default="8080" Mode="tcp" Description="Web UI port"'
    . ' Type="Port" Display="always" Required="false" Mask="false">8080</Config>' . "\n"
    . '</Container>' . "\n";

$templatePath = rtrim($outDir, '/') . '/' . FIXTURE_NAME . '.xml';
file_put_contents($templatePath, $template);
echo 'template : ', $templatePath, ' (', strlen($template), " bytes)\n";

// Install it into the user root as well: the browser run edits this file, so it
// has to be a real template the list shows, not just an archive member.
$installed = rtrim($userRoot, '/') . '/' . FIXTURE_NAME . '.xml';
file_put_contents($installed, $template);
echo 'installed: ', $installed, "\n";

/**
 * Write a one-entry archive.
 *
 * @param array<string,string> $entries filename => contents
 */
$zipTo = static function (string $path, array $entries): void {
    @unlink($path);
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "cannot create {$path}\n");
        exit(1);
    }
    foreach ($entries as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
    echo 'archive  : ', $path, ' (', filesize($path), " bytes)\n";
};

// New row: the name does not exist on the box, so the plan classifies it "new"
// and the import writes one file. Used by the write-path check.
$zipTo(rtrim($outDir, '/') . '/ts-live-import.zip', [
    'ts-live-import.xml' => '<?xml version="1.0"?>' . "\n"
        . '<Container version="2">' . "\n"
        . '  <Name>ts-live-import</Name>' . "\n"
        . '  <Repository>ghcr.io/example/ts-live-import:latest</Repository>' . "\n"
        . '  <Network>bridge</Network>' . "\n"
        . '  <Config Name="Data" Target="/data" Default="" Mode="rw" Description="Data"'
        . ' Type="Path" Display="always" Required="false" Mask="false">'
        . '/mnt/user/appdata/ts-live-import</Config>' . "\n"
        . '</Container>' . "\n",
]);

// Conflict row: same filename, different contents. This is the only row class
// that renders a Compare button — see the note at the top of this file.
$conflict = str_replace('Target="8080"', 'Target="9090"', $template);
if ($conflict === $template) {
    fwrite(STDERR, "the conflict archive would be identical to the local file\n");
    exit(1);
}
$zipTo(rtrim($outDir, '/') . '/ts-live-conflict.zip', [FIXTURE_NAME . '.xml' => $conflict]);

echo "\nCopy them to the browser harness and run it from the repository root:\n";
echo '  scp root@<server>:' . rtrim($outDir, '/') . '/ts-live-*.zip tests/browser/' . "\n";
echo "  TS_SID=<session id> node tests/browser/live-uipolish.js\n";
echo "\nClean up afterwards:\n";
echo '  rm ' . rtrim($userRoot, '/') . '/ts-live-*.xml' . "\n";
