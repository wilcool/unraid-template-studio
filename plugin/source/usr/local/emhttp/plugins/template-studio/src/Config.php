<?php
declare(strict_types=1);
/*
 * Fixed server-side paths and limits.
 *
 * Nothing here is derived from browser input: the roots are constants, and
 * every service receives its roots through its constructor so tests can point
 * them at a temporary directory without weakening production defaults
 * (AGENTS.md rule 3, SECURITY.md §3).
 */

namespace TemplateStudio;

final class Config
{
    /** Read/write root: the only directory this plugin may modify. */
    public const USER_DIR = '/boot/config/plugins/dockerMan/templates-user';

    /** Read-only root: dockerMan's downloaded/default templates. */
    public const SYSTEM_DIR = '/boot/config/plugins/dockerMan/templates';

    /** Plugin data root (settings, backups, logs). Never the runtime dir. */
    public const PLUGIN_DIR = '/boot/config/plugins/template-studio';

    /**
     * Absolute WebGUI path of this plugin's page.
     *
     * Every internal link must start with "/". Unraid installs a global click
     * handler on `a` (dynamix/include/DefaultPageLayout/BodyInlineJS.php) that
     * runs `new URL(href)`; a query-only href such as "?view=list" throws
     * there, falls through the "internal link starts with /" escape, and is
     * treated as an external link: sweet-alert, then window.open. Users see a
     * "popup window" instead of an in-page navigation.
     */
    public const PAGE_PATH = '/Tools/TemplateStudio';

    /**
     * Absolute WebGUI path of the JSON/export endpoint.
     *
     * The page URL cannot carry the API. nginx routes every "/Xxx/..." request
     * to webGui/template.php (`try_files $uri /webGui/template.php`), and that
     * script emits the whole page layout before the body is evaluated, so a
     * JSON envelope would arrive wrapped in an HTML document and
     * `response.json()` would fail on every call. A real .php file is handed
     * straight to php-fpm with no layout, so the envelope is the entire body.
     * Verified on 7.4.1.
     */
    public const API_PATH = '/plugins/template-studio/api.php';

    /** Same-origin path served as static files by the Unraid WebGUI nginx. */
    public const ASSET_PATH = '/plugins/template-studio/assets';

    /** Hard cap for reading/parsing a template. Real files are a few KB. */
    public const MAX_TEMPLATE_BYTES = 2097152; // 2 MiB

    /** Rows per page for the template list and the activity panel. */
    public const PAGE_SIZE = 20;

    /** Rows per page for the activity and recovery panels (smaller, scannable). */
    public const PANEL_PAGE_SIZE = 10;

    /** Guard against a pathological directory of templates. */
    public const MAX_CATALOG_FILES = 5000;

    /** Backup retention defaults (flash is FAT32: bytes matter). */
    public const BACKUP_VERSIONS_PER_TEMPLATE = 20;
    public const BACKUP_DAYS = 30;
    public const BACKUP_BYTES_TOTAL = 16777216; // 16 MiB

    /** Operation log is size-capped and rotated, never unbounded. */
    public const MAX_LOG_BYTES = 262144; // 256 KiB

    /** Hard cap on an incoming request body (urlencoded XML + overhead). */
    public const MAX_REQUEST_BYTES = 4194304; // 4 MiB

    /** Origins allowed by the filesystem policy. */
    public const ORIGIN_USER = 'user';
    public const ORIGIN_SYSTEM = 'system';

    /**
     * Fixed-name files this plugin may read or write under PLUGIN_DIR.
     *
     * One list, checked by FilesystemAdapter before any settings read/write and
     * by PluginDataPurger when clearing them, so a new settings file cannot be
     * added in one place and forgotten in the other. Never derived from a
     * browser value: these are literals matched by exact string.
     *
     * There is no repository configuration file any more: a Git import clones
     * into a temporary workspace and keeps no state, so there is no credential
     * on flash to protect or to purge.
     */
    public const SETTING_FILES = [
        'validation-settings.json',
        'settings.json',
    ];

    /**
     * Legacy name kept so a stored `repository.json` from an earlier build is
     * still removable by the purge path.
     *
     * Phase 4 originally persisted a GitHub token here. That feature was
     * withdrawn, and a file the plugin no longer reads must not be left behind
     * holding a credential the user cannot see or delete from the UI.
     */
    public const LEGACY_SETTING_FILES = [
        'repository.json',
    ];

    /**
     * Legacy plugin-data subdirectory that held disposable repository snapshots.
     *
     * Nothing writes here any more — a Git import clones into a system temp
     * workspace and keeps no snapshot — but a server that ran an earlier build
     * still has the directory, and "clear plugin data" must remove it or it
     * lingers with a listing of someone's repository inside.
     */
    public const CACHE_DIR = 'cache';
}

/*
 * Legacy global constants used by the Phase 0 diagnostics page and tests.
 * Defined defensively so including Config.php twice is harmless.
 */
if (!defined('TS_USER_DIR')) {
    define('TS_USER_DIR', Config::USER_DIR);
}
if (!defined('TS_SYSTEM_DIR')) {
    define('TS_SYSTEM_DIR', Config::SYSTEM_DIR);
}
if (!defined('TS_MAX_TEMPLATE_BYTES')) {
    define('TS_MAX_TEMPLATE_BYTES', Config::MAX_TEMPLATE_BYTES);
}
