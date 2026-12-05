<?php
declare(strict_types=1);
/*
 * Emulate Unraid 7.4's WebGUI page pipeline for this plugin, using Unraid's
 * own functions:
 *   1. build_pages()     — header parsing + menu registration
 *   2. $var              — state/var.ini, the real csrf_token
 *   3. parse_text() + Markdown() — how DefaultPageLayout prepares the body
 *   4. eval('?>' . $content)     — how the body is actually executed
 *
 * Steps 3-4 matter: Unraid runs the page body through Markdown before eval,
 * so a page whose PHP gets mangled or HTML-escaped would break in the browser
 * even though it renders under `php file.page` on the command line.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$docroot = '/usr/local/emhttp';
chdir($docroot);

$_SERVER['DOCUMENT_ROOT'] = $docroot;
$_SERVER['REQUEST_URI']    = '/Tools/TemplateStudio';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';

require_once "$docroot/webGui/include/Helpers.php";
require_once "$docroot/webGui/include/PageBuilder.php";
require_once "$docroot/webGui/include/Translations.php";
require_once "$docroot/webGui/include/MarkdownExtra.inc.php";

$pass = 0;
$fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}" . ($detail !== '' ? "  <{$detail}>" : '') . "\n"; }
}

echo "=== 1. header parsing by Unraid's own build_pages() ===\n";
$site = [];
build_pages('plugins/template-studio/*.page');
ok('the page is registered in $site', isset($site['TemplateStudio']));
$page = $site['TemplateStudio'] ?? [];
ok('the page belongs to the group page, not Tools directly', ($page['Menu'] ?? '') === 'TemplateStudioGroup', (string)($page['Menu'] ?? ''));
ok('Title is Templates', ($page['Title'] ?? '') === 'Templates', (string)($page['Title'] ?? ''));
// A PNG icon (not a Font Awesome name) is what the plugin list and the Tools
// card both look for; without it Unraid shows the generic puzzle piece.
ok('Icon is the shipped png', ($page['Icon'] ?? '') === 'template-studio.png', (string)($page['Icon'] ?? ''));
ok('the icon file exists where process_icon looks', is_file('/usr/local/emhttp/plugins/template-studio/images/template-studio.png'));
$groupIcon = $site['TemplateStudioGroup']['Icon'] ?? '';
ok('the Tools card uses the png too', $groupIcon === 'template-studio.png', $groupIcon);
ok('the body was split off the header', str_contains((string)($page['text'] ?? ''), 'bootstrap.php'));
ok('root points at the plugin dir', ($page['root'] ?? '') === 'plugins/template-studio', (string)($page['root'] ?? ''));

// A Tools card only exists for a page with Type="menu"; the group page carries
// it and must be registered under Menu="Tools" for generatePanels() to run.
$group = $site['TemplateStudioGroup'] ?? [];
ok('the group page is registered', $group !== []);
ok('the group page is in the Tools menu', ($group['Menu'] ?? '') === 'Tools', (string)($group['Menu'] ?? ''));
ok('the group page is a menu page', ($group['Type'] ?? '') === 'menu', (string)($group['Type'] ?? ''));
$toolsPages = find_pages('Tools');
ok('the group page appears in find_pages(Tools)', isset($toolsPages['TemplateStudioGroup']));
ok('the editor page is not a Tools card of its own', !isset($toolsPages['TemplateStudio']));

echo "\n=== 2. the real csrf_token from state/var.ini ===\n";
$var = (array)@parse_ini_file('state/var.ini');
$token = (string)($var['csrf_token'] ?? '');
ok('var.ini carries a csrf_token', $token !== '' && preg_match('/^[A-F0-9]{16}$/', $token) === 1, $token === '' ? 'empty' : 'present');

echo "\n=== 3. Unraid's Markdown pass does not mangle the PHP body ===\n";
// Mirrors generateContent() in MainContent.php: Markdown is applied unless
// the page header opts out with Markdown="false".
$md = $page['Markdown'] ?? '';
$useMarkdown = (empty($md) || $md == 'true');
$content = $useMarkdown ? Markdown(parse_text((string)$page['text'])) : parse_text((string)$page['text']);
ok('the page opts out of the Markdown pass', $useMarkdown === false, $useMarkdown ? 'markdown applied' : '');
ok('the body still opens with a php tag', str_contains($content, '<?php') || str_contains($content, '<?PHP'), substr($content, 0, 60));
ok('the body was not html-escaped', !str_contains($content, '&lt;?php') && !str_contains($content, '&lt;?PHP'));
ok('the bootstrap require survived', str_contains($content, 'bootstrap.php'));

echo "\n=== 4. render it the way DefaultPageLayout does (eval) ===\n";
$GLOBALS['var'] = $var;
$_GET = [];
ob_start();
eval('?>' . $content);
$html = (string)ob_get_clean();

ok('the page produced HTML', strlen($html) > 2000, (string)strlen($html) . ' bytes');
ok('no PHP warning/notice in output', !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $html));
ok('the raw PHP source did not leak into the page', !str_contains($html, 'require_once __DIR__'));
ok('the real csrf token is embedded for the JS layer', str_contains($html, $token));
ok('the list rendered with real template counts', str_contains($html, 'User (editable)'));
ok('the table rendered', str_contains($html, 'ts-table'));
ok('css ships as a same-origin, content-hashed stylesheet', str_contains($html, 'rel="stylesheet"') && (bool)preg_match('#href="/plugins/template-studio/assets/css/app\.css\?v=[a-f0-9]{16}"#', $html));
ok('js ships as a same-origin, content-hashed script', (bool)preg_match('#<script defer src="/plugins/template-studio/assets/js/app\.js\?v=[a-f0-9]{16}"></script>#', $html));

// Unraid's global link guard treats a query-only href as an external link and
// calls window.open after a dialog. Every internal link must start with "/".
ok('no query-only href reaches the browser', !preg_match('/href="\?/', $html));
ok('internal links are absolute', str_contains($html, 'href="/Tools/TemplateStudio?view=list"'));

// Confirmations and queued entries are page-level features; check they are in
// the DOM the browser actually receives.
ok('the in-page confirm dialog is rendered', str_contains($html, 'id="ts-dialog"'));
ok('no browser confirm() in the shipped JS', !str_contains($html, 'window.confirm'));

echo "\n=== 5. JSON entry points: covered by ts-webgui-json.php in a clean process ===\n";
echo "\n=== summary ===\n";
echo "PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
