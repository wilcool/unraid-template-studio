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

/*
 * Fixed, server-side roots. The browser never supplies a path.
 *   - USER root:   read/write, the only directory the plugin may modify.
 *   - SYSTEM root: read-only, dockerMan's downloaded/default templates.
 * Both are allowlisted; anything else is rejected.
 */
const TS_USER_DIR   = '/boot/config/plugins/dockerMan/templates-user';
const TS_SYSTEM_DIR = '/boot/config/plugins/dockerMan/templates';

/*
 * Hard cap on the bytes we are willing to read and parse. Real templates are
 * a few KB; anything far larger is treated as hostile input rather than being
 * loaded into memory (see SECURITY.md: enforce size limits).
 */
const TS_MAX_TEMPLATE_BYTES = 2097152; // 2 MiB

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

/**
 * Describe a fixed root. $writeAllowed is a policy decision, not a
 * filesystem probe: the system template directory stays read-only even
 * if the webGUI process happens to have write access to it.
 */
function ts_root_info(string $path, bool $writeAllowed): array
{
    return [
        'path'          => $path,
        'exists'        => is_dir($path),
        'readable'      => is_readable($path),
        'writable_fs'   => is_writable($path),
        'write_allowed' => $writeAllowed,
        'realpath_ok'   => realpath($path) !== false,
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

    // Reject oversized / non-regular files before reading anything.
    if (!is_file($path)) {
        $result['parse'] = 'not-a-file';
        return $result;
    }
    $size = @filesize($path);
    if ($size === false) {
        $result['parse'] = 'unreadable';
        return $result;
    }
    if ($size === 0) {
        $result['parse'] = 'empty';
        return $result;
    }
    if ($size > TS_MAX_TEMPLATE_BYTES) {
        $result['parse'] = 'too-large';
        return $result;
    }

    $xml = @file_get_contents($path);
    if ($xml === false) {
        $result['parse'] = 'unreadable';
        return $result;
    }

    // Strip a UTF-8 BOM: editors on Windows add one, and libxml then reports
    // "XML declaration allowed only at the start of the document". The raw
    // bytes are left untouched on disk; this only affects the parse.
    if (strncmp($xml, "\xEF\xBB\xBF", 3) === 0) {
        $xml = substr($xml, 3);
        $result['bom'] = true;
    }
    if (trim($xml) === '') {
        $result['parse'] = 'empty';
        return $result;
    }

    $old = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    // XXE hardening: LIBXML_NONET blocks network access; we deliberately do
    // NOT pass LIBXML_NOENT (entity substitution). On libxml >= 2.9 with
    // PHP 8+, external entity loading is disabled by default.
    try {
        $ok = $doc->loadXML($xml, LIBXML_NONET);
    } catch (ValueError $e) {
        // PHP 8 throws instead of returning false for an empty source string.
        $ok = false;
    }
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

/**
 * List and parse *.xml in one allowlisted root.
 * $origin is 'user' or 'system' and is attached to every row so the UI can
 * never confuse a system template with a user-managed one.
 */
function ts_scan_dir(string $path, string $origin): array
{
    $out = [];
    if (!is_dir($path) || !is_readable($path)) {
        return $out;
    }
    $entries = @scandir($path);
    if ($entries === false) {
        return $out;
    }
    foreach ($entries as $e) {
        if (substr($e, -4) !== '.xml') {
            continue;
        }
        $full = $path . '/' . $e;
        // Refuse symlinks: they can escape the allowlisted root.
        if (is_link($full)) {
            $out[] = [
                'file' => $e, 'parse' => 'symlink-skipped', 'root' => '',
                'configs' => 0, 'unknown_nodes' => 0, 'origin' => $origin,
            ];
            continue;
        }
        $row = ts_parse_template($full);
        $row['origin'] = $origin;
        $out[] = $row;
    }
    return $out;
}

/** User templates first, then read-only system templates. */
function ts_scan_templates(): array
{
    return array_merge(
        ts_scan_dir(TS_USER_DIR, 'user'),
        ts_scan_dir(TS_SYSTEM_DIR, 'system')
    );
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
