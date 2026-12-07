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
use TemplateStudio\Config;
use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateDocument;
use TemplateStudio\Domain\TemplateSerializer;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Factory;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\PluginDataPurger;
use TemplateStudio\Service\RecoveryIndex;
use TemplateStudio\Service\SettingsStore;
use TemplateStudio\Service\TemplateEditor;

final class PageView
{
    public static function render(
        array $get,
        ?string $csrf,
        ?TemplateCatalog $catalog = null,
        ?BackupManager $backup = null,
        ?AuditLog $log = null,
        ?\TemplateStudio\Fs\FilesystemAdapter $fs = null
    ): string {
        $catalog ??= Factory::catalog();
        $backup  ??= Factory::backup();
        $log     ??= Factory::log();
        // Settings live behind the filesystem adapter, so it is injected like
        // the other services: reading the global Factory here would make the
        // settings panels — and the starter XML they feed — untestable.
        $fs      ??= Factory::filesystem();

        $view = (string)($get['view'] ?? 'list');

        try {
            $body = match ($view) {
                'edit'        => self::editView($get, $catalog, $backup, $csrf),
                'new'         => self::newView($get, $csrf, $fs, $catalog),
                'settings'    => self::settingsView($get, $catalog, $backup, $csrf, $log, $fs),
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

    /**
     * The starter XML with the configured appdata prefix (FR-017).
     *
     * Only the Default attribute of the first Path entry is rewritten: the
     * prefix comes from local settings, is validated as `/mnt/...` there, and
     * is placed as text — a wrong prefix produces a wrong default, never a
     * filesystem access.
     */
    private static function starterXml(string $appdataPrefix): string
    {
        $prefix = trim($appdataPrefix);
        if ($prefix === '' || !str_starts_with($prefix, '/mnt/')) {
            return self::STARTER_XML;
        }
        return str_replace(
            'Default="/mnt/user/appdata/my-container"',
            'Default="' . self::esc($prefix) . '/my-container"',
            self::STARTER_XML
        );
    }

    /* ---------- views ---------- */

    private static function listView(array $get, TemplateCatalog $catalog, BackupManager $backup, ?string $csrf, AuditLog $log): string
    {
        $search = trim((string)($get['search'] ?? ''));
        $status = (string)($get['status'] ?? '');
        $origin = (string)($get['origin'] ?? '');
        if (!in_array($status, TemplateCatalog::FILTER_STATUSES, true)) {
            $status = '';
        }
        if (!in_array($origin, [Config::ORIGIN_USER, Config::ORIGIN_SYSTEM], true)) {
            $origin = '';
        }
        $filters = ['status' => $status, 'origin' => $origin];

        // Sorting is a property of the view, not of the catalog: the API keeps
        // its stable user-then-filename order so an id cannot appear to move
        // between two calls, and the list decides what a reader sees first.
        // Newest change first is the default because that is the answer to
        // "what did I just do".
        $sort = (string)($get['sort'] ?? 'modified');
        if (!in_array($sort, self::SORTS, true)) {
            $sort = 'modified';
        }
        $dir = strtolower((string)($get['dir'] ?? ''));
        if (!in_array($dir, ['asc', 'desc'], true)) {
            $dir = $sort === 'modified' ? 'desc' : 'asc';
        }

        // Counts describe the whole catalog, never the filtered view: a card
        // that says "3 user templates" must not change to "1" just because a
        // search is active, or the numbers stop meaning anything.
        $all    = $catalog->all();
        $rows   = self::sortRows($catalog->list($search !== '' ? $search : null, $filters), $sort, $dir);
        $filtered = $search !== '' || $status !== '' || $origin !== '';

        $counts = ['user' => 0, 'system' => 0, 'invalid' => 0, 'shadowed' => 0];
        foreach ($all as $row) {
            $counts[$row['origin'] === 'user' ? 'user' : 'system']++;
            if ($row['validationStatus'] !== 'ok') {
                $counts['invalid']++;
            }
            if ($row['shadowed']) {
                $counts['shadowed']++;
            }
        }

        $html  = '<section class="ts-section">';
        $html .= self::noticeBanner($get);
        $html .= '<div class="ts-cards">';
        // The first three cards are filters as well as counts: what the
        // dashboard reports should be one click away from the list it counts.
        foreach ([
            ['Templates', (string)count($all), ['view' => 'list'], ''],
            ['User (editable)', (string)$counts['user'], ['view' => 'list', 'origin' => Config::ORIGIN_USER], 'origin'],
            ['System (read-only)', (string)$counts['system'], ['view' => 'list', 'origin' => Config::ORIGIN_SYSTEM], 'origin'],
            ['Needs attention', (string)$counts['invalid'], ['view' => 'list', 'status' => 'attention'], 'status'],
        ] as [$label, $value, $href, $key]) {
            // Active means "this card's own filter value is the one in force",
            // not "some filter of this kind is set" — otherwise picking User
            // lit up System too, and the pair looked like one wide selection.
            $wanted  = (string)($href[$key] ?? '');
            $current = $key === 'origin' ? $origin : ($key === 'status' ? $status : '');
            $isActive = $key !== '' && $wanted !== '' && $current === $wanted;
            $html .= '<a class="ts-card ts-card-link' . ($isActive ? ' is-active' : '') . '" href="' . self::esc(self::url($href)) . '">'
                . '<span class="ts-card-value">' . self::esc($value) . '</span>'
                . '<span class="ts-card-label">' . self::esc($label) . '</span></a>';
        }
        $html .= '</div>';

        $html .= '<form class="ts-toolbar" method="get" action="">'
            . '<input type="hidden" name="view" value="list">'
            // The current order travels with the search form, so pressing
            // Search does not silently drop the sort the user just picked.
            . '<input type="hidden" name="sort" value="' . self::esc($sort) . '">'
            . '<input type="hidden" name="dir" value="' . self::esc($dir) . '">'
            . '<input class="ts-input ts-search" type="search" name="search" value="' . self::esc($search) . '" placeholder="Search name, filename, repository, category" aria-label="Search templates">'
            . '<label class="ts-filter-label" for="ts-filter-status">Status</label>'
            . '<select class="ts-input ts-filter ts-filter-status" id="ts-filter-status" name="status" aria-label="Filter by validation status">'
            . '<option value=""' . ($status === '' ? ' selected' : '') . '>Any status</option>';
        foreach ([
            'ok'        => 'OK',
            'attention' => 'Needs attention (any problem)',
            'warning'   => 'Has warnings',
            'invalid'   => 'Invalid XML',
            'empty'     => 'Empty file',
            'too-large' => 'Too large',
            'unreadable' => 'Unreadable',
        ] as $value => $label) {
            $html .= '<option value="' . $value . '"' . ($status === $value ? ' selected' : '') . '>' . self::esc($label) . '</option>';
        }
        $html .= '</select>'
            . '<label class="ts-filter-label" for="ts-filter-origin">Origin</label>'
            . '<select class="ts-input ts-filter ts-filter-origin" id="ts-filter-origin" name="origin" aria-label="Filter by origin">'
            . '<option value=""' . ($origin === '' ? ' selected' : '') . '>Any origin</option>'
            . '<option value="user"' . ($origin === 'user' ? ' selected' : '') . '>User</option>'
            . '<option value="system"' . ($origin === 'system' ? ' selected' : '') . '>System</option>'
            . '</select>'
            . '<button class="ts-btn" type="submit">Search</button>'
            . ($filtered ? '<a class="ts-link ts-toolbar-clear" href="' . self::url(['view' => 'list', 'sort' => $sort, 'dir' => $dir]) . '">Clear</a>' : '')
            . '<span class="ts-toolbar-spacer"></span>'
            . ($csrf !== null ? '<a class="ts-btn ts-btn-new" href="' . self::url(['view' => 'new']) . '">New</a>' : '')
            . '</form>';

        // Paginated before the note is written, because "Showing 46 of 46" on a
        // page that holds 20 rows contradicts the pager right below it. The
        // matched total is still reported - it is what the filter matched.
        [$pageRows, $pager] = self::paginate($rows, $get, Config::PAGE_SIZE);
        $shownFrom = $pageRows === [] ? 0 : ($pager['page'] - 1) * Config::PAGE_SIZE + 1;
        $shownTo   = $pageRows === [] ? 0 : $shownFrom + count($pageRows) - 1;

        if ($filtered) {
            $criteria = [];
            if ($search !== '') {
                $criteria[] = 'search "' . $search . '"';
            }
            if ($status !== '') {
                $criteria[] = 'status ' . $status;
            }
            if ($origin !== '') {
                $criteria[] = 'origin ' . $origin;
            }
            $html .= '<p class="ts-note">'
                . (count($rows) > Config::PAGE_SIZE
                    ? 'Showing ' . $shownFrom . '–' . $shownTo . ' of ' . count($rows) . ' matching template(s)'
                    : 'Showing ' . count($rows) . ' of ' . count($all) . ' template(s)')
                . ' — ' . self::esc(implode(', ', $criteria)) . '.</p>';
        }

        if ($counts['shadowed'] > 0) {
            $html .= '<p class="ts-note">' . self::esc((string)$counts['shadowed'])
                . ' system template(s) share a filename with a user template and are shadowed by it.</p>';
        }

        // Only validated values travel into the sort links: the search term is a
        // free string but is escaped on the way out, the two filters are
        // already known to be in their enums.
        $keep = [];
        if ($search !== '') { $keep['search'] = $search; }
        if ($status !== '') { $keep['status'] = $status; }
        if ($origin !== '') { $keep['origin'] = $origin; }

        if ($rows === []) {
            // A filter that matches nothing is not an empty installation: the
            // "create one in Docker" advice is wrong there, and following it
            // cannot produce the missing row.
            $html .= $filtered
                ? '<div class="ts-empty"><p>No templates match this filter.</p>'
                    . '<p class="ts-muted">Clear the search or the Status/Origin filters to see all '
                    . count($all) . ' template(s).</p></div>'
                : '<div class="ts-empty"><p>No templates found.</p>'
                    . '<p class="ts-muted">Unraid stores user templates in <code>/boot/config/plugins/dockerMan/templates-user/</code>. '
                    . 'Create one in Docker → Add Container, then reload this page.</p></div>';
        } else {
            $hasWritableRows = $csrf !== null && count(array_filter(
                $pageRows,
                static fn(array $row): bool => (bool)$row['writable']
            )) > 0;
            if ($hasWritableRows) {
                $html .= '<div class="ts-batch-toolbar" data-batch-toolbar>'
                    . '<label class="ts-batch-select-all"><input type="checkbox" data-batch-select-all> Select all on this page</label>'
                    . '<span class="ts-muted" data-batch-selected-count>0 selected</span>'
                    . '<label class="ts-batch-category-label" for="ts-batch-categories">Category labels</label>'
                    . '<input id="ts-batch-categories" class="ts-input ts-batch-category-input" type="text" data-batch-categories'
                    . ' placeholder="Tools: MediaApp:Video" aria-label="Space-separated Category paths">'
                    . '<button class="ts-btn" type="button" data-action="batch-category-add">Add labels</button>'
                    . '<button class="ts-btn" type="button" data-action="batch-category-replace">Replace labels</button>'
                    // Export sits with the other batch actions because it acts on
                    // the same selection. The archive holds the selected .xml
                    // files and nothing else — no manifest, no README, no images.
                    . '<button class="ts-btn" type="button" data-action="batch-export">Export ZIP</button>'
                    . '<button class="ts-btn ts-btn-danger" type="button" data-action="batch-delete">Delete selected</button>'
                    . '</div><div class="ts-batch-results" data-batch-results aria-live="polite"></div>';
            }
            $html .= '<div class="ts-table-scroll"><table class="ts-table ts-table-list"><thead><tr>'
                . '<th class="ts-select-col"><input type="checkbox" data-batch-select-all aria-label="Select all editable templates on this page"'
                . ($hasWritableRows ? '' : ' disabled') . '></th>'
                // Only the two columns that answer a real question are sortable
                // ("which is this" and "what changed last"); sorting by
                // Repository or Status would put a badge above a name, which
                // reads as a shuffled list rather than an ordered one.
                . '<th class="ts-col-template">' . self::sortHeader('name', 'Template', $sort, $dir, $keep) . '</th>'
                . '<th class="ts-col-origin">Origin</th><th class="ts-col-repository">Repository</th>'
                . '<th class="ts-col-category">Category</th>'
                . '<th class="ts-col-status">Status</th>'
                . '<th class="ts-col-modified">' . self::sortHeader('modified', 'Modified', $sort, $dir, $keep) . '</th>'
                . '<th class="ts-actions-col">Actions</th>'
                . '</tr></thead><tbody>';

            foreach ($pageRows as $row) {
                $html .= self::listRow($row, $csrf);
            }
            $html .= '</tbody></table></div>';
            $html .= self::pagerHtml($pager);
        }

        $html .= self::recoveryPanel($backup, $catalog, $csrf, $get);
        $html .= self::activityPanel($log, $get);

        $html .= '</section>';
        return $html;
    }

    /**
     * Recent operations from the audit log. The log never stores Config
     * values, and only a fixed set of context keys is rendered, so this panel
     * cannot leak a template's contents (SECURITY.md §7).
     */
    /**
     * Sort keys the list accepts, and the direction each one starts in.
     *
     * `modified` starts descending (newest first) and `name` ascending,
     * because those are the two orders a reader actually wants: "what changed"
     * and "where is that template". Clicking the active column flips it; the
     * key is compared against this list, never passed through to a comparator.
     */
    public const SORTS = ['name', 'modified'];
    private const SORT_DEFAULT_DIR = ['name' => 'asc', 'modified' => 'desc'];
    private const SORT_LABEL = ['name' => 'Template', 'modified' => 'Modified'];

    /**
     * Order the rows for display.
     *
     * The catalog's own order (user first, then filename) is the tiebreaker for
     * every sort, so two rows with the same mtime — a batch import writes both
     * inside one second — never swap places between two requests and a pager
     * cannot show the same row twice.
     *
     * @param list<array> $rows
     * @return list<array>
     */
    private static function sortRows(array $rows, string $sort, string $dir): array
    {
        if (!in_array($sort, self::SORTS, true)) {
            return $rows;
        }
        $sign = $dir === 'desc' ? -1 : 1;

        // Rank by the catalog's original position and use it as the tiebreaker:
        // usort is not stable on the keys it is not comparing, so the fallback
        // is materialised explicitly instead of being assumed.
        $ranks = [];
        foreach (array_values($rows) as $rank => $row) {
            $ranks[(string)$row['id']] = $rank;
        }
        usort($rows, static function (array $a, array $b) use ($sort, $sign, $ranks): int {
            $tie = ($ranks[(string)$a['id']] ?? 0) <=> ($ranks[(string)$b['id']] ?? 0);
            if ($sort === 'modified') {
                $left  = (string)($a['modifiedAt'] ?? '');
                $right = (string)($b['modifiedAt'] ?? '');
                // A file with no mtime has nothing to sort on; it goes to the
                // end of a newest-first list rather than pretending to be the
                // newest thing on flash.
                if ($left === '' || $right === '') {
                    if ($left === $right) {
                        return $tie;
                    }
                    return $left === '' ? 1 : -1;
                }
                // ISO-8601 UTC strings compare correctly as bytes.
                $cmp = strcmp($left, $right);
                return $cmp !== 0 ? $sign * $cmp : $tie;
            }

            $cmp = strcasecmp(
                (string)($a['displayName'] ?? $a['name'] ?? ''),
                (string)($b['displayName'] ?? $b['name'] ?? '')
            );
            return $cmp !== 0 ? $sign * $cmp : $tie;
        });
        return $rows;
    }

    /**
     * One clickable column heading.
     *
     * A link, not a script-driven button: the list is server-rendered and works
     * without JavaScript, and a sort is a URL. The arrow is in the label so the
     * direction is readable even without the colour, and `aria-sort` carries it
     * for a screen reader.
     *
     * `$keep` carries only values that were already validated against their
     * enums by the caller. Reading them from `$get` here put an unknown
     * `status=…` straight back into the URL: harmless (it is escaped) but it
     * made "an unknown filter is ignored" quietly untrue.
     *
     * @param array<string,string> $keep
     */
    private static function sortHeader(string $key, string $label, string $sort, string $dir, array $keep): string
    {
        $active = $sort === $key;
        $next   = $active && $dir === 'asc' ? 'desc' : ($active ? 'asc' : self::SORT_DEFAULT_DIR[$key]);
        $params = ['view' => 'list', 'sort' => $key, 'dir' => $next] + $keep;
        $arrow = $active ? ($dir === 'asc' ? '&uarr;' : '&darr;') : '';
        $title = $active
            ? 'Sorted by ' . strtolower($label) . ' (' . ($dir === 'asc' ? 'ascending' : 'descending') . ') — click to reverse'
            : 'Sort by ' . strtolower($label);
        return '<a class="ts-sort' . ($active ? ' is-active' : '') . '" href="' . self::esc(self::url($params)) . '"'
            . ' title="' . self::esc($title) . '" aria-sort="' . ($active ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none') . '">'
            . self::esc($label) . '<span class="ts-sort-arrow" aria-hidden="true">' . $arrow . '</span></a>';
    }

    /**
     * Deleted templates whose backups are still on flash (AGENTS.md rule 8).
     * Rendered only when there is something to recover.
     */
    private static function recoveryPanel(BackupManager $backup, TemplateCatalog $catalog, ?string $csrf, array $get = []): string
    {
        $rows = (new RecoveryIndex($catalog, $backup))->rows();
        if ($rows === []) {
            return '';
        }

        [$pageRows, $pager] = self::paginate($rows, $get, Config::PANEL_PAGE_SIZE, 'recovery');

        $disabled = $csrf === null ? ' disabled title="No CSRF token available"' : '';
        $html = '<h3 class="ts-subtitle">Deleted templates · restorable from backup</h3>'
            . '<div class="ts-table-scroll"><table class="ts-table ts-recovery"><thead><tr>'
            . '<th>Template</th><th>Versions</th><th>Newest backup</th><th>Size</th><th class="ts-actions-col">Actions</th>'
            . '</tr></thead><tbody>';
        foreach ($pageRows as $row) {
            $filename = $row['filename'];
            $label    = $filename ?? $row['id'];
            $actions  = $row['recoverable']
                ? '<div class="ts-row-actions">'
                    . '<button class="ts-btn" type="button" data-action="restore"'
                    . ' data-id="' . self::esc($row['id']) . '"'
                    . ' data-backup="' . self::esc($row['backup']) . '"'
                    . ' data-recovered="1"'
                    . ' data-name="' . self::esc($label) . '"' . $disabled . '>Restore</button>'
                    . '<button class="ts-btn" type="button" data-action="purgedeleted"'
                    . ' data-id="' . self::esc($row['id']) . '"'
                    . ' data-name="' . self::esc($label) . '"' . $disabled . '>Delete</button>'
                    . '</div>'
                : '<span class="ts-muted">filename not recorded</span>';
            $html .= '<tr>'
                . '<td><div class="ts-name ts-mono">' . self::esc($label) . '</div>'
                . '<div class="ts-muted">' . self::esc(strtoupper((string)$row['origin'])) . '</div></td>'
                . '<td>' . (int)$row['versions'] . '</td>'
                . '<td class="ts-mono ts-wrap">' . self::esc($row['backup']) . '</td>'
                . '<td class="ts-nowrap">' . self::esc(self::bytes((int)$row['size'])) . '</td>'
                . '<td class="ts-actions-col">' . $actions . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table></div>'
            . self::pagerHtml($pager, 'recovery')
            . '<p class="ts-note">A delete only removes the file from templates-user; its backups stay on flash, so these can be put back.</p>';
    }

    private static function activityPanel(AuditLog $log, array $get = []): string
    {
        $entries = $log->tail(200);
        if ($entries === []) {
            return '';
        }

        [$pageEntries, $pager] = self::paginate($entries, $get, Config::PANEL_PAGE_SIZE, 'activity');

        $html = '<h3 class="ts-subtitle">Recent activity</h3>'
            . '<div class="ts-table-scroll"><table class="ts-table ts-activity"><thead><tr>'
            . '<th>Time</th><th>Action</th><th>Template</th><th>Details</th>'
            . '</tr></thead><tbody>';
        foreach ($pageEntries as $entry) {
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
        return $html . '</tbody></table></div>' . self::pagerHtml($pager, 'activity');
    }

    /**
     * Slice a list into pages and compute pager state.
     *
     * `page` (1-based) and `section` (to disambiguate the two paged panels on
     * the list view) arrive from the query string; both are clamped, never
     * trusted for paths. The pager carries the page rows plus total/current
     * counts so pagerHtml() can render prev/next links with the right URL.
     *
     * @param list<array> $rows
     * @return array{0:list<array>,1:array{page:int,pages:int,total:int,section:string,extra:array}}
     */
    private static function paginate(array $rows, array $get, int $size, string $section = 'list'): array
    {
        $total  = count($rows);
        $pages  = max(1, (int)ceil($total / $size));
        $raw    = (string)($get[$section === 'list' ? 'page' : $section . '_page'] ?? '1');
        $page   = max(1, min($pages, (int)$raw));
        $offset = ($page - 1) * $size;
        $slice  = array_slice($rows, $offset, $size);

        // Preserve the search term, the active filters and the chosen order
        // across pages, otherwise page 2 silently widens back to the whole
        // catalog and reverts to the default sort.
        $extra = [];
        foreach (['search', 'status', 'origin'] as $key) {
            $value = (string)($get[$key] ?? '');
            if ($value !== '') {
                $extra[$key] = $value;
            }
        }
        if ($section === 'list') {
            $sort = (string)($get['sort'] ?? '');
            $dir  = strtolower((string)($get['dir'] ?? ''));
            if (in_array($sort, self::SORTS, true) && in_array($dir, ['asc', 'desc'], true)) {
                $extra['sort'] = $sort;
                $extra['dir']  = $dir;
            }
        }

        return [$slice, [
            'page'    => $page,
            'pages'   => $pages,
            'total'   => $total,
            'section' => $section,
            'extra'   => $extra,
        ]];
    }

    /** Prev / "page x of y" / Next, only when there is more than one page. */
    private static function pagerHtml(array $pager, string $section = 'list'): string
    {
        if ($pager['pages'] <= 1) {
            return '';
        }
        $pageKey = $section === 'list' ? 'page' : $section . '_page';
        $base    = ['view' => 'list'] + $pager['extra'];
        $html    = '<div class="ts-pager">';
        if ($pager['page'] > 1) {
            $html .= '<a class="ts-btn" href="' . self::esc(self::url($base + [$pageKey => $pager['page'] - 1]))
                . '">&larr; Previous</a>';
        } else {
            $html .= '<span class="ts-btn ts-btn-disabled">&larr; Previous</span>';
        }
        $html .= '<span class="ts-pager-info">Page ' . $pager['page'] . ' of ' . $pager['pages']
            . ' (' . $pager['total'] . ' items)</span>';
        if ($pager['page'] < $pager['pages']) {
            $html .= '<a class="ts-btn" href="' . self::esc(self::url($base + [$pageKey => $pager['page'] + 1]))
                . '">Next &rarr;</a>';
        } else {
            $html .= '<span class="ts-btn ts-btn-disabled">Next &rarr;</span>';
        }
        $html .= '</div>';
        return $html;
    }

    private static function listRow(array $row, ?string $csrf): string
    {
        $id       = (string)$row['id'];
        $filename = (string)$row['filename'];
        $name     = (string)($row['displayName'] ?? $row['name'] ?? '');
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
        $selection = $writable && $csrf !== null
            ? '<input type="checkbox" data-batch-item data-id="' . self::esc($id) . '"'
                . ' data-revision="' . self::esc((string)$row['revision']) . '"'
                . ' data-name="' . self::esc($name) . '" aria-label="Select ' . self::esc($name) . '">'
            : '<input type="checkbox" disabled aria-label="Read-only template">';
        if ($writable) {
            $actions .= '<a class="ts-btn" href="' . self::esc(self::url(['view' => 'edit', 'id' => $id])) . '">Edit</a>';
        }
        $actions .= '<button class="ts-btn" type="button" data-action="duplicate" data-id="' . self::esc($id) . '" data-name="' . self::esc($name) . '"' . $disabled . '>Duplicate</button>';
        $actions .= '<a class="ts-btn" href="' . self::esc(self::exportUrl($id)) . '">Download</a>';
        if ($writable) {
            $actions .= '<button class="ts-btn" type="button" data-action="delete"'
                . ' data-id="' . self::esc($id) . '"'
                . ' data-revision="' . self::esc((string)$row['revision']) . '"'
                . ' data-name="' . self::esc($name) . '"' . $disabled . '>Delete</button>';
        }

        $repository = (string)$row['repository'];
        // FR-001 asks for the category, shown as written (a whitespace-separated
        // path list) and clamped to one line like the repository. The clamp
        // lives on a wrapper, never on the cell: `display: block` on a <td>
        // removes the cell from the table box and tears the row apart — that is
        // what put stray rules under Repository and Category.
        $category = trim((string)($row['category'] ?? ''));
        return '<tr>'
            . '<td class="ts-select-col">' . $selection . '</td>'
            . '<td><div class="ts-name ts-ellipsis" title="' . self::esc($name) . '">' . $title . '</div>'
            . '<div class="ts-muted ts-mono ts-ellipsis" title="' . self::esc($filename) . '">' . self::esc($filename) . '</div>'
            . ($badgeSystem . $badgeSource) . '</td>'
            . '<td><span class="ts-badge ' . ($writable ? 'ts-badge-user' : '') . '">' . self::esc(strtoupper($row['origin'])) . '</span></td>'
            . '<td class="ts-mono"><div class="ts-ellipsis" title="' . self::esc($repository) . '">' . self::esc($repository) . '</div></td>'
            . '<td><div class="ts-ellipsis" title="' . self::esc($category) . '">'
            . ($category !== '' ? self::esc($category) : '<span class="ts-muted">&mdash;</span>') . '</div></td>'
            . '<td><span class="ts-status ts-status-' . self::esc(self::statusClass($status)) . '">' . self::esc(strtoupper($status)) . '</span>' . $badgeWarn . '</td>'
            . '<td class="ts-nowrap">' . self::esc(self::formatIso((string)$row['modifiedAt'])) . '</td>'
            . '<td class="ts-actions-col"><div class="ts-row-actions">' . $actions . '</div></td>'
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

        // Other templates for the Compare control: every catalog entry except
        // the one being edited, keyed by filename.
        $others = array_values(array_filter(
            $catalog->list(),
            static fn(array $row): bool => $row['id'] !== $id
        ));

        $html  = '<section class="ts-section">';
        $html .= '<p class="ts-breadcrumb"><a class="ts-link" href="' . self::url(['view' => 'list']) . '">&larr; All templates</a></p>';
        $html .= self::noticeBanner($get);
        $html .= '<h2 class="ts-title">' . self::esc((string)$entry['name']) . ' '
            . '<span class="ts-badge ' . ($writable ? 'ts-badge-user' : '') . '">' . self::esc(strtoupper((string)$entry['origin'])) . '</span>'
            . ($doc !== null && $doc->isSourceOnly() ? ' <span class="ts-badge ts-badge-warn">source-only</span>' : '')
            . ($doc === null ? ' <span class="ts-badge ts-badge-warn">invalid XML</span>' : '')
            . '</h2>';
        $html .= '<p class="ts-muted ts-mono">' . self::esc((string)$entry['filename'])
            . ' &middot; revision ' . self::esc(substr((string)$entry['revision'], 0, 12)) . '&hellip;'
            . ' &middot; ' . (int)$entry['configCount'] . ' Config entries'
            // Save state (UX §8). Rendered server-side as "Saved" because the
            // document on flash is by definition clean; the script changes it
            // to dirty/saving/failed/conflict as soon as the user edits.
            . ' &middot; <span class="ts-save-state" data-save-state role="status" aria-live="polite">Saved</span></p>'
            . '<div class="ts-conflict" data-conflict-note hidden></div>';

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
            // The panel is re-rendered by the server after every structural
            // change, so it is wrapped in an id the script can replace. That is
            // what makes the panel and the source one document instead of two
            // views that drift: the panel is a rendering of the XML, not a
            // second copy of it.
            $html .= '<div id="ts-panel" data-panel-mode="edit">'
                . self::fieldEditor([
                    'id'       => $id,
                    'doc'      => $doc,
                    'writable' => $writable,
                    'csrf'     => $csrf,
                    'mode'     => 'edit',
                ])
                . '</div>';
        }

        if ($validation['errors'] !== [] || $validation['warnings'] !== []) {
            $html .= self::issueList($validation['errors'], $validation['warnings']);
        }

        $html .= '<form id="ts-editor" class="ts-editor" method="post" action="" data-readonly="' . ($writable ? '0' : '1') . '">'
            . '<input type="hidden" name="id" value="' . self::esc($id) . '">'
            . '<input type="hidden" name="revision" value="' . self::esc((string)$entry['revision']) . '">'
            . '<label class="ts-label" for="ts-xml">Source XML</label>'
            . '<p class="ts-muted">Editing the source keeps unknown elements, comments and namespaces. Changes are validated and backed up before saving.</p>'
            // Line numbers + syntax highlighting are a decoration layer behind
            // an unmodified <textarea>: the textarea keeps the caret, selection,
            // undo stack, form submission and accessibility, and the layer only
            // paints colours and numbers. Without JavaScript the textarea is
            // still complete, so this degrades to the old plain editor.
            . XmlView::editor('xml', $xml, 'ts-xml', '', self::rowsFor($xml), $readonly, !$writable)
            . '</form>';

        // Feedback next to the source buttons as well: the header flash sits at
        // the top of the page, so a click on Save/Validate while scrolled to the
        // source looked like a dead button.
        $html .= '<div id="ts-flash-editor" class="ts-flash ts-flash-local" role="status" aria-live="polite"></div>';
        $html .= '<div class="ts-actions">';
        if ($writable) {
            // One save action for the whole document. The field panel writes
            // into this same textarea as the user types, so there is nothing
            // left for a second "Apply fields" button to do.
            $html .= '<button class="ts-btn ts-btn-primary" type="button" data-action="save"' . $disabled . '>Save</button>';
        }
        $html .= '<button class="ts-btn" type="button" data-action="format-xml" data-form="ts-editor"' . ($csrf === null ? ' disabled' : '') . '>Format</button>';
        $html .= '<button class="ts-btn" type="button" data-action="source-preview"' . ($csrf === null ? ' disabled' : '') . '>Preview</button>';
        $html .= '<button class="ts-btn" type="button" data-action="advanced-validation" data-id="' . self::esc($id) . '"' . ($csrf === null ? ' disabled' : '') . '>Advanced validation</button>';

        // Compare sits inline with the save row, as a compact select + button.
        // A native <select> keeps a bounded dropdown (unlike a <datalist>, whose
        // popup can grow to the page height and anchors inconsistently) and a
        // predictable width.
        if ($others !== []) {
            $html .= '<span class="ts-toolbar-spacer"></span>'
                . '<label class="ts-compare-label" for="ts-compare-filename">Compare with</label>'
                . '<select class="ts-input ts-compare-select" id="ts-compare-filename"' . ($csrf === null ? ' disabled' : '') . '>'
                . '<option value="">Select template&hellip;</option>';
            foreach ($others as $other) {
                $label = (string)($other['displayName'] ?? $other['filename'] ?? '');
                $filename = (string)$other['filename'];
                $html .= '<option value="' . self::esc($filename) . '">' . self::esc($label)
                    . ' (' . self::esc($filename) . ')</option>';
            }
            $html .= '</select>'
                . '<button class="ts-btn" type="button" data-action="template-diff" data-id="' . self::esc($id) . '"' . ($csrf === null ? ' disabled' : '') . '>Compare</button>';
        }
        $html .= '</div>';
        $html .= '<div id="ts-validation" class="ts-validation" aria-live="polite"></div>';
        $html .= '<div class="ts-validation" data-advanced-validation aria-live="polite"></div>';

        $html .= '<h3 class="ts-subtitle">Backups</h3>'
            . '<div class="ts-actions"><button class="ts-btn" type="button" data-action="backup-create" data-id="' . self::esc($id) . '"' . $disabled . '>Create backup now</button>'
            . '<a class="ts-btn" href="' . self::url(['view' => 'settings']) . '">Retention settings</a></div>';
        if ($backups === []) {
            $html .= '<p class="ts-muted">No backups yet. A backup is created automatically before every save, delete and restore.</p>';
        } else {
            $retention = $backup->retentionSettings();
            $html .= '<p class="ts-muted">Newest first. Current policy: ' . self::esc($retention['mode'])
                . ($retention['mode'] === 'forever' ? '' : ' &middot; ' . (int)$retention['count'] . ' versions / ' . (int)$retention['days'] . ' days')
                . '. Locked backups and the newest recovery version are not automatically removed.</p>';
            $html .= '<div class="ts-table-scroll"><table class="ts-table"><thead><tr>'
                . '<th>Backup</th><th>Size</th><th>Created</th><th>Integrity</th><th class="ts-actions-col">Actions</th></tr></thead><tbody>';
            foreach ($backups as $item) {
                $html .= '<tr><td class="ts-mono ts-wrap">' . self::esc((string)$item['name']) . '</td>'
                    . '<td class="ts-nowrap">' . self::esc(self::bytes((int)$item['size'])) . '</td>'
                    . '<td class="ts-nowrap">' . self::esc(date('Y-m-d H:i', (int)$item['mtime'])) . '</td>'
                    . '<td><span class="ts-badge ' . ($item['integrity'] === 'ok' ? 'ts-badge-user' : 'ts-badge-warn') . '">' . self::esc(strtoupper((string)$item['integrity'])) . '</span>'
                    . (!empty($item['locked']) ? ' <span class="ts-badge">KEPT</span>' : '') . '</td>'
                    . '<td class="ts-actions-col"><div class="ts-row-actions">'
                        . '<button class="ts-btn" type="button" data-action="restore"'
                        . ' data-id="' . self::esc($id) . '"'
                        . ' data-backup="' . self::esc((string)$item['name']) . '"' . ($item['integrity'] === 'ok' ? $disabled : ' disabled title="Integrity check failed"') . '>Restore</button>'
                        . ($doc !== null
                            ? '<button class="ts-btn" type="button" data-action="diff"'
                                . ' data-id="' . self::esc($id) . '"'
                                . ' data-backup="' . self::esc((string)$item['name']) . '"' . ($csrf === null ? ' disabled' : '') . '>Compare</button>'
                            : '')
                        . '<button class="ts-btn ts-btn-danger" type="button" data-action="deletebackup"'
                        . ' data-id="' . self::esc($id) . '"'
                        . ' data-backup="' . self::esc((string)$item['name']) . '"'
                        . ' data-locked="' . (!empty($item['locked']) ? '1' : '0') . '"'
                        . ' data-name="' . self::esc((string)$entry['name']) . '"' . $disabled . '>Delete</button>'
                        . '<button class="ts-btn" type="button" data-action="backup-lock"'
                        . ' data-id="' . self::esc($id) . '" data-backup="' . self::esc((string)$item['name']) . '"'
                        . ' data-locked="' . (!empty($item['locked']) ? '1' : '0') . '"'
                        . ($item['integrity'] === 'ok' ? $disabled : ' disabled title="Only verified backups can be locked"') . '>'
                        . (!empty($item['locked']) ? 'Unlock' : 'Keep forever') . '</button>'
                    . '</div></td></tr>';
            }
            $html .= '</tbody></table></div>';
        }

        $html .= '</section>';
        return $html;
    }

    private static function settingsView(array $get, TemplateCatalog $catalog, BackupManager $backup, ?string $csrf, AuditLog $log, \TemplateStudio\Fs\FilesystemAdapter $fs): string
    {
        $disabled = $csrf === null ? ' disabled' : '';
        $settings = (new SettingsStore($fs))->get();
        $validation = (new \TemplateStudio\Service\ValidationSettingsStore($fs))->get();

        $html = '<section class="ts-section"><p><a class="ts-link" href="' . self::url(['view' => 'list']) . '">&larr; Templates</a></p>'
            . self::noticeBanner($get);

        // Grouped by the question a user is asking, not by which class happens
        // to store the value. The page used to be eight flat sections of equal
        // weight, so "move my backups" and "which profile validates a save"
        // looked like the same kind of decision.
        $html .= '<div class="ts-settings">';

        $html .= self::settingsGroup(
            'Validation',
            'How strictly a template is checked, and which extra checks run on top of that.',
            self::validationSettingsSection($disabled, $settings, $validation)
        );

        $html .= self::settingsGroup(
            'Templates',
            'Defaults for a template you are about to create. Nothing here rewrites a file that already exists.',
            self::templateSettingsPanel($disabled, $fs)
        );

        $html .= self::settingsGroup(
            'Backups',
            'Where versions are kept, how many survive, and how to reclaim the space they use.',
            self::retentionSection($backup, $disabled)
                . self::backupLocationPanel($catalog, $backup, $csrf, $disabled, $fs)
        );

        $html .= self::settingsGroup(
            'Plugin data',
            'Everything this plugin keeps outside the template folder, and how to clear it.',
            self::pluginDataPanel($catalog, $backup, $log, $csrf),
            true
        );

        $html .= '</div>';
        return $html;
    }

    /**
     * One titled group of settings.
     *
     * The heading and its one-line purpose are what give the page a hierarchy:
     * without them every control sat at the same level and the page read as a
     * wall of similar-looking form rows.
     */
    private static function settingsGroup(string $title, string $purpose, string $body, bool $danger = false): string
    {
        return '<section class="ts-settings-group' . ($danger ? ' ts-settings-group-danger' : '') . '">'
            . '<header class="ts-settings-head"><h2 class="ts-settings-title">' . self::esc($title) . '</h2>'
            . '<p class="ts-settings-purpose">' . self::esc($purpose) . '</p></header>'
            . '<div class="ts-settings-body">' . $body . '</div>'
            . '</section>';
    }

    /**
     * Validation, as one group.
     *
     * "Validation strictness" and "Advanced validation" were two sections with
     * two save buttons and no stated relationship, which read as a duplicate:
     * one picks *how strict the pass is*, the other picks *which extra passes
     * run*. They are one decision, so they share a panel and a save.
     */
    private static function validationSettingsSection(string $disabled, array $settings, array $validation): string
    {
        $html = '<form id="ts-validation-settings" class="ts-editor ts-form">';

        $html .= '<div class="ts-field-block">'
            . '<label class="ts-label" for="ts-validation-profile">Strictness of the main check</label>'
            . '<select class="ts-input" id="ts-validation-profile" name="validationProfile"' . $disabled . '>';
        foreach ([
            'compatibility' => 'Compatibility — tolerant, warns about unusual values (default)',
            'strict'        => 'Strict — Template Studio policy, blocks more saves',
        ] as $value => $label) {
            $html .= '<option value="' . $value . '"'
                . ($settings['validationProfile'] === $value ? ' selected' : '') . '>' . self::esc($label) . '</option>';
        }
        $html .= '</select>'
            . '<p class="ts-field-help">Decides the severity of every save, Apply and validation request that does not '
            . 'name a profile itself. Strict rules are this plugin\'s policy, not an Unraid requirement.</p></div>';

        $html .= '<div class="ts-field-block">'
            . '<span class="ts-label">Additional checks</span>'
            . '<p class="ts-field-help">Each enabled layer runs in addition to the main check above. They are reported '
            . 'separately, so a finding is never counted twice.</p>'
            . '<div class="ts-check-list">';
        foreach ([
            'xmlSyntax'           => ['XML syntax', 'Well-formedness, already guaranteed by the parser.'],
            'schema'              => ['Schema', 'Root element and singleton container children.'],
            'unraidCompatibility' => ['Unraid compatibility', 'Network shape, port numbers and absolute container paths.'],
            'bestPractices'       => ['Best practices', 'Notes about duplicates, sensitive host paths and floating tags.'],
        ] as $key => [$label, $hint]) {
            $checked = !empty($validation['layers'][$key]) ? ' checked' : '';
            $html .= '<label class="ts-check"><input type="checkbox" name="' . $key . '"' . $checked . $disabled . '>'
                . '<span class="ts-check-text"><span class="ts-check-label">' . self::esc($label) . '</span>'
                . '<span class="ts-check-hint">' . self::esc($hint) . '</span></span></label>';
        }
        $html .= '</div></div>';

        $html .= '<div class="ts-field-block">'
            . '<label class="ts-label" for="ts-validation-policy">Best practices severity</label>'
            . '<select class="ts-input" id="ts-validation-policy" name="bestPracticePolicy"' . $disabled . '>'
            . '<option value="advisory"' . ($validation['bestPracticePolicy'] === 'advisory' ? ' selected' : '') . '>Advisory — report, never block</option>'
            . '<option value="block"' . ($validation['bestPracticePolicy'] === 'block' ? ' selected' : '') . '>Block — treat as errors</option></select>'
            . '<p class="ts-field-help">Only affects the Best practices layer. Ignored when that layer is switched off.</p></div>';

        $html .= '<div class="ts-form-actions">'
            . '<button class="ts-btn ts-btn-new" type="button" data-action="validation-settings-save"' . $disabled . '>Save validation</button>'
            . '</div>';

        return $html . '</form>';
    }

    /** Retention policy, as one block inside the Backups group. */
    private static function retentionSection(BackupManager $backup, string $disabled): string
    {
        $settings = $backup->retentionSettings();
        $stats = $backup->retentionStats();

        $html = '<div class="ts-field-block">'
            . '<div class="ts-field-head"><span class="ts-label">Retention policy</span>'
            . '<span class="ts-stat">' . (int)$stats['versions'] . ' versions · '
            . self::esc(self::bytes((int)$stats['bytes'])) . ' of ' . self::esc(self::bytes((int)$stats['bytesLimit']))
            . ' · ' . (int)$stats['locked'] . ' protected</span></div>'
            . '<p class="ts-field-help">Automatic cleanup always keeps each template\'s newest backup, including the only '
            . 'recovery version of a deleted template. Locked versions are never removed automatically.</p>';
        if (isset($settings['warning'])) {
            $html .= '<p class="ts-note ts-note-warn">' . self::esc($settings['warning']) . '</p>';
        }
        if ($stats['overLimit']) {
            $html .= '<p class="ts-note ts-note-warn">' . ($settings['mode'] === 'forever'
                ? 'The history is above the flash safety cap because Keep forever disables automatic cleanup.'
                : 'Protected and newest recovery versions exceed the flash safety cap. They were kept; review locked backups or choose an explicit cleanup.') . '</p>';
        }
        $html .= '<form id="ts-backup-settings" class="ts-editor ts-form">'
            . '<div class="ts-field-grid">'
            . '<div class="ts-field-block"><label class="ts-label" for="ts-retention-mode">Policy</label>'
            . '<select class="ts-input" id="ts-retention-mode" name="mode"' . $disabled . '>';
        foreach (['count' => 'By backup count', 'age' => 'By age', 'mixed' => 'Count + age', 'forever' => 'Keep forever'] as $value => $label) {
            $html .= '<option value="' . $value . '"' . ($settings['mode'] === $value ? ' selected' : '') . '>' . $label . '</option>';
        }
        $html .= '</select></div>'
            . '<div class="ts-field-block"><label class="ts-label" for="ts-retention-count">Newest N per template</label>'
            . '<input class="ts-input" id="ts-retention-count" name="count" type="number" min="1" max="500" value="' . (int)$settings['count'] . '"' . $disabled . '></div>'
            . '<div class="ts-field-block"><label class="ts-label" for="ts-retention-days">Newer than N days</label>'
            . '<input class="ts-input" id="ts-retention-days" name="days" type="number" min="1" max="3650" value="' . (int)$settings['days'] . '"' . $disabled . '></div>'
            . '</div>'
            . '<p class="ts-field-help">Count and age together use an OR rule: keep the newest N backups or any backup '
            . 'within D days. The finite policies also observe the 16 MiB flash safety cap when possible. Keep forever '
            . 'disables automatic cleanup and can use additional flash space.</p>'
            . '<div class="ts-form-actions">'
            . '<button class="ts-btn ts-btn-new" type="button" data-action="backup-settings-save"' . $disabled . '>Save retention policy</button>'
            . '</div></form></div>';

        return $html;
    }

    /**
     * Defaults applied to new templates (PRD FR-017).
     *
     * Two settings that only change what a *new* edit starts from, never an
     * existing file: the appdata prefix pre-fills the starter XML's Path
     * entry, and the validation profile decides how strict the server is when
     * a request does not name a profile itself.
     */
    private static function templateSettingsPanel(string $disabled, \TemplateStudio\Fs\FilesystemAdapter $fs): string
    {
        $settings = (new SettingsStore($fs))->get();
        $html = '<form id="ts-template-settings" class="ts-editor ts-form">';
        if (isset($settings['warning'])) {
            $html .= '<p class="ts-note ts-note-warn">' . self::esc($settings['warning']) . '</p>';
        }
        $html .= '<div class="ts-field-block">'
            . '<label class="ts-label" for="ts-appdata-path">Default appdata path</label>'
            . '<input class="ts-input ts-input-mono" id="ts-appdata-path" name="defaultAppdataPath" type="text" maxlength="200"'
            . ' value="' . self::esc($settings['defaultAppdataPath']) . '"' . $disabled . '>'
            . '<p class="ts-field-help">A host path prefix under <code>/mnt/</code>. A new template\'s Appdata entry becomes '
            . '<code>&lt;prefix&gt;/&lt;container name&gt;</code>. This is text placed into the template: the plugin never '
            . 'reads, creates or checks that directory.</p></div>'
            . '<div class="ts-form-actions">'
            . '<button class="ts-btn ts-btn-new" type="button" data-action="settings-save"' . $disabled . '>Save template defaults</button>'
            . '</div></form>';
        return $html;
    }

    /**
     * Backup location (PRD FR-017).
     *
     * An enumerated choice, not a path input: the two roots are constants, so
     * "configure the backup location" can never become "write anywhere". The
     * panel states the real directory, the history each location currently
     * holds, and what a move would copy before the button is pressed.
     */
    private static function backupLocationPanel(TemplateCatalog $catalog, BackupManager $backup, ?string $csrf, string $disabled, \TemplateStudio\Fs\FilesystemAdapter $fs): string
    {
        $settings = (new SettingsStore($fs))->get();
        $current  = $settings['backupLocation'];
        $stats    = $backup->retentionStats();

        $html = '<div class="ts-field-block">'
            . '<span class="ts-label">Where versions are written</span>'
            . '<p class="ts-field-help">Flash survives a cache-disk failure and needs no array, '
            . 'but is FAT32 with limited write endurance; appdata has room and endurance but needs the array started.</p>'
            . '<table class="ts-table ts-summary ts-location-table"><tbody>';
        foreach (SettingsStore::LOCATIONS as $value => $root) {
            $currentMark = $value === $current
                ? ' <span class="ts-badge ts-badge-user">current</span>'
                : '';
            $html .= '<tr><th scope="row">' . self::esc(ucfirst($value)) . $currentMark . '</th>'
                . '<td class="ts-mono ts-wrap">' . self::esc($root) . '</td></tr>';
        }
        $html .= '</tbody></table>'
            . '<p class="ts-field-help">History now: ' . (int)$stats['versions'] . ' version(s), '
            . self::esc(self::bytes((int)$stats['bytes'])) . ' in the current location.</p>';

        $html .= '<form id="ts-backup-location" class="ts-editor ts-form">'
            . '<div class="ts-field-block">'
            . '<label class="ts-label" for="ts-backup-location-select">Move history to</label>'
            . '<select class="ts-input" id="ts-backup-location-select" name="location"' . $disabled . '>';
        foreach (SettingsStore::LOCATIONS as $value => $root) {
            $html .= '<option value="' . $value . '"' . ($value === $current ? ' selected' : '') . '>'
                . self::esc(ucfirst($value)) . ' — ' . self::esc($root) . '</option>';
        }
        $html .= '</select></div>'
            . '<div class="ts-form-actions">'
            . '<button class="ts-btn" type="button" data-action="backup-location-preview"' . $disabled . '>Check this move</button>'
            . '<button class="ts-btn ts-btn-danger" type="button" data-action="backup-location-move"' . $disabled . '>Move history</button>'
            . '</div>'
            . '<div class="ts-validation" data-backup-location-result aria-live="polite"></div>'
            . '<p class="ts-field-help">A move copies every backup, re-reads each file to verify it, saves the new location, '
            . 'and only then removes the old copies. If any step fails, the previous location and all restore points stay as they were.</p>'
            . '</form></div>';

        return $html;
    }

    /**
     * "Clear plugin data".
     *
     * Uninstall removes code only, so backups, the operation log and settings
     * survive on flash and both list-view panels come back populated after a
     * reinstall. This panel is where a user chooses to drop them instead, with
     * the counts spelled out so the consequence is visible before the click.
     *
     * Two buttons, because the scopes differ in what they cost the user:
     * forgetting orphaned backups keeps every restore point of a template that
     * still exists, while clearing everything drops those too.
     */
    private static function pluginDataPanel(TemplateCatalog $catalog, BackupManager $backup, AuditLog $log, ?string $csrf): string
    {
        $summary = (new PluginDataPurger($backup, $log, $catalog))->summary();
        $disabled = $csrf === null ? ' disabled title="No CSRF token available"' : '';
        $orphans  = (int)$summary['orphanVersions'];
        $live     = (int)$summary['liveVersions'];

        $html = '<p class="ts-field-help">Uninstalling keeps everything this plugin stored on flash, so a deleted template '
            . 'stays restorable. That also means these panels come back after a reinstall. Clear them here if the state '
            . 'should not carry over.</p>'
            . '<table class="ts-table ts-summary ts-data-table"><tbody>'
            . '<tr><th scope="row">Backups of deleted templates</th><td>'
            . (int)$summary['orphanTemplates'] . ' template(s), ' . $orphans . ' version(s), ' . self::esc(self::bytes((int)$summary['orphanBytes']))
            . '</td></tr>'
            . '<tr><th scope="row">Backups of existing templates</th><td>'
            . (int)$summary['liveTemplates'] . ' template(s), ' . $live . ' version(s), ' . self::esc(self::bytes((int)$summary['liveBytes']))
            . '</td></tr>'
            . '<tr><th scope="row">Operation log</th><td>' . self::esc(self::bytes((int)$summary['logBytes'])) . '</td></tr>'
            . '<tr><th scope="row">Local settings files</th><td>' . (int)$summary['settings'] . '</td></tr>'
            . '</tbody></table>';

        $html .= '<div class="ts-form-actions">'
            . '<button class="ts-btn ts-btn-danger" type="button" data-action="purge-plugin-data" data-scope="orphans"' . $disabled
            . '>Clear deleted backups, log and settings</button>'
            . '<button class="ts-btn ts-btn-danger" type="button" data-action="purge-plugin-data" data-scope="all"' . $disabled
            . '>Clear all backups, log and settings</button>'
            . '</div>'
            . '<p class="ts-field-help">Templates themselves live in dockerMan and are never touched. '
            . 'Clearing is permanent: a backup that is gone cannot bring a deleted template back.</p>';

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
                $html .= '<li>' . self::issueBody($error) . '</li>';
            }
            $html .= '</ul>';
        }
        if ($warnings !== []) {
            $html .= '<p class="ts-issues-title">Warnings</p><ul>';
            foreach (array_slice($warnings, 0, 20) as $warning) {
                $html .= '<li>' . self::issueBody($warning) . '</li>';
            }
            $html .= '</ul>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * One finding: code, message, and — when the document can place it — a
     * line number the UI can jump to (FR-009).
     *
     * The jump is a button, not a link: the target is a textarea the script
     * has to scroll and select inside, and an anchor cannot do that. Without
     * JavaScript the line number is still shown, which is what a user needs.
     */
    private static function issueBody(array $issue): string
    {
        $html = '<code>' . self::esc((string)($issue['code'] ?? '')) . '</code> '
            . self::esc((string)($issue['message'] ?? ''));
        $line = $issue['line'] ?? null;
        if (is_int($line) && $line > 0) {
            $html .= ' <button type="button" class="ts-line-jump" data-line-jump="' . $line . '"'
                . ' title="Jump to this line in the source editor">line ' . $line . '</button>';
        }
        if (($issue['field'] ?? '') !== '') {
            $html .= ' <span class="ts-muted">(' . self::esc((string)$issue['field']) . ')</span>';
        }
        return $html;
    }

    /**
     * Render just the field panel for a document.
     *
     * Used by the sync endpoint: after the script sends a change set, the server
     * parses the XML it produced and returns this, so the panel is always a
     * rendering of the bytes in the editor and never a second copy of them.
     * Public because it is an output of the API, not an internal helper.
     */
    public static function fieldPanel(TemplateDocument $doc, string $id, bool $writable, ?string $csrf, string $mode = 'edit'): string
    {
        return self::fieldEditor([
            'id'       => $id,
            'doc'      => $doc,
            'writable' => $writable,
            'csrf'     => $csrf,
            'mode'     => $mode,
        ]);
    }

    /**
     * Structured field editor (Phase 2).
     *
     * Sends a change set to the server instead of XML: the server edits the
     * retained DOM, so unknown nodes and formatting stay intact. Only fields
     * listed in TemplateEditor are offered here.
     *
     * One implementation for both pages. `$mode` changes only the identity of
     * the form and which endpoint the two buttons call — the fields, the Config
     * cards, the add-entry skeleton and the change-set shape are identical.
     * Two generated forms would have drifted: a field added to Edit and not to
     * Create is a template that can be edited but not created.
     *
     * @param array{id:string,doc:TemplateDocument,writable:bool,csrf:?string,mode:string} $options
     */
    private static function fieldEditor(array $options): string
    {
        $id       = $options['id'];
        $doc      = $options['doc'];
        $writable = $options['writable'];
        $csrf     = $options['csrf'];
        $create   = ($options['mode'] ?? 'edit') === 'create';

        $container = $doc->container();
        $disabled  = $writable && $csrf !== null ? '' : ' disabled';
        // container() keys are lower-case (TemplateParser), the XML element
        // names are not; map explicitly so the form shows the real values.
        $value = static function (string $key) use ($container): string {
            $map = [
                'Name'        => 'name',
                'Repository'  => 'repository',
                'Network'     => 'network',
                'Icon'        => 'icon',
                'WebUI'       => 'webui',
                'Description' => 'description',
            ];
            $source = $map[$key] ?? strtolower($key);
            $raw    = $container[$source] ?? '';
            return is_scalar($raw) ? (string)$raw : '';
        };

        // Open by default on editable templates: a collapsed panel hides the
        // point of this section.
        //
        // The wrapper is a <form> on the Edit page, where it is the only form
        // around the fields. On the Create page the panel already sits inside
        // `#ts-new`, and a <form> inside a <form> is invalid HTML — the browser
        // closes the outer one at the inner tag, so the panel's fields ended up
        // outside the form that Create submits. The wrapper is therefore a
        // <div> in create mode, and `data-mode` is what marks it either way.
        $wrapper = $create ? 'div' : 'form';
        $formId  = $create ? 'ts-fields-new' : 'ts-fields';
        $html = '<details class="ts-fields"' . ($writable ? ' open' : '') . '>'
            . '<summary>Fields &middot; edit without touching the XML</summary>'
            // The id is on both wrappers: the stylesheet hides the panel's own
            // Preview/Apply row and its undo/redo controls in create mode, and
            // both of those selectors need something to hang on. Leaving the
            // id off the <div> made the rules match nothing and shipped a pair
            // of buttons that silently did nothing.
            . '<' . $wrapper . ' id="' . $formId . '"'
            . ' class="ts-fields-form" data-id="' . self::esc($id) . '"'
            . ' data-mode="' . ($create ? 'create' : 'edit') . '">';

        foreach ([
            ['Name', 'Container name', 64],
            ['Repository', 'Repository', 120],
            ['Network', 'Network', 40],
            ['Icon', 'Icon URL', 200],
            ['WebUI', 'Web UI', 200],
        ] as [$field, $label, $max]) {
            $hint = $field === 'WebUI' ? 'http://[IP]:[PORT:8080]' : '';
            $html .= '<label class="ts-field"><span>' . self::esc($label) . '</span>'
                . '<input class="ts-input" type="text" data-container="' . self::esc($field) . '"'
                . ' data-original="' . self::esc($value($field)) . '"'
                . ' placeholder="' . self::esc($hint) . '"'
                . ' maxlength="' . (int)$max . '" value="' . self::esc($value($field)) . '"' . $disabled . '></label>';
        }
        $html .= '<label class="ts-field ts-field-wide"><span>Description</span>'
            . '<input class="ts-input" type="text" data-container="Description" maxlength="200"'
            . ' data-original="' . self::esc($value('Description')) . '"'
            . ' value="' . self::esc($value('Description')) . '"' . $disabled . '></label>';

        $configs = $doc->configs();
        // Undo/redo earns its place now that every edit is written into the
        // source: an accidental Copy or Remove in the panel has no other way
        // back (a form control offers no undo stack of its own). Each step
        // stores the XML it belonged to as well as the fields, so undoing a
        // removal restores the document and the panel together.
        $html .= '<div class="ts-actions ts-history-actions" data-history-controls>'
            . '<button class="ts-btn" type="button" data-action="undo-fields" disabled>Undo</button>'
            . '<button class="ts-btn" type="button" data-action="redo-fields" disabled>Redo</button>'
            . '<span class="ts-muted">Every change here is written into the XML below straight away.</span>'
            . '</div>';
        $html .= '<h4 class="ts-subtitle">Config entries <span class="ts-muted" data-config-count>(' . count($configs) . ')</span></h4>'
            . '<p class="ts-muted">This order is the order Unraid\'s Add Container form shows. '
            . 'Type, Display, Required and Mask decide how the field behaves there.</p>'
            // Always rendered, even with zero entries: a template without
            // Configs must still have the container the cards live in.
            . '<div class="ts-config-list" id="ts-config-list">';
        // Cards are addressed by their position among the <Config> children,
        // never by the parser's derived hash. The hash includes Name, Target
        // and order, so renaming one entry changed the id of every entry after
        // it — which is why a name could not be edited in this panel at all and
        // why the second edit of a renamed entry referred to nothing.
        $index = 0;
        foreach ($configs as $config) {
            $cid = self::esc('#' . $index);
            $html .= '<details class="ts-config" data-config-entry="' . $cid . '" draggable="true">'
                . '<summary>'
                    . '<span class="ts-drag-handle" title="Drag to reorder" aria-hidden="true">&#8942;&#8942;</span>'
                    . '<span class="ts-config-name">' . self::esc($config->name !== '' ? $config->name : '(unnamed)') . '</span>'
                    . '<span class="ts-badge">' . self::esc($config->type !== '' ? $config->type : 'no type') . '</span>'
                    . '<span class="ts-mono ts-muted">' . self::esc($config->target) . '</span>'
                    . '<span class="ts-config-tools">'
                        . '<button type="button" class="ts-btn ts-btn-icon" data-move="up" title="Move up"' . $disabled . '>&uarr;</button>'
                        . '<button type="button" class="ts-btn ts-btn-icon" data-move="down" title="Move down"' . $disabled . '>&darr;</button>'
                        . '<button type="button" class="ts-btn ts-btn-icon" data-duplicate-entry title="Copy this entry after itself"' . $disabled . '>Copy</button>'
                        . '<button type="button" class="ts-btn ts-btn-icon ts-btn-danger" data-remove-entry title="Remove this entry"' . $disabled . '>&times;</button>'
                    . '</span>'
                . '</summary>'
                . '<div class="ts-config-body">'
                    . self::configInput('Name', $cid, $config->name, 120, $disabled)
                    . self::configSelect('Type', $cid, $config->type, TemplateEditor::TYPES, $disabled)
                    . self::configInput('Target', $cid, $config->target, 200, $disabled)
                    . self::configInput('Mode', $cid, $config->mode, 20, $disabled, false, ['Path', 'Port', 'Device'], $config->type)
                    . self::configInput('Default', $cid, $config->default, 500, $disabled)
                    . self::configSelect('Display', $cid, $config->display, TemplateEditor::DISPLAYS, $disabled)
                    . self::configSelect('Required', $cid, $config->required ? 'true' : 'false', TemplateEditor::BOOLEANS, $disabled)
                    . self::configSelect('Mask', $cid, $config->mask ? 'true' : 'false', TemplateEditor::BOOLEANS, $disabled, ['Variable'], $config->type)
                    . self::configInput('Description', $cid, $config->description, 200, $disabled, true)
                . '</div></details>';
            $index++;
        }
        $html .= '</div>';

        // One Save, not three. A field edit is pushed into the source straight
        // away (see app.js), so there is nothing left for an "Apply fields" to
        // do that Save would not do, and a second button for the same write is
        // exactly the ambiguity this page had.
        $html .= '<div id="ts-flash-local" class="ts-flash ts-flash-local" role="status" aria-live="polite"></div>'
            . '<p class="ts-muted">Changes in this panel are written into the XML below immediately, '
            . 'then saved with <strong>Save</strong> at the bottom of the page.</p>'
            . '</' . $wrapper . '></details>';

        return $html;
    }

    /** One Config attribute input, tagged for the field change set. */
    private static function configInput(string $attribute, string $cid, string $value, int $max, string $disabled, bool $wide = false, ?array $visibleTypes = null, string $currentType = ''): string
    {
        $typeAttrs = self::typeVisibilityAttributes($visibleTypes, $currentType);
        return '<label class="ts-field' . ($wide ? ' ts-field-wide' : '') . '"' . $typeAttrs . '><span>' . self::esc($attribute) . '</span>'
            . '<input class="ts-input" type="text" data-config="' . $cid . '" data-attribute="' . self::esc($attribute) . '"'
            . ' data-original="' . self::esc($value) . '"'
            . ' maxlength="' . $max . '" value="' . self::esc($value) . '"' . $disabled . '></label>';
    }

    /**
     * One Config attribute select.
     *
     * A stored value outside the documented set is kept as its own option so
     * opening the page cannot change a file by accident; picking a documented
     * value replaces it. A missing value gets an explicit "(not set)" option,
     * because otherwise the browser would show the first allowed value and
     * look as though it were stored.
     */
    private static function configSelect(string $attribute, string $cid, string $current, array $allowed, string $disabled, ?array $visibleTypes = null, string $currentType = ''): string
    {
        $typeAttrs = self::typeVisibilityAttributes($visibleTypes, $currentType);
        $options = '';
        if ($current === '') {
            $options .= '<option value="" selected>(not set)</option>';
        } elseif (!in_array($current, $allowed, true)) {
            $options .= '<option value="' . self::esc($current) . '" selected>' . self::esc($current) . ' (unchanged)</option>';
        }
        foreach ($allowed as $value) {
            $options .= '<option value="' . self::esc($value) . '"' . ($value === $current ? ' selected' : '') . '>'
                . self::esc($value) . '</option>';
        }
        return '<label class="ts-field"' . $typeAttrs . '><span>' . self::esc($attribute) . '</span>'
            . '<select class="ts-input" data-config="' . $cid . '" data-attribute="' . self::esc($attribute) . '"'
            . ' data-original="' . self::esc($current) . '"' . $disabled . '>'
            . $options . '</select></label>';
    }

    /** Preserve hidden fields in the DOM while tailoring the visible controls to a Config type. */
    private static function typeVisibilityAttributes(?array $visibleTypes, string $currentType): string
    {
        if ($visibleTypes === null) {
            return '';
        }
        $types = implode(',', $visibleTypes);
        $hidden = $currentType !== '' && $currentType !== 'Label' && !in_array($currentType, $visibleTypes, true);
        return ' data-visible-types="' . self::esc($types) . '"' . ($hidden ? ' hidden' : '');
    }

    /**
     * Skeleton for one new Config entry, cloned into the list by app.js.
     *
     * It reuses the same `<details class="ts-config">` card as an existing
     * entry, so a new row cannot look different from the ones around it, and it
     * carries `data-new="<Attribute>"` instead of `data-config` so the change
     * set can tell an added entry from an edited one. Name is editable here
     * (an existing entry keeps its Name in the summary because the parser
     * derives the id from Name + Target).
     *
     * Inside <template> the markup is inert: nothing renders, nothing is
     * submitted, and the ids/names are not registered in the document.
     */
    private static function newEntryTemplate(string $disabled): string
    {
        $input = static function (string $attribute, int $max, bool $wide = false, ?array $visibleTypes = null, string $currentType = 'Path') use ($disabled): string {
            $typeAttrs = self::typeVisibilityAttributes($visibleTypes, $currentType);
            return '<label class="ts-field' . ($wide ? ' ts-field-wide' : '') . '"' . $typeAttrs . '><span>' . self::esc($attribute) . '</span>'
                . '<input class="ts-input" type="text" data-new="' . self::esc($attribute) . '"'
                . ' maxlength="' . $max . '" value=""' . $disabled . '></label>';
        };
        $select = static function (string $attribute, array $allowed, string $current, ?array $visibleTypes = null, string $currentType = 'Path') use ($disabled): string {
            $typeAttrs = self::typeVisibilityAttributes($visibleTypes, $currentType);
            $options = '';
            foreach ($allowed as $value) {
                $options .= '<option value="' . self::esc($value) . '"' . ($value === $current ? ' selected' : '') . '>'
                    . self::esc($value) . '</option>';
            }
            return '<label class="ts-field"' . $typeAttrs . '><span>' . self::esc($attribute) . '</span>'
                . '<select class="ts-input" data-new="' . self::esc($attribute) . '"' . $disabled . '>'
                . $options . '</select></label>';
        };

        return '<template id="ts-add-template">'
            . '<details class="ts-config ts-config-added" data-new-entry="1" open>'
            . '<summary>'
                . '<span class="ts-config-name">(new entry)</span>'
                . '<span class="ts-badge ts-badge-user">new</span>'
                . '<span class="ts-mono ts-muted" data-new-target></span>'
                . '<span class="ts-config-tools">'
                    . '<button type="button" class="ts-btn ts-btn-icon ts-btn-danger" data-drop-new title="Remove this new entry"' . $disabled . '>&times;</button>'
                . '</span>'
            . '</summary>'
            . '<div class="ts-config-body">'
                . $input('Name', 120)
                . $select('Type', TemplateEditor::TYPES, 'Path')
                . $input('Target', 200)
                . $input('Mode', 20, false, ['Path', 'Port', 'Device'])
                . $input('Default', 500)
                . $select('Display', TemplateEditor::DISPLAYS, 'always')
                . $select('Required', TemplateEditor::BOOLEANS, 'false')
                . $select('Mask', TemplateEditor::BOOLEANS, 'false', ['Variable'])
                . $input('Description', 200, true)
            . '</div></details></template>';
    }
    /**
     * Add Template: choose a way in, then do only that thing.
     *
     * The page used to show every input at once — a Compose file, an XML file,
     * a filename box and the source editor — in collapsible panels of unequal
     * weight. That read as one long form and made the actual choice ("which of
     * these am I doing?") invisible.
     *
     * So `view=new` is a chooser and nothing else. Each card links to the same
     * view with a `mode`, and every mode renders its own panel with a single
     * back link to the chooser. Nothing is hidden behind JavaScript: the chooser
     * and the Compose/XML/Manual panels are server-rendered links and forms, so
     * the page degrades to plain navigation without a script.
     */
    private static function newView(array $get, ?string $csrf, \TemplateStudio\Fs\FilesystemAdapter $fs, ?TemplateCatalog $catalog = null): string
    {
        $mode = (string)($get['mode'] ?? '');
        if (!in_array($mode, self::ADD_MODES, true)) {
            return self::addChooserView($csrf);
        }

        return match ($mode) {
            'compose'  => self::addComposeView($get, $csrf, $fs),
            'xml'      => self::addXmlView($get, $csrf, $fs),
            'zip'      => self::addZipView($get, $csrf),
            'git'      => self::addGitView($get, $csrf),
            default    => self::addManualView($get, $csrf, $fs, $catalog),
        };
    }

    /** The five ways a template can enter the folder. One list, used everywhere. */
    public const ADD_MODES = ['compose', 'xml', 'zip', 'git', 'manual'];

    /** Back link to the chooser, rendered at the top of every mode panel. */
    private static function addBackLink(): string
    {
        return '<p class="ts-breadcrumb"><a class="ts-link" href="' . self::url(['view' => 'new']) . '">&larr; Add Template</a></p>';
    }

    private static function addModeHeader(string $title, string $purpose): string
    {
        return self::addBackLink()
            . '<h2 class="ts-title">' . self::esc($title) . '</h2>'
            . '<p class="ts-muted">' . $purpose . '</p>';
    }

    /**
     * The chooser.
     *
     * Five cards, each an icon + title + one sentence. Descriptions say what the
     * *outcome* is, not how it works internally: a user does not need to know
     * that Git is cloned shallowly or that a ZIP is reduced to its XML entries.
     */
    private static function addChooserView(?string $csrf): string
    {
        // Ordered by what a user most often wants, not by when the mode was
        // built: writing a template from scratch and importing one file are
        // everyday actions, cloning a repository is not.
        $modes = [
            [
                'mode'  => 'manual',
                'icon'  => '&#9998;',
                'title' => 'Create Manually',
                'text'  => 'Start from a blank template and fill in the editor.',
            ],
            [
                'mode'  => 'xml',
                'icon'  => '&#128196;',
                'title' => 'Import an existing template',
                'text'  => 'Open one existing Unraid XML file in the editor.',
            ],
            [
                'mode'  => 'compose',
                'icon'  => '&#128230;',
                'title' => 'Import Docker Compose',
                'text'  => 'Import one or more services from a Docker Compose file.',
            ],
            [
                'mode'  => 'zip',
                'icon'  => '&#128476;',
                'title' => 'Import from ZIP',
                'text'  => 'Import multiple Unraid XML templates from a ZIP archive.',
            ],
            [
                'mode'  => 'git',
                'icon'  => '&#128279;',
                'title' => 'Import from Git Repository',
                'text'  => 'Clone a Git repository and select XML templates to import.',
            ],
        ];

        $html = '<section class="ts-section">'
            . '<p class="ts-breadcrumb"><a class="ts-link" href="' . self::url(['view' => 'list']) . '">&larr; All templates</a></p>'
            . '<h2 class="ts-title">Add Template</h2>'
            . '<p class="ts-muted">Choose how the template should be created. Every option ends in the same place: '
            . 'a validated <code>.xml</code> file in the user template directory.</p>';

        if ($csrf === null) {
            $html .= '<p class="ts-note ts-note-warn">No CSRF token was found, so creating and importing are disabled on this page.</p>';
        }

        $html .= '<div class="ts-mode-grid">';
        foreach ($modes as $mode) {
            $html .= '<a class="ts-mode-card" href="' . self::esc(self::url(['view' => 'new', 'mode' => $mode['mode']])) . '">'
                . '<span class="ts-mode-icon" aria-hidden="true">' . $mode['icon'] . '</span>'
                . '<span class="ts-mode-title">' . self::esc($mode['title']) . '</span>'
                . '<span class="ts-mode-text">' . self::esc($mode['text']) . '</span>'
                . '</a>';
        }
        $html .= '</div>'
            . '<p class="ts-muted">Nothing here starts or changes a Docker container. '
            . 'A template is a file that Unraid\'s Add Container form reads.</p>'
            . '</section>';

        return $html;
    }

    /**
     * Import Docker Compose.
     *
     * Behaviour is unchanged from the previous New-template page: the file is
     * read in the browser, sent to `compose-preview`, and each chosen service is
     * written as its own template. The service fan-out is deliberately NOT
     * routed through the import pipeline — a Compose file produces generated
     * XML rather than carrying existing files, and funnelling it through an
     * import path would have meant inventing a filename for each service twice.
     */
    private static function addComposeView(array $get, ?string $csrf, \TemplateStudio\Fs\FilesystemAdapter $fs): string
    {
        $disabled = $csrf === null ? ' disabled' : '';

        return '<section class="ts-section">'
            . self::addModeHeader(
                'Import Docker Compose',
                'Each selected service becomes a separate XML template. Dependencies and unsupported options are '
                . 'listed in the preview and are not transferred. Nothing is written until you choose the services to create.'
            )
            . '<div class="ts-panel-body">'
            . '<label class="ts-label" for="ts-compose-file">Compose YAML</label>'
            . '<input id="ts-compose-file" class="ts-file" type="file" accept=".yml,.yaml,text/yaml,application/yaml"' . $disabled . '>'
            . '<label class="ts-label" for="ts-compose-prefix">Filename prefix</label>'
            . '<input id="ts-compose-prefix" class="ts-input" type="text" maxlength="28" value="compose"' . $disabled . '>'
            . '<p class="ts-muted">Each generated file is named <code>&lt;prefix&gt;-&lt;service&gt;.xml</code>.</p>'
            . '<div class="ts-actions"><button class="ts-btn" type="button" data-action="compose-preview"' . $disabled . '>Preview services</button></div>'
            . '<div data-compose-results aria-live="polite"></div>'
            . '</div>'
            . '</section>';
    }

    /**
     * Import a single .xml file.
     *
     * The file never leaves the browser until Create: it is read into the
     * source editor, edited if the user wants, and validated on the server.
     */
    private static function addXmlView(array $get, ?string $csrf, \TemplateStudio\Fs\FilesystemAdapter $fs): string
    {
        $disabled = $csrf === null ? ' disabled' : '';

        return '<section class="ts-section">'
            . self::addModeHeader(
                'Import an existing template',
                'Choose an <code>.xml</code> file. It is read in your browser and placed into the editor below; '
                . 'nothing is written until you press Create, and it is validated on the server first.'
            )
            . '<div class="ts-panel-body">'
            . '<label class="ts-label" for="ts-import">Template file</label>'
            . '<input id="ts-import" class="ts-file" type="file" accept=".xml,application/xml,text/xml"' . $disabled . '>'
            . '</div>'
            . self::createForm($csrf, $fs, 'xml')
            . '</section>';
    }

    /**
     * Import from a ZIP archive.
     *
     * Three steps in one panel, in the order the server performs them: choose a
     * file, analyse it (parses and validates every XML entry, and checks each
     * name against the local folder), then import the chosen entries.
     *
     * The archive is posted base64 rather than uploaded as a file, because the
     * device's `upload_max_filesize` is 2 MiB — a bundle of ten templates with
     * real Overviews exceeds that, and a 500 was the result. base64 fits inside
     * `post_max_size` and costs one third more bytes on a LAN.
     */
    private static function addZipView(array $get, ?string $csrf): string
    {
        $disabled = $csrf === null ? ' disabled' : '';
        $maxEntries = \TemplateStudio\Import\ZipCodec::MAX_ENTRIES;
        $maxArchive = \TemplateStudio\Import\ZipCodec::describe(\TemplateStudio\Import\ZipCodec::MAX_ARCHIVE_BYTES);
        $maxTotal   = \TemplateStudio\Import\ZipCodec::describe(\TemplateStudio\Import\ZipCodec::MAX_TOTAL_BYTES);

        return '<section class="ts-section">'
            . self::addModeHeader(
                'Import from ZIP',
                'An archive is read for its <code>.xml</code> files only; anything else in it is reported and ignored. '
                . 'A name that already exists is never overwritten without choosing Replace, and Replace keeps a backup.'
            )
            . '<div class="ts-panel-body">'
            . '<label class="ts-label" for="ts-zip-file">ZIP archive</label>'
            . '<div class="ts-inline-row">'
            . '<input id="ts-zip-file" class="ts-file" type="file" accept=".zip,application/zip"' . $disabled . '>'
            . '<button class="ts-btn" type="button" data-action="zip-analyse"' . $disabled . '>Analyse</button>'
            . '</div>'
            . '<p class="ts-muted">At most ' . (int)$maxEntries . ' entries, ' . $maxTotal . ' unpacked, '
            . $maxArchive . ' as an archive. Only <code>.xml</code> files are imported.</p>'
            . '</div>'
            . '<div data-import-plan="zip" aria-live="polite"></div>'
            . '<div class="ts-actions">'
            . '<button class="ts-btn ts-btn-primary" type="button" data-action="zip-import" hidden' . $disabled . '>Import selected</button>'
            . '</div>'
            . '</section>';
    }

    /**
     * Import from a Git repository.
     *
     * Clone, scan, choose, import, forget. There is no saved configuration and
     * no repository list: the URL is used once and the clone is deleted once
     * the chosen files have been copied into the template folder.
     *
     * The token field is optional and starts empty. A blank value means
     * anonymous access — it is never remembered, so there is nothing to leak
     * from flash and nothing to "forget" later.
     */
    private static function addGitView(array $get, ?string $csrf): string
    {
        $disabled = $csrf === null ? ' disabled' : '';
        $maxDepth = (int)\TemplateStudio\Import\PathScanner::MAX_DEPTH;

        return '<section class="ts-section">'
            . self::addModeHeader(
                'Import from Git Repository',
                'The repository is cloned read-only into a temporary folder, its XML templates are listed, and the '
                . 'folder is deleted once you have imported what you chose. Nothing is pushed, and no configuration is saved.'
            )
            . '<div class="ts-panel-body">'
            . '<div class="ts-field-grid">'
            . '<label class="ts-field-block"><span class="ts-field-head">Repository URL</span>'
            . '<input id="ts-git-url" class="ts-input" type="url" maxlength="2048"' . $disabled . '>'
            . '<span class="ts-field-help">Any host that serves Git over https: GitHub, GitLab, Gitea, Forgejo. Read-only.</span></label>'
            . '<label class="ts-field-block"><span class="ts-field-head">Branch</span>'
            . '<input id="ts-git-branch" class="ts-input" type="text" maxlength="200"' . $disabled . '>'
            . '<span class="ts-field-help">Leave empty for the repository&rsquo;s default branch.</span></label>'
            . '<label class="ts-field-block"><span class="ts-field-head">Folder (optional)</span>'
            . '<input id="ts-git-path" class="ts-input" type="text" maxlength="300"' . $disabled . '>'
            . '<span class="ts-field-help">Only look inside this folder. Empty scans from the repository root.</span></label>'
            . '<label class="ts-field-block"><span class="ts-field-head">Access token (private repositories)</span>'
            . '<input id="ts-git-token" class="ts-input" type="password" autocomplete="off" maxlength="512"' . $disabled . '>'
            . '<span class="ts-field-help">Used for this clone only, never stored and never logged. Read access is enough.</span></label>'
            . '</div>'
            . '<p class="ts-muted">Up to ' . $maxDepth . ' folder levels below the clone root are scanned for <code>.xml</code> files. '
            . 'Nothing in the repository is executed.</p>'
            . '<div class="ts-actions">'
            . '<button class="ts-btn" type="button" data-action="git-clone"' . $disabled . '>Clone and scan</button>'
            . '<button class="ts-btn" type="button" data-action="git-cancel" hidden' . $disabled . '>Discard clone</button>'
            . '</div>'
            . '</div>'
            . '<div data-import-plan="git" aria-live="polite"></div>'
            . '<div class="ts-actions">'
            . '<button class="ts-btn ts-btn-primary" type="button" data-action="git-import" hidden' . $disabled . '>Import selected</button>'
            . '</div>'
            . '</section>';
    }

    /**
     * Create Manually.
     *
     * This is the Edit page's editor, opened on a blank template: the same field
     * panel, the same Config cards, the same source area. Only three things
     * differ, and they are all about identity rather than about editing — the
     * filename is an input instead of a heading, the primary button creates
     * instead of saving, and the revision is absent because there is nothing to
     * protect yet.
     */
    private static function addManualView(array $get, ?string $csrf, \TemplateStudio\Fs\FilesystemAdapter $fs, ?TemplateCatalog $catalog): string
    {
        return '<section class="ts-section">'
            . self::addModeHeader(
                'Create Manually',
                'A new template starts from the same editor the Edit page uses. Fields and Config entries are '
                . 'written when you press Create; the XML preview shows exactly what will be saved.'
            )
            . self::createForm($csrf, $fs, 'manual')
            . '</section>';
    }

    /**
     * The create form, shared by the XML import and the manual mode.
     *
     * `$source` only decides whether the file picker is offered above it. The
     * form itself — filename, field editor, Config cards, source area, buttons —
     * is one implementation, and its markup matches the Edit page's so the
     * change-set code in app.js works unchanged.
     */
    private static function createForm(?string $csrf, \TemplateStudio\Fs\FilesystemAdapter $fs, string $source): string
    {
        $disabled = $csrf === null ? ' disabled' : '';
        $settings = (new SettingsStore($fs))->get();
        $starter  = self::starterXml($settings['defaultAppdataPath']);

        // Parse the starter so the field panel shows real, editable values
        // rather than an empty form the user would have to retype. A starter
        // that fails to parse is not fatal: the source area still carries it.
        $doc = null;
        try {
            $doc = (new \TemplateStudio\Domain\TemplateParser())->parseString($starter, 'my-container.xml');
        } catch (\Throwable) {
            $doc = null;
        }

        $html = '<form id="ts-new" class="ts-editor" method="post" action="" data-source="' . self::esc($source) . '">'
            . '<label class="ts-label" for="ts-filename">Filename</label>'
            . '<input id="ts-filename" class="ts-input ts-filename" type="text" name="filename" value="my-container.xml" maxlength="68" '
            . 'pattern="[A-Za-z0-9][A-Za-z0-9._ -]*\.xml" required' . $disabled . '>'
            . '<p class="ts-muted">One file name ending in .xml. Use my-&lt;something&gt;.xml to match '
            . 'Unraid\'s convention for user templates.</p>';

        if ($doc !== null) {
            // The field panel is rendered with the same builder as Edit. Its own
            // Preview/Apply buttons are hidden on this page by the
            // `data-mode="create"` styling below, because Create is the single
            // action here.
            $html .= self::fieldEditor([
                'id'       => '',
                'doc'      => $doc,
                'writable' => $csrf !== null,
                'csrf'     => $csrf,
                'mode'     => 'create',
            ]);
        }

        $html .= '<label class="ts-label" for="ts-new-xml">Source XML</label>'
            . '<p class="ts-muted">Editing the source keeps unknown elements, comments and namespaces. '
            . 'Changes are validated on the server before anything is written.</p>'
            . XmlView::editor('xml', $starter, 'ts-new-xml', '', self::rowsFor($starter), '', $csrf === null)
            . '<div class="ts-actions">'
            . '<button class="ts-btn" type="button" data-action="format-xml" data-form="ts-new"' . $disabled . '>Format</button>'
            . '<button class="ts-btn" type="button" data-action="create-preview"' . $disabled . '>Preview</button>'
            . '</div>'
            . '<div id="ts-flash-editor" class="ts-flash ts-flash-local" role="status" aria-live="polite"></div>'
            . '<div class="ts-actions">'
            . '<button class="ts-btn ts-btn-primary" type="button" data-action="create"' . $disabled . '>Create</button>'
            . '<a class="ts-btn" href="' . self::url(['view' => 'new']) . '">Cancel</a>'
            . '</div>'
            . '</form>';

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
        return '<section class="ts-section"><p><a class="ts-link" href="' . self::url(['view' => 'list']) . '">&larr; Back to templates</a></p>'
            . $html . '</section>';
    }

    /* ---------- shell ---------- */

    private static function shell(string $body, ?string $csrf, string $view): string
    {
        $html  = '<div id="ts-app" class="ts" data-csrf="' . self::esc($csrf ?? '') . '" data-api="' . self::esc(Config::API_PATH) . '">';
        $html .= '<header class="ts-head">';
        $html .= '<h1 class="ts-h1">Template Studio</h1>';
        $html .= '<nav class="ts-nav">'
            . '<a href="' . self::url(['view' => 'list']) . '" class="' . ($view === 'list' || $view === 'edit' ? 'is-active' : '') . '">Templates</a>'
            . '<a href="' . self::url(['view' => 'diagnostics']) . '" class="' . ($view === 'diagnostics' ? 'is-active' : '') . '">Diagnostics</a>'
            . '<a href="' . self::url(['view' => 'settings']) . '" class="' . ($view === 'settings' ? 'is-active' : '') . '">Settings</a>'
            . '</nav>';
        $html .= '</header>';
        $html .= '<div id="ts-flash" class="ts-flash" role="status" aria-live="polite"></div>';
        $html .= '<noscript><p class="ts-note ts-note-warn">JavaScript is disabled. The list and XML source are visible, but saving, duplicating and deleting require JavaScript.</p></noscript>';
        $html .= $body;
        $html .= self::confirmDialog();
        $html .= self::previewDialog();
        $html .= self::renameDialog();
        $html .= self::sourcePreviewDialog();
        $html .= self::diffDialog();
        $html .= '</div>';

        // Unraid nginx serves plugin CSS/JS directly, compresses them, and
        // caches URLs carrying `v=` indefinitely. Content hashes invalidate
        // those cached URLs whenever either source asset changes.
        $cssPath = __DIR__ . '/../../assets/css/app.css';
        $jsPath  = __DIR__ . '/../../assets/js/app.js';
        $cssHash = is_file($cssPath) ? @hash_file('sha256', $cssPath) : false;
        $jsHash  = is_file($jsPath) ? @hash_file('sha256', $jsPath) : false;
        if (is_string($cssHash)) {
            $html .= '<link rel="stylesheet" href="' . Config::ASSET_PATH . '/css/app.css?v=' . substr($cssHash, 0, 16) . '">';
        }
        if (is_string($jsHash)) {
            $html .= '<script defer src="' . Config::ASSET_PATH . '/js/app.js?v=' . substr($jsHash, 0, 16) . '"></script>';
        }
        return $html;
    }

    private static function errorPanel(string $code, string $message): string
    {
        return '<section class="ts-section"><div class="ts-error"><p class="ts-error-title">'
            . self::esc($message) . '</p><p class="ts-muted">Error code: <code>' . self::esc($code) . '</code></p>'
            . '<p><a class="ts-link" href="' . self::url(['view' => 'list']) . '">&larr; All templates</a></p></div></section>';
    }

    /**
     * In-page confirmation dialog.
     *
     * Not window.confirm(): that is a browser modal, ignores the WebGUI theme,
     * blocks the page and cannot be styled. This is a native <dialog>, still a
     * child of the page, so the look matches the rest of the UI.
     *
     * `<form method="dialog">` closes the element on click and sets
     * `returnValue` to the button's `value`, so the handlers need no plumbing.
     */
    private static function confirmDialog(): string
    {
        return '<dialog id="ts-dialog" class="ts-dialog">'
            . '<form method="dialog" class="ts-dialog-form">'
            . '<h3 class="ts-dialog-title" data-dialog-title>Confirm</h3>'
            . '<p class="ts-dialog-body" data-dialog-body></p>'
            . '<div class="ts-actions">'
            . '<button class="ts-btn" value="cancel" data-dialog-cancel>Cancel</button>'
            . '<button class="ts-btn ts-btn-primary" value="ok" data-dialog-ok>Confirm</button>'
            . '</div>'
            . '</form></dialog>';
    }

    /**
     * Preview dialog.
     *
     * Lives in the shell rather than inside the fields form because a second
     * <form> cannot be nested in the first one: the browser would silently drop
     * it. Same native <dialog> mechanism as the confirmation, so it is in-page,
     * themed and dismissible with Escape; the width is capped so a long Config
     * list scrolls inside the box instead of stretching the window.
     */
    private static function previewDialog(): string
    {
        return '<dialog id="ts-preview-dialog" class="ts-dialog ts-dialog-wide">'
            . '<form method="dialog" class="ts-dialog-form ts-preview-form">'
            . '<h3 class="ts-dialog-title">Preview · nothing is written</h3>'
            . '<p class="ts-dialog-body ts-preview-status" data-preview-status></p>'
            . '<ul class="ts-preview-issues" data-preview-issues hidden></ul>'
            // Same structure as the source editor, so a preview and the editor
            // cannot disagree about indentation, gutter width or scrolling.
            . XmlView::block('', 'ts-xmlbox-preview', true)
            . '<div class="ts-actions">'
            . '<button class="ts-btn" value="close" data-preview-close>Close</button>'
            . '</div>'
            . '</form></dialog>';
    }

    /**
     * Duplicate dialog: the copy's container <Name> is editable before it is
     * written. Uses a native <dialog> so the name can be typed in-page instead
     * of a browser prompt(); the filename still derives from the original.
     */
    private static function renameDialog(): string
    {
        return '<dialog id="ts-rename-dialog" class="ts-dialog">'
            . '<form method="dialog" class="ts-dialog-form">'
            . '<h3 class="ts-dialog-title">Duplicate template</h3>'
            . '<p class="ts-dialog-body">The copy gets a new filename. Set the container name it should show in the list (and in Docker).</p>'
            . '<label class="ts-label" for="ts-rename-name">Container name</label>'
            . '<input id="ts-rename-name" class="ts-input" type="text" name="ts-rename-name" maxlength="200" value="" spellcheck="false">'
            . '<div class="ts-actions">'
            . '<button class="ts-btn" value="cancel" data-rename-cancel>Cancel</button>'
            . '<button class="ts-btn ts-btn-primary" value="ok" data-rename-ok>Duplicate</button>'
            . '</div>'
            . '</form></dialog>';
    }

    /**
     * Source preview dialog: what the Source XML textarea would become on save,
     * re-parsed and re-indented by the server, plus the validation result.
     * Lives in the shell (like the field preview) because the source <form>
     * cannot nest a second form.
     *
     * The XML is shown with a line-number gutter: a preview is where a finding
     * like "duplicate-config-name on line 7" is read, and without numbers the
     * reader has to count lines by hand.
     */
    private static function sourcePreviewDialog(): string
    {
        return '<dialog id="ts-source-preview-dialog" class="ts-dialog ts-dialog-wide">'
            . '<form method="dialog" class="ts-dialog-form ts-preview-form">'
            . '<h3 class="ts-dialog-title">Preview · Source XML</h3>'
            . '<p class="ts-dialog-body ts-preview-status" data-source-preview-status></p>'
            . '<ul class="ts-preview-issues" data-source-preview-issues hidden></ul>'
            . XmlView::block('', 'ts-xmlbox-preview', true)
            . '<div class="ts-actions">'
            . '<button class="ts-btn" value="close" data-source-preview-close>Close</button>'
            . '</div>'
            . '</form></dialog>';
    }

    private static function diffDialog(): string
    {
        return '<dialog id="ts-diff-dialog" class="ts-dialog ts-dialog-wide">'
            . '<form method="dialog" class="ts-dialog-form ts-preview-form">'
            . '<h3 class="ts-dialog-title" data-diff-title>Compare</h3>'
            . '<p class="ts-dialog-body" data-diff-status></p>'
            // Same frame as every other XML block: one scroll box, a sticky
            // gutter, and a <pre> as wide as its longest line. A diff whose long
            // lines were clipped by the dialog could not show the change.
            . XmlView::block('', 'ts-xmlbox-preview ts-xmlbox-diff', true)
            . '<div class="ts-actions"><button class="ts-btn" value="close">Close</button></div>'
            . '</form></dialog>';
    }

    /**
     *
     * Only known keys are rendered, and the text is fixed: the query string is
     * user input, so it never reaches the HTML directly.
     */
    private static function noticeBanner(array $get): string
    {
        $messages = [
            'saved'         => 'Saved. The previous version is kept under Backups.',
            'applied'       => 'Fields saved. The previous version is kept under Backups.',
            'restored'      => 'Backup restored. The version it replaced was backed up first.',
            'backupdeleted' => 'Backup deleted. The template itself was not touched.',
            'backupcreated' => 'Manual backup created.',
            'backuplocked' => 'Backup protected from automatic cleanup.',
            'backupunlocked' => 'Backup protection removed.',
            'purged'        => 'Deleted template forgotten. Its backups were removed from flash.',
            'purgeddata'    => 'Plugin data cleared. Backups, the operation log and local settings were removed from flash.',
        ];
        $notice = (string)($get['notice'] ?? '');
        if ($notice === 'imported') {
            // The count is a number the script puts in the URL after an import.
            // Clamped, never echoed as given: the query string is user input.
            $count = max(0, min(999, (int)($get['count'] ?? 0)));
            return '<p class="ts-note ts-note-ok" role="status">'
                . self::esc($count > 0 ? $count . ' template(s) imported.' : 'Import finished.')
                . ' The archive you uploaded was released.</p>';
        }
        if (!isset($messages[$notice])) {
            return '';
        }
        return '<p class="ts-note ts-note-ok" role="status">' . self::esc($messages[$notice]) . '</p>';
    }

    /* ---------- helpers ---------- */

    private static function esc(?string $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Absolute URL for one of our own views.
     *
     * Never emit a query-only href ("?view=list"): Unraid's global link guard
     * cannot parse it with `new URL()` and offers it as an external link,
     * which opens a new window after a confirmation dialog. A leading "/"
     * makes the guard return early and the browser navigates in place.
     */
    private static function url(array $params): string
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
        }
        return Config::PAGE_PATH . '?' . implode('&', $pairs);
    }

    /**
     * Download URL for the byte-exact source of one template.
     *
     * Must not point at the page: that URL is rendered through template.php and
     * the browser would receive an HTML page instead of the file, and
     * Content-Disposition could not be set at all (headers already sent).
     */
    private static function exportUrl(string $id): string
    {
        return Config::API_PATH . '?action=export&id=' . rawurlencode($id);
    }

    private static function statusClass(string $status): string
    {
        return match ($status) {
            'ok'                 => 'ok',
            'invalid', 'empty'   => 'bad',
            default              => 'warn',
        };
    }

    /**
     * Timestamps are stored as UTC ISO-8601 (audit log, file mtimes) and shown
     * in the server's own timezone: Unraid's prepend calls
     * date_default_timezone_set() from /etc/localtime, so date() already speaks
     * the timezone Settings → Date and Time shows. Labelling the output "UTC"
     * while the server is set to anything else made every time look wrong.
     */
    private static function formatIso(string $iso): string
    {
        if ($iso === '') {
            return '';
        }
        $stamp = strtotime($iso);
        return $stamp === false ? $iso : date('Y-m-d H:i', $stamp);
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
