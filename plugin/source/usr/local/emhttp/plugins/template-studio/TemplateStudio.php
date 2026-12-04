<?php
/*
 * Unraid Template Studio — Phase 0 diagnostics page.
 *
 * Read-only: reports Unraid version, PHP capabilities, template directory
 * status and a parse summary of each user template. Demonstrates:
 *   - .page / .php Unraid page convention
 *   - fixed server-side roots (no browser-supplied paths)
 *   - XXE-safe libxml settings (NONET, no entity substitution)
 *   - htmlspecialchars() on all output (XSS)
 *   - no logging or display of Config Default values (potential secrets)
 */

const TS_TEMPLATE_DIR = '/boot/config/plugins/dockerMan/templates-user';

/* ---------- helpers ---------- */

function ts_php_version(): string
{
    return PHP_VERSION;
}

function ts_dom_available(): array
{
    return [
        'dom'     => extension_loaded('dom'),
        'libxml'  => extension_loaded('libxml'),
        'xml'     => extension_loaded('xml'),
        'zip'     => extension_loaded('zip'),
        'json'    => extension_loaded('json'),
        'libxml_version' => defined('LIBXML_VERSION') ? LIBXML_VERSION : 0,
    ];
}

function ts_unraid_version(): string
{
    $ini = @parse_ini_file('/etc/unraid-version');
    if (is_array($ini)) {
        foreach ($ini as $k => $v) {
            if (strcasecmp((string)$k, 'version') === 0) {
                return (string)$v;
            }
        }
    }
    $raw = @file_get_contents('/etc/unraid-version');
    return $raw === false ? 'unknown' : trim($raw);
}

function ts_template_dir(): array
{
    return [
        'path'        => TS_TEMPLATE_DIR,
        'exists'      => is_dir(TS_TEMPLATE_DIR),
        'readable'    => is_readable(TS_TEMPLATE_DIR),
        'writable'    => is_writable(TS_TEMPLATE_DIR),
        'realpath_ok' => realpath(TS_TEMPLATE_DIR) !== false,
    ];
}

/**
 * Parse one template file with external entity resolution disabled.
 * Returns counts only — never returns Config values (may be secrets).
 */
function ts_parse_template(string $path): array
{
    $result = [
        'file'          => basename($path),
        'parse'         => 'unknown',
        'configs'       => 0,
        'unknown_nodes' => 0,
    ];
    $xml = @file_get_contents($path);
    if ($xml === false) {
        $result['parse'] = 'unreadable';
        return $result;
    }

    $old = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    // XXE hardening: LIBXML_NONET blocks network access; we deliberately do
    // NOT pass LIBXML_NOENT (entity substitution). On libxml >= 2.9 with
    // PHP 8+, external entity loading is disabled by default.
    $ok = $doc->loadXML($xml, LIBXML_NONET);
    if (!$ok) {
        $result['parse'] = 'malformed';
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        return $result;
    }
    libxml_clear_errors();
    libxml_use_internal_errors($old);

    $root = $doc->documentElement;
    $result['root'] = $root !== null ? $root->localName : '';
    $result['configs'] = $root !== null ? $root->getElementsByTagName('Config')->length : 0;

    // Count unknown children for preservation planning (names only, no values).
    $known = [
        'Name', 'Repository', 'Registry', 'Network', 'Networking', 'Shell', 'Privileged',
        'PrivilegedReq', 'Overview', 'Support', 'Project', 'Category', 'WebUI', 'TemplateURL',
        'Icon', 'IconSecure', 'Requires', 'ExtraParams', 'Config', 'PostArgs', 'Date', 'Changes',
        'Beta', 'GitHub', 'ReadMe', 'DonateText', 'DonateLink', 'DonateImg',
    ];
    if ($root !== null) {
        foreach ($root->childNodes as $node) {
            if ($node->nodeType === XML_ELEMENT_NODE && !in_array($node->nodeName, $known, true)) {
                $result['unknown_nodes']++;
            }
        }
    }
    $result['parse'] = 'ok';
    return $result;
}

function ts_scan_templates(): array
{
    $out = [];
    if (!is_dir(TS_TEMPLATE_DIR)) {
        return $out;
    }
    $entries = @scandir(TS_TEMPLATE_DIR);
    if ($entries === false) {
        return $out;
    }
    foreach ($entries as $e) {
        if (substr($e, -4) === '.xml') {
            $out[] = ts_parse_template(TS_TEMPLATE_DIR . '/' . $e);
        }
    }
    return $out;
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ---------- render ---------- */

$unraid  = ts_unraid_version();
$php     = ts_php_version();
$exts    = ts_dom_available();
$dir     = ts_template_dir();
$scanned = ts_scan_templates();
$valid   = count(array_filter($scanned, fn($r) => $r['parse'] === 'ok'));
?>
<style>
.ts-box { border:1px solid #ccc; border-radius:6px; padding:14px 18px; margin:12px 0; }
.ts-ok   { color:#0a7d38; font-weight:600; }
.ts-bad  { color:#c0392b; font-weight:600; }
.ts-warn { color:#b7791f; font-weight:600; }
table.ts-table { border-collapse:collapse; width:100%; }
table.ts-table th, table.ts-table td { border:1px solid #ddd; padding:4px 10px; text-align:left; }
</style>

<div class="ts-box">
  <h3><?= h(_('Template Studio — Environment Diagnostics')) ?></h3>
  <table class="ts-table">
    <tr><th>Check</th><th>Result</th></tr>
    <tr><td>Unraid version</td><td><?= h($unraid) ?></td></tr>
    <tr><td>PHP version</td><td><?= h($php) ?></td></tr>
    <tr><td>DOM extension</td><td><?= $exts['dom'] ? '<span class="ts-ok">yes</span>' : '<span class="ts-bad">NO</span>' ?></td></tr>
    <tr><td>libxml version</td><td><?= h((string)$exts['libxml_version']) ?></td></tr>
    <tr><td>Zip extension (Phase 3)</td><td><?= $exts['zip'] ? '<span class="ts-ok">yes</span>' : '<span class="ts-warn">no</span>' ?></td></tr>
    <tr><td>JSON extension</td><td><?= $exts['json'] ? '<span class="ts-ok">yes</span>' : '<span class="ts-bad">NO</span>' ?></td></tr>
  </table>
</div>

<div class="ts-box">
  <h3><?= h(_('User Template Directory')) ?></h3>
  <table class="ts-table">
    <tr><th>Property</th><th>Value</th></tr>
    <tr><td>Path</td><td><?= h($dir['path']) ?></td></tr>
    <tr><td>Exists</td><td><?= $dir['exists'] ? '<span class="ts-ok">yes</span>' : '<span class="ts-warn">no (created on first use)</span>' ?></td></tr>
    <tr><td>Readable</td><td><?= $dir['readable'] ? '<span class="ts-ok">yes</span>' : '<span class="ts-bad">no</span>' ?></td></tr>
    <tr><td>Writable</td><td><?= $dir['writable'] ? '<span class="ts-ok">yes</span>' : '<span class="ts-bad">no</span>' ?></td></tr>
    <tr><td>Templates found</td><td><?= count($scanned) ?> (parsed ok: <?= $valid ?>)</td></tr>
  </table>
  <?php if (count($scanned) > 0): ?>
  <table class="ts-table" style="margin-top:8px">
    <tr><th>File</th><th>Parse</th><th>Root</th><th>Configs</th><th>Unknown nodes</th></tr>
    <?php foreach ($scanned as $r): ?>
    <tr>
      <td><?= h($r['file']) ?></td>
      <td><?= $r['parse'] === 'ok' ? '<span class="ts-ok">ok</span>' : '<span class="ts-bad">' . h($r['parse']) . '</span>' ?></td>
      <td><?= h($r['root'] ?? '') ?></td>
      <td><?= (int)$r['configs'] ?></td>
      <td><?= (int)$r['unknown_nodes'] ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<div class="ts-box">
  <h3><?= h(_('Phase 0 Status')) ?></h3>
  <ul>
    <li><?= h(_('This page performs read-only diagnostics only. No template files are created, modified or deleted.')) ?></li>
    <li><?= h(_('If the directory table above is green, Phase 0 directory verification has passed on this system.')) ?></li>
    <li><?= h(_('Next phase: template listing, backup and atomic write services behind CSRF-protected endpoints.')) ?></li>
  </ul>
</div>
