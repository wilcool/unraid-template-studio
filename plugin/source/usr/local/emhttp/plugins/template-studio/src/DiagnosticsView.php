<?php
/*
 * Unraid Template Studio — Phase 0 diagnostics view.
 *
 * Presentation only: computes the summary values and renders HTML. All
 * parsing and filesystem logic stays in Diagnostics.php so it can be tested
 * without producing output (AGENTS.md: keep UI separate from parsing).
 */

require_once __DIR__ . '/Diagnostics.php';

/* ---------- render ---------- */

$unraid  = ts_unraid_version();
$php     = ts_php_version();
$exts    = ts_dom_available();
$userRoot   = ts_root_info(TS_USER_DIR, true);
$systemRoot = ts_root_info(TS_SYSTEM_DIR, false);
$scanned = ts_scan_templates();
$userRows   = array_values(array_filter($scanned, fn($r) => $r['origin'] === 'user'));
$systemRows = array_values(array_filter($scanned, fn($r) => $r['origin'] === 'system'));
$valid   = count(array_filter($scanned, fn($r) => $r['parse'] === 'ok'));
$dupes   = count(array_intersect(
    array_column($userRows, 'file'),
    array_column($systemRows, 'file')
));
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
    <tr><td>DOM extension</td><td><?= $exts['dom'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-bad">NO</span>' ?></td></tr>
    <tr><td>libxml version</td><td><?= h((string)$exts['libxml_version']) ?></td></tr>
    <tr><td>Zip extension (Phase 3)</td><td><?= $exts['zip'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-warn">NO</span>' ?></td></tr>
    <tr><td>JSON extension</td><td><?= $exts['json'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-bad">NO</span>' ?></td></tr>
  </table>
</div>

<div class="ts-box">
  <h3><?= h(_('Managed Template Directory (read/write)')) ?></h3>
  <table class="ts-table">
    <tr><th>Property</th><th>Value</th></tr>
    <tr><td>Path</td><td><?= h($userRoot['path']) ?></td></tr>
    <tr><td>Exists</td><td><?= $userRoot['exists'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-warn">NO (created on first use)</span>' ?></td></tr>
    <tr><td>Readable</td><td><?= $userRoot['readable'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-bad">NO</span>' ?></td></tr>
    <tr><td>Writable</td><td><?= $userRoot['writable_fs'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-bad">NO</span>' ?></td></tr>
    <tr><td>Write allowed by policy</td><td><span class="ts-ok">YES</span></td></tr>
    <tr><td>Templates found</td><td><?= count($userRows) ?></td></tr>
  </table>
  <?php if (count($userRows) > 0): ?>
  <table class="ts-table" style="margin-top:8px">
    <tr><th>File</th><th>Parse</th><th>Root</th><th>Configs</th><th>Unknown nodes</th></tr>
    <?php foreach ($userRows as $r): ?>
    <tr>
      <td><?= h($r['file']) ?></td>
      <td><?= $r['parse'] === 'ok' ? '<span class="ts-ok">OK</span>' : '<span class="ts-bad">' . h(strtoupper($r['parse'])) . '</span>' ?></td>
      <td><?= h($r['root'] ?? '') ?></td>
      <td><?= (int)$r['configs'] ?></td>
      <td><?= (int)$r['unknown_nodes'] ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<div class="ts-box">
  <h3><?= h(_('System Template Directory (read-only)')) ?></h3>
  <table class="ts-table">
    <tr><th>Property</th><th>Value</th></tr>
    <tr><td>Path</td><td><?= h($systemRoot['path']) ?></td></tr>
    <tr><td>Exists</td><td><?= $systemRoot['exists'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-warn">NO (dockerMan templates not downloaded)</span>' ?></td></tr>
    <tr><td>Readable</td><td><?= $systemRoot['readable'] ? '<span class="ts-ok">YES</span>' : '<span class="ts-bad">NO</span>' ?></td></tr>
    <tr><td>Write allowed by policy</td><td><span class="ts-bad">no — never written</span></td></tr>
    <tr><td>Templates found</td><td><?= count($systemRows) ?></td></tr>
    <?php if ($dupes > 0): ?>
    <tr><td>Same filename in both roots</td><td><span class="ts-warn"><?= (int)$dupes ?> (user copy takes precedence)</span></td></tr>
    <?php endif; ?>
  </table>
  <?php if (count($systemRows) > 0): ?>
  <table class="ts-table" style="margin-top:8px">
    <tr><th>File</th><th>Parse</th><th>Root</th><th>Configs</th><th>Unknown nodes</th></tr>
    <?php foreach ($systemRows as $r): ?>
    <tr>
      <td><?= h($r['file']) ?></td>
      <td><?= $r['parse'] === 'ok' ? '<span class="ts-ok">OK</span>' : '<span class="ts-bad">' . h(strtoupper($r['parse'])) . '</span>' ?></td>
      <td><?= h($r['root'] ?? '') ?></td>
      <td><?= (int)$r['configs'] ?></td>
      <td><?= (int)$r['unknown_nodes'] ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<div class="ts-box">
  <h3><?= h(_('Summary')) ?></h3>
  <table class="ts-table">
    <tr><th>Metric</th><th>Value</th></tr>
    <tr><td>Total templates (both roots)</td><td><?= count($scanned) ?></td></tr>
    <tr><td>Parsed OK</td><td><?= $valid ?></td></tr>
    <tr><td>Not parsed OK (malformed / empty / oversized / unreadable)</td><td><?= count($scanned) - $valid ?></td></tr>
  </table>
</div>

<div class="ts-box">
  <h3><?= h(_('Phase 0 Status')) ?></h3>
  <ul>
    <li><?= h(_('This page performs read-only diagnostics only. No template files are created, modified or deleted.')) ?></li>
    <li><?= h(_('The system template directory is listed read-only; it is never written by this plugin.')) ?></li>
    <li><?= h(_('If both directory tables above are green, Phase 0 directory verification has passed on this system.')) ?></li>
    <li><?= h(_('Next phase: template listing, backup and atomic write services behind CSRF-protected endpoints.')) ?></li>
  </ul>
</div>
