<?php
declare(strict_types=1);
/*
 * Server-rendered UI for Phase 1 (list / source editor / diagnostics).
 *
 * Every value that came from a template file is escaped: template names and
 * descriptions are untrusted input (SECURITY.md §5). Actions are progressive
 * enhancement — the list and editor render without JavaScript, mutations need
 * it (and CSRF).
 *
 * render() is pure: it takes the query array and returns HTML, so XSS and
 * empty-state behaviour can be asserted in tests without a web server.
 */

namespace TemplateStudio\Ui;

use TemplateStudio\Api\Csrf;
use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateSerializer;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Factory;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\RecoveryIndex;

final class PageView
{
    public static function render(
        array $get,
        ?string $csrf,
        ?TemplateCatalog $catalog = null,
        ?BackupManager $backup = null,
        ?AuditLog $log = null
    ): string {
        $catalog ??= Factory::catalog();
        $backup  ??= Factory::backup();
        $log     ??= Factory::log();

        $view = (string)($get['view'] ?? 'list');

        try {
            $body = match ($view) {
                'edit'        => self::editView($get, $catalog, $backup, $csrf),
                'new'         => self::newView($csrf),
                'diagnostics' => self::diagnosticsView(),
                default       => self::listView($get, $catalog, $backup, $csrf, $log),
            };
        } catch (TemplateStudioException $e) {
            $body = self::errorPanel($e->errorCode, $e->getMessage());
        } catch (\Throwable $e) {
            $body = self::errorPanel('INTERNAL_ERROR', 'The page could not be rendered.');
        }

        return self::shell($body, $csrf, $view);
    }

    /** Minimal template that passes the compatibility profile. */
    public const STARTER_XML = "<?xml version=\"1.0\"?>\n"
        . "<Container version=\"2\">\n"
        . "  <Name>my-container</Name>\n"
        . "  <Repository>example/image:latest</Repository>\n"
        . "  <Network>bridge</Network>\n"
        . "  <Privileged>false</Privileged>\n"
        . "  <Overview></Overview>\n"
        . "  <Category></Category>\n"
        . "  <WebUI></WebUI>\n"
        . "  <Config Name=\"Appdata\" Target=\"/config\" Default=\"/mnt/user/appdata/my-container\" Mode=\"rw\" Description=\"Application data\" Type=\"Path\" Display=\"always\" Required=\"true\" Mask=\"false\"/>\n"
        . "</Container>\n";

    /* ---------- views ---------- */

    private static function listView(array $get, TemplateCatalog $catalog, BackupManager $backup, ?string $csrf, AuditLog $log): string
    {
        $search = trim((string)($get['search'] ?? ''));
        $rows   = $catalog->list($search !== '' ? $search : null);

        $counts = ['user' => 0, 'system' => 0, 'invalid' => 0, 'shadowed' => 0];
        foreach ($rows as $row) {
            $counts[$row['origin'] === 'user' ? 'user' : 'system']++;
            if ($row['validationStatus'] !== 'ok') {
                $counts['invalid']++;
            }
            if ($row['shadowed']) {
                $counts['shadowed']++;
            }
        }

        $html  = '<section class="ts-section">';
        $html .= '<div class="ts-cards">';
        foreach ([
            ['Templates', (string)count($rows)],
            ['User (editable)', (string)$counts['user']],
            ['System (read-only)', (string)$counts['system']],
            ['Needs attention', (string)$counts['invalid']],
        ] as [$label, $value]) {
            $html .= '<div class="ts-card"><div class="ts-card-value">' . self::esc($value)
                . '</div><div class="ts-card-label">' . self::esc($label) . '</div></div>';
        }
        $html .= '</div>';

        $html .= '<form class="ts-toolbar" method="get" action="">'
            . '<input type="hidden" name="view" value="list">'
            . '<input class="ts-input" type="search" name="search" value="' . self::esc($search) . '" placeholder="Search name, filename, repository, category" aria-label="Search templates">'
            . '<button class="ts-btn" type="submit">Search</button>'
            . ($search !== '' ? '<a class="ts-link" href="?view=list">Clear</a>' : '')
            . ($csrf !== null ? '<a class="ts-btn" href="?view=new">New template</a>' : '')
            . '</form>';

        if ($counts['shadowed'] > 0) {
            $html .= '<p class="ts-note">' . self::esc((string)$counts['shadowed'])
                . ' system template(s) share a filename with a user template and are shadowed by it.</p>';
        }

        if ($rows === []) {
            $html .= '<div class="ts-empty"><p>No templates found.</p>'
                . '<p class="ts-muted">Unraid stores user templates in <code>/boot/config/plugins/dockerMan/templates-user/</code>. '
                . 'Create one in Docker → Add Container, then reload this page.</p></div>';
        } else {
            $html .= '<table class="ts-table"><thead><tr>'
                . '<th>Template</th><th>Origin</th><th>Repository</th><th>Configs</th>'
                . '<th>Status</th><th>Modified</th><th class="ts-actions-col">Actions</th>'
                . '</tr></thead><tbody>';

            foreach ($rows as $row) {
                $html .= self::listRow($row, $csrf);
            }
            $html .= '</tbody></table>';
        }

        $html .= self::recoveryPanel($backup, $catalog, $csrf);
        $html .= self::activityPanel($log);

        $html .= '</section>';
        return $html;
    }

    /**
     * Recent operations from the audit log. The log never stores Config
     * values, and only a fixed set of context keys is rendered, so this panel
     * cannot leak a template's contents (SECURITY.md §7).
     */
    /**
     * Deleted templates whose backups are still on flash (AGENTS.md rule 8).
     * Rendered only when there is something to recover.
     */
    private static function recoveryPanel(BackupManager $backup, TemplateCatalog $catalog, ?string $csrf): string
    {
        $rows = (new RecoveryIndex($catalog, $backup))->rows();
        if ($rows === []) {
            return '';
        }

        $disabled = $csrf === null ? ' disabled title="No CSRF token available"' : '';
        $html = '<h3 class="ts-subtitle">Deleted templates · restorable from backup</h3>'
            . '<table class="ts-table ts-recovery"><thead><tr>'
            . '<th>Template</th><th>Versions</th><th>Newest backup</th><th>Size</th><th class="ts-actions-col">Actions</th>'
            . '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $filename = $row['filename'];
            $label    = $filename ?? $row['id'];
            $actions  = $row['recoverable']
                ? '<button class="ts-btn" type="button" data-action="restore"'
                    . ' data-id="' . self::esc($row['id']) . '"'
                    . ' data-backup="' . self::esc($row['backup']) . '"'
                    . ' data-recovered="1"'
                    . ' data-name="' . self::esc($label) . '"' . $disabled . '>Restore</button>'
                : '<span class="ts-muted">filename not recorded</span>';
            $html .= '<tr>'
                . '<td><div class="ts-name ts-mono">' . self::esc($label) . '</div>'
                . '<div class="ts-muted">' . self::esc($row['origin']) . '</div></td>'
                . '<td>' . (int)$row['versions'] . '</td>'
                . '<td class="ts-mono ts-wrap">' . self::esc($row['backup']) . '</td>'
                . '<td class="ts-nowrap">' . self::esc(self::bytes((int)$row['size'])) . '</td>'
                . '<td class="ts-actions-col">' . $actions . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table>'
            . '<p class="ts-note">A delete only removes the file from templates-user; its backups stay on flash, so these can be put back.</p>';
    }

    private static function activityPanel(AuditLog $log): string
    {
        $entries = $log->tail(10);
        if ($entries === []) {
            return '';
        }

        $html = '<h3 class="ts-subtitle">Recent activity</h3>'
            . '<table class="ts-table ts-activity"><thead><tr>'
            . '<th>Time (UTC)</th><th>Action</th><th>Template</th><th>Details</th>'
            . '</tr></thead><tbody>';
        foreach ($entries as $entry) {
            $details = [];
            foreach (['origin', 'profile', 'backup'] as $key) {
                if (isset($entry[$key]) && is_string($entry[$key]) && $entry[$key] !== '') {
                    $details[] = $key . ': ' . $entry[$key];
                }
            }
            $html .= '<tr>'
                . '<td class="ts-nowrap">' . self::esc(self::formatIso((string)($entry['ts'] ?? ''))) . '</td>'
                . '<td><span class="ts-badge">' . self::esc((string)($entry['action'] ?? 'unknown')) . '</span></td>'
                . '<td class="ts-mono ts-wrap">' . self::esc((string)($entry['filename'] ?? $entry['from_filename'] ?? '')) . '</td>'
                . '<td class="ts-muted ts-wrap">' . self::esc(implode(' · ', $details)) . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table>';
    }

    private static function listRow(array $row, ?string $csrf): string
    {
        $id       = (string)$row['id'];
        $filename = (string)$row['filename'];
        $name     = (string)$row['name'];
        $writable = (bool)$row['writable'];
        $status   = (string)$row['validationStatus'];

        $title = $writable
            ? '<a class="ts-link" href="' . self::esc(self::url(['view' => 'edit', 'id' => $id])) . '">' . self::esc($name) . '</a>'
            : self::esc($name);

        $badgeSystem = $row['shadowed']
            ? '<span class="ts-badge ts-badge-warn" title="A user template with this filename takes precedence">shadowed</span>'
            : '';
        $badgeSource = $row['sourceOnly'] ? '<span class="ts-badge ts-badge-warn">source-only</span>' : '';
        $badgeWarn   = (int)$row['warningCount'] > 0
            ? '<span class="ts-badge" title="' . (int)$row['warningCount'] . ' parser warning(s)">' . (int)$row['warningCount'] . ' warn</span>'
            : '';

        $actions  = '';
        $disabled = $csrf === null ? ' disabled title="No CSRF token available"' : '';
        if ($writable) {
            $actions .= '<a class="ts-btn" href="' . self::esc(self::url(['view' => 'edit', 'id' => $id])) . '">Edit</a>';
        }
        $actions .= '<button class="ts-btn" type="button" data-action="duplicate" data-id="' . self::esc($id) . '"' . $disabled . '>Duplicate</button>';
        $actions .= '<a class="ts-btn" href="' . self::esc(self::url(['format' => 'json', 'action' => 'export', 'id' => $id])) . '">Download</a>';
        if ($writable) {
            $actions .= '<button class="ts-btn ts-btn-danger" type="button" data-action="delete"'
                . ' data-id="' . self::esc($id) . '"'
                . ' data-revision="' . self::esc((string)$row['revision']) . '"'
                . ' data-name="' . self::esc($name) . '"' . $disabled . '>Delete</button>';
        }

        return '<tr>'
            . '<td><div class="ts-name">' . $title . '</div>'
            . '<div class="ts-muted ts-mono">' . self::esc($filename) . '</div>'
            . ($badgeSystem . $badgeSource) . '</td>'
            . '<td><span class="ts-badge ' . ($writable ? 'ts-badge-user' : '') . '">' . self::esc($row['origin']) . '</span></td>'
            . '<td class="ts-mono ts-wrap">' . self::esc((string)$row['repository']) . '</td>'
            . '<td>' . (int)$row['configCount'] . '</td>'
            . '<td><span class="ts-status ts-status-' . self::esc(self::statusClass($status)) . '">' . self::esc($status) . '</span>' . $badgeWarn . '</td>'
            . '<td class="ts-nowrap">' . self::esc(self::formatIso((string)$row['modifiedAt'])) . '</td>'
            . '<td class="ts-actions-col">' . $actions . '</td>'
            . '</tr>';
    }

    private static function editView(array $get, TemplateCatalog $catalog, BackupManager $backup, ?string $csrf): string
    {
        $id = trim((string)($get['id'] ?? ''));
        if ($id === '') {
            return self::errorPanel('INVALID_REQUEST', 'No template was selected.');
        }

        $entry = $catalog->get($id);
        $opened = $catalog->open($id);
        $doc    = $opened['document'];
        $raw    = $opened['raw'];
        $parseError = $opened['error'];

        // A malformed file is shown as raw source so it can be repaired. The
        // DOM model and summary are omitted: there is nothing trustworthy to
        // summarise, and pretending otherwise would hide the problem.
        $xml = $doc !== null ? TemplateSerializer::toXml($doc) : (string)$raw['bytes'];
        $validation = $doc !== null
            ? Factory::validator()->validate($doc, TemplateValidator::PROFILE_COMPATIBILITY)
            : [
                'valid'    => false,
                'profile'  => TemplateValidator::PROFILE_COMPATIBILITY,
                'errors'   => [[
                    'code'    => 'malformed-xml',
                    'message' => $parseError !== null ? $parseError->getMessage() : 'The file could not be parsed.',
                    'field'   => 'xml',
                ]],
                'warnings' => [],
                'policy'   => '',
            ];

        $writable = (bool)$entry['writable'];
        $backups  = $backup->list($id);
        $disabled = $csrf === null || !$writable ? ' disabled' : '';
        $readonly = $writable ? '' : ' readonly';

        $html  = '<section class="ts-section">';
        $html .= '<p><a class="ts-link" href="?view=list">&larr; All templates</a></p>';
        $html .= '<h2 class="ts-title">' . self::esc((string)$entry['name']) . ' '
            . '<span class="ts-badge ' . ($writable ? 'ts-badge-user' : '') . '">' . self::esc((string)$entry['origin']) . '</span>'
            . ($doc !== null && $doc->isSourceOnly() ? ' <span class="ts-badge ts-badge-warn">source-only</span>' : '')
            . ($doc === null ? ' <span class="ts-badge ts-badge-warn">invalid XML</span>' : '')
            . '</h2>';
        $html .= '<p class="ts-muted ts-mono">' . self::esc((string)$entry['filename'])
            . ' &middot; revision ' . self::esc(substr((string)$entry['revision'], 0, 12)) . '&hellip;'
            . ' &middot; ' . (int)$entry['configCount'] . ' Config entries</p>';

        if (!$writable) {
            $html .= '<p class="ts-note">This is a system template. It is shown read-only; use '
                . '<strong>Duplicate</strong> to create an editable copy in user templates.</p>';
        }
        if ($csrf === null) {
            $html .= '<p class="ts-note ts-note-warn">No CSRF token was found, so modifying actions are disabled on this page.</p>';
        }

        if ($doc === null) {
            $html .= '<p class="ts-note ts-note-warn">This file is not well-formed XML. It is shown as raw source '
                . 'so you can repair it; saving is blocked until it parses and validates again.</p>';
        }

        if ($doc !== null) {
            $html .= self::summaryTable($entry, $doc);
        }

        if ($validation['errors'] !== [] || $validation['warnings'] !== []) {
            $html .= self::issueList($validation['errors'], $validation['warnings']);
        }

        $html .= '<form id="ts-editor" class="ts-editor" method="post" action="" data-readonly="' . ($writable ? '0' : '1') . '">'
            . '<input type="hidden" name="id" value="' . self::esc($id) . '">'
            . '<input type="hidden" name="revision" value="' . self::esc((string)$entry['revision']) . '">'
            . '<label class="ts-label" for="ts-xml">Source XML</label>'
            . '<p class="ts-muted">Editing the source keeps unknown elements, comments and namespaces. Changes are validated and backed up before saving.</p>'
            . '<textarea id="ts-xml" name="xml" class="ts-textarea ts-mono" spellcheck="false" rows="' . self::rowsFor($xml) . '"' . $readonly . '>'
            . self::esc($xml) . '</textarea>'
            . '</form>';

        $html .= '<div class="ts-actions">';
        if ($writable) {
            $html .= '<button class="ts-btn ts-btn-primary" type="button" data-action="save"' . $disabled . '>Save</button>';
        }
        $html .= '<button class="ts-btn" type="button" data-action="validate"' . ($csrf === null ? ' disabled' : '') . '>Validate</button>';
        $html .= '<button class="ts-btn" type="button" data-action="duplicate" data-id="' . self::esc($id) . '"' . ($csrf === null ? ' disabled' : '') . '>Duplicate</button>';
        $html .= '<a class="ts-btn" href="' . self::esc(self::url(['format' => 'json', 'action' => 'export', 'id' => $id])) . '">Download</a>';
        $html .= '</div>';
        $html .= '<div id="ts-validation" class="ts-validation" aria-live="polite"></div>';

        $html .= '<h3 class="ts-subtitle">Backups</h3>';
        if ($backups === []) {
            $html .= '<p class="ts-muted">No backups yet. A backup is created automatically before every save, delete and restore.</p>';
        } else {
            $html .= '<table class="ts-table"><thead><tr><th>Backup</th><th>Size</th><th>Created (UTC)</th><th class="ts-actions-col">Actions</th></tr></thead><tbody>';
            foreach ($backups as $item) {
                $html .= '<tr><td class="ts-mono">' . self::esc((string)$item['name']) . '</td>'
                    . '<td>' . self::esc(self::bytes((int)$item['size'])) . '</td>'
                    . '<td class="ts-nowrap">' . self::esc(gmdate('Y-m-d H:i', (int)$item['mtime'])) . '</td>'
                    . '<td class="ts-actions-col"><button class="ts-btn" type="button" data-action="restore"'
                    . ' data-id="' . self::esc($id) . '"'
                    . ' data-backup="' . self::esc((string)$item['name']) . '"' . $disabled . '>Restore</button></td></tr>';
            }
            $html .= '</tbody></table>';
        }

        $html .= '</section>';
        return $html;
    }

    private static function summaryTable(array $entry, $doc): string
    {
        $container = $doc->container();
        $rows = [
            'Repository'  => (string)$container['repository'],
            'Network'     => (string)$container['network'],
            'Categories'  => (string)$container['category'],
            'WebUI'       => (string)$container['webui'],
            'Privileged'  => $container['privileged'] === null ? '' : ($container['privileged'] ? 'yes' : 'no'),
            'Configs'     => (string)$doc->configCount(),
            'Unknown XML' => implode(', ', $doc->unknownElements()),
        ];

        $html = '<table class="ts-table ts-summary"><tbody>';
        foreach ($rows as $label => $value) {
            if ($value === '') {
                continue;
            }
            $html .= '<tr><th scope="row">' . self::esc($label) . '</th><td class="ts-wrap">' . self::esc($value) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    private static function issueList(array $errors, array $warnings): string
    {
        $html = '<div class="ts-issues">';
        if ($errors !== []) {
            $html .= '<p class="ts-issues-title ts-status-bad">Validation errors (save is blocked)</p><ul>';
            foreach ($errors as $error) {
                $html .= '<li><code>' . self::esc((string)($error['code'] ?? '')) . '</code> '
                    . self::esc((string)($error['message'] ?? '')) . '</li>';
            }
            $html .= '</ul>';
        }
        if ($warnings !== []) {
            $html .= '<p class="ts-issues-title">Warnings</p><ul>';
            foreach (array_slice($warnings, 0, 20) as $warning) {
                $html .= '<li><code>' . self::esc((string)($warning['code'] ?? '')) . '</code> '
                    . self::esc((string)($warning['message'] ?? '')) . '</li>';
            }
            $html .= '</ul>';
        }
        $html .= '</div>';
        return $html;
    }

    private static function newView(?string $csrf): string
    {
        $disabled = $csrf === null ? ' disabled' : '';

        $html  = '<section class="ts-section">';
        $html .= '<p><a class="ts-link" href="?view=list">&larr; All templates</a></p>';
        $html .= '<h2 class="ts-title">New template</h2>';
        $html .= '<p class="ts-muted">The file is written to the user template directory. Unraid\'s '
            . 'Add Container picker reads it after a refresh; nothing is started automatically.</p>';
        if ($csrf === null) {
            $html .= '<p class="ts-note ts-note-warn">No CSRF token was found, so creating is disabled on this page.</p>';
        }

        $html .= '<form id="ts-new" class="ts-editor" method="post" action="">'
            . '<label class="ts-label" for="ts-import">Import an existing .xml (optional)</label>'
            . '<input id="ts-import" class="ts-file" type="file" accept=".xml,application/xml,text/xml">'
            . '<p class="ts-muted">The file is read in your browser and placed below; nothing is written until you press Create. '
            . 'It is validated on the server first.</p>'
            . '<label class="ts-label" for="ts-filename">Filename</label>'
            . '<input id="ts-filename" class="ts-input" type="text" name="filename" value="my-container.xml" maxlength="68" '
            . 'pattern="[A-Za-z0-9][A-Za-z0-9._ -]*\.xml" required>'
            . '<p class="ts-muted">One file name ending in .xml. Use my-&lt;something&gt;.xml to match '
            . 'Unraid\'s convention for user templates.</p>'
            . '<label class="ts-label" for="ts-new-xml">Source XML</label>'
            . '<textarea id="ts-new-xml" name="xml" class="ts-textarea ts-mono" spellcheck="false" rows="' . self::rowsFor(self::STARTER_XML) . '">'
            . self::esc(self::STARTER_XML) . '</textarea>'
            . '</form>';
        $html .= '<div class="ts-actions">'
            . '<button class="ts-btn ts-btn-primary" type="button" data-action="create"' . $disabled . '>Create</button>'
            . '<a class="ts-btn" href="?view=list">Cancel</a>'
            . '</div>';
        $html .= '</section>';
        return $html;
    }

    private static function diagnosticsView(): string
    {
        // Re-rendered per view request. The view only outputs HTML; its helper
        // h() and the diagnostics functions come from Diagnostics.php, which is
        // required_once, so re-including this file is safe.
        ob_start();
        require __DIR__ . '/../DiagnosticsView.php';
        $html = (string)ob_get_clean();
        return '<section class="ts-section"><p><a class="ts-link" href="?view=list">&larr; Back to templates</a></p>'
            . $html . '</section>';
    }

    /* ---------- shell ---------- */

    private static function shell(string $body, ?string $csrf, string $view): string
    {
        $html  = '<div id="ts-app" class="ts" data-csrf="' . self::esc($csrf ?? '') . '">';
        $html .= '<header class="ts-head">';
        $html .= '<h1 class="ts-h1">Template Studio</h1>';
        $html .= '<nav class="ts-nav">'
            . '<a href="?view=list" class="' . ($view === 'list' || $view === 'edit' || $view === 'new' ? 'is-active' : '') . '">Templates</a>'
            . '<a href="?view=diagnostics" class="' . ($view === 'diagnostics' ? 'is-active' : '') . '">Diagnostics</a>'
            . '</nav>';
        $html .= '</header>';
        $html .= '<div id="ts-flash" class="ts-flash" role="status" aria-live="polite"></div>';
        $html .= '<noscript><p class="ts-note ts-note-warn">JavaScript is disabled. The list and XML source are visible, but saving, duplicating and deleting require JavaScript.</p></noscript>';
        $html .= $body;
        $html .= '</div>';

        // Assets are inlined on purpose: whether the WebGUI executes or serves
        // files from the plugin directory is an on-device assumption we cannot
        // verify yet (PHASE0_REPORT §8). Inlining keeps the UI working either
        // way; the files under assets/ remain the editable source of truth.
        $css = @file_get_contents(__DIR__ . '/../../assets/css/app.css');
        $js  = @file_get_contents(__DIR__ . '/../../assets/js/app.js');
        if (is_string($css) && $css !== '') {
            $html .= '<style>' . $css . '</style>';
        }
        if (is_string($js) && $js !== '') {
            $html .= '<script>' . $js . '</script>';
        }
        return $html;
    }

    private static function errorPanel(string $code, string $message): string
    {
        return '<section class="ts-section"><div class="ts-error"><p class="ts-error-title">'
            . self::esc($message) . '</p><p class="ts-muted">Error code: <code>' . self::esc($code) . '</code></p>'
            . '<p><a class="ts-link" href="?view=list">&larr; All templates</a></p></div></section>';
    }

    /* ---------- helpers ---------- */

    private static function esc(?string $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function url(array $params): string
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
        }
        return '?' . implode('&', $pairs);
    }

    private static function statusClass(string $status): string
    {
        return match ($status) {
            'ok'                 => 'ok',
            'invalid', 'empty'   => 'bad',
            default              => 'warn',
        };
    }

    private static function formatIso(string $iso): string
    {
        if ($iso === '') {
            return '';
        }
        return str_replace('T', ' ', substr($iso, 0, 16)) . ' UTC';
    }

    private static function bytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        return round($bytes / 1024, 1) . ' KB';
    }

    /** Textarea sizing follows the document instead of a fixed tall box. */
    private static function rowsFor(string $xml): int
    {
        return max(12, min(32, substr_count($xml, "\n") + 1));
    }
}
