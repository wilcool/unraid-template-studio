<?php
declare(strict_types=1);
/*
 * Render real pages to disk for the browser probe.
 *
 * The offline suite asserts markup and CSS contracts; it cannot assert that a
 * long XML line is actually reachable, or that the Decision column is actually
 * inside its table. Those are computed-layout questions, so this writes the
 * pages the plugin renders and probe-uipolish.js measures them in Chrome.
 *
 * Usage: php tests/dev-harness/render-probe-pages.php <output-dir>
 */

require __DIR__ . '/../support.php';
require __DIR__ . '/../../plugin/source/usr/local/emhttp/plugins/template-studio/src/bootstrap.php';

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\TemplateWriter;
use TemplateStudio\Ui\PageView;

$out = $argv[1] ?? sys_get_temp_dir() . '/ts-probe';
@mkdir($out, 0777, true);

$base = $out . '/data';
@mkdir($base . '/user', 0700, true);
@mkdir($base . '/system', 0700, true);
@mkdir($base . '/plugin', 0700, true);

// A template with one very long line, which is the case that was clipped: the
// painted copy used to be translated inside a box that could not scroll.
$longOverview = 'A file list program that supports multiple storage, and supports web browsing and webdav, '
    . 'powered by gin and React. English documents are translated using a machine translation service.';
$xml = '<?xml version="1.0"?>' . "\n"
    . '<Container version="2">' . "\n"
    . '  <Name>alist</Name>' . "\n"
    . '  <Repository>xhfe/alist:latest</Repository>' . "\n"
    . '  <Network>bridge</Network>' . "\n"
    . '  <Overview>' . $longOverview . '</Overview>' . "\n"
    . '  <Config Name="Web UI Port" Target="5244" Default="5244" Mode="tcp" Description="Web UI Port: 5244" Type="Port" Display="always" Required="false" Mask="false">5244</Config>' . "\n"
    . '  <Config Name="Data" Target="/opt/alist/data" Default="/mnt/user/appdata/alist" Mode="rw" Description="Data" Type="Path" Display="always" Required="true" Mask="false">/mnt/user/appdata/alist</Config>' . "\n"
    . '  <Config Name="PUID" Target="PUID" Default="99" Mode="" Description="User ID" Type="Variable" Display="advanced" Required="true" Mask="false">99</Config>' . "\n"
    . '</Container>' . "\n";
file_put_contents($base . '/user/my-alist.xml', $xml);
touch($base . '/user/my-alist.xml', time() - 7200);

foreach (['beta', 'gamma'] as $i => $name) {
    $body = '<?xml version="1.0"?>' . "\n" . '<Container version="2">'
        . '<Name>' . $name . '</Name><Repository>example/' . $name . '</Repository>'
        . '<Network>bridge</Network></Container>' . "\n";
    file_put_contents($base . '/user/' . $name . '.xml', $body);
    touch($base . '/user/' . $name . '.xml', time() - $i * 60);
}

$fs      = new FilesystemAdapter(['user' => $base . '/user', 'system' => $base . '/system'], $base . '/plugin');
$parser  = new TemplateParser();
$catalog = new TemplateCatalog($fs, $parser);
$backup  = new BackupManager($base . '/backups');
$log     = new AuditLog($base . '/logs/operations.jsonl');
$writer  = new TemplateWriter($fs, $catalog, $parser, new TemplateValidator(), $backup, $log);

$pages = [
    'list'   => ['view' => 'list'],
    'edit'   => ['view' => 'edit', 'id' => TemplateCatalog::idFor('user', 'my-alist.xml')],
    'manual' => ['view' => 'new', 'mode' => 'manual'],
    'zip'    => ['view' => 'new', 'mode' => 'zip'],
];

$files = [];
foreach ($pages as $name => $get) {
    $html = PageView::render($get, 'csrf-probe', $catalog, $backup, $log, $fs);
    // Keep only the plugin's fragment: the WebGUI frame is not available here.
    $start = strpos($html, '<div id="ts-app"');
    if ($start === false) {
        fwrite(STDERR, "no #ts-app in the {$name} page\n");
        exit(1);
    }
    $file = $out . '/' . $name . '.html';
    file_put_contents($file, $html);
    $files[$name] = $file;
}

echo json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
