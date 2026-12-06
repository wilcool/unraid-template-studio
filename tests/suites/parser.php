<?php
declare(strict_types=1);
/*
 * Parser, serializer, validator: unknown-node preservation, Config dual form,
 * XXE non-resolution, round-trip model equality, profile behaviour.
 */

use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateSerializer;
use TemplateStudio\Domain\TemplateValidator;

$parser    = new TemplateParser();
$validator = new TemplateValidator();

// Logical filename => path. Fixtures are stored as `*.xml.fixture` so the CA
// submission scan does not read them as Docker templates; see TsTest::corpus().
$corpus = TsTest::corpus();

TsTest::section('parser: corpus');

$parseable = [];
foreach ($corpus as $name => $file) {
    if (str_contains($name, 'malformed')) {
        TsTest::throwsCode(
            $name . ' rejected as VALIDATION_FAILED',
            'VALIDATION_FAILED',
            fn() => $parser->parseFile($file, $name)
        );
        continue;
    }
    try {
        // Pass the logical name: the fixture on disk is `*.xml.fixture`, but
        // the document (and its model) should carry the template's real name.
        $doc = $parser->parseFile($file, $name);
        $parseable[$name] = $doc;
        TsTest::ok($name . ' parses', true);
    } catch (\Throwable $e) {
        TsTest::ok($name . ' parses', false, get_class($e) . ': ' . $e->getMessage());
    }
}

TsTest::eq('plex.xml has 14 Config entries', 14, $parseable['plex.xml']->configCount());
TsTest::eq('large-500-configs.xml has 500 Config entries', 500, $parseable['large-500-configs.xml']->configCount());
TsTest::eq('comments-namespaces.xml has 2 Config entries', 2, $parseable['comments-namespaces.xml']->configCount());

$plex = $parseable['plex.xml']->container();
TsTest::eq('container name extracted', 'binhex-plex', $plex['name']);
TsTest::eq('repository extracted', 'ghcr.io/binhex/arch-plex', $plex['repository']);
TsTest::eq('network extracted', 'host', $plex['network']);
TsTest::ok('category list preserved verbatim', str_contains($plex['category'], 'MediaApp:Video'));
TsTest::ok('webui token preserved', str_contains($plex['webui'], '[PORT:32400]'));

TsTest::section('parser: Config dual form (F1)');

$vals   = $parseable['config-text-values.xml'];
$byName = [];
foreach ($vals->configs() as $entry) {
    $byName[$entry->name] = $entry;
}
TsTest::ok('text-value Config keeps current value', ($byName['MASKED']->value ?? '') === 'sensitive-placeholder');
TsTest::ok('text-value Config keeps Default separately', ($byName['MASKED']->default ?? '') === 'sensitive-placeholder');
TsTest::ok('text-value Config flagged as text form', ($byName['MASKED']->hasTextValue ?? false) === true);
TsTest::ok('self-closing Config has no text form', ($parseable['empty-template.xml']->configs()[0]->hasTextValue ?? true) === false);
TsTest::ok('masked Config detected', ($byName['MASKED']->mask ?? false) === true);

$maskedWarnings = array_filter($vals->warnings(), static fn(array $w): bool => $w['code'] === 'masked-value-present:MASKED');
TsTest::ok('masked value reported as warning', count($maskedWarnings) === 1);
TsTest::ok(
    'masked warning never contains the value',
    !str_contains(json_encode(array_values($maskedWarnings)), 'sensitive-placeholder')
);

TsTest::section('parser: preservation metadata');

$comments = $parseable['comments-namespaces.xml'];
TsTest::ok('unknown element names collected', in_array('VendorData', $comments->unknownElements(), true));
TsTest::ok('unknown element warning emitted', count(array_filter(
    $comments->warnings(),
    static fn(array $w): bool => $w['code'] === 'unknown-element:VendorData'
)) === 1);

$unknown = $parseable['unknown-elements-attributes.xml'];
TsTest::ok('unknown attributes do not break parsing', $unknown->configCount() > 0);
TsTest::ok(
    'unknown Config attribute reported',
    count(array_filter(
        $unknown->warnings(),
        static fn(array $w): bool => str_starts_with($w['code'], 'config-unknown-attribute:')
    )) > 0
);

TsTest::ok('doctype template marked source-only', $parseable['xxe-probe.xml']->isSourceOnly());

TsTest::section('parser: hostile input');

TsTest::throwsCode('empty string rejected', 'VALIDATION_FAILED', fn() => $parser->parseString(''));
TsTest::throwsCode('whitespace-only rejected', 'VALIDATION_FAILED', fn() => $parser->parseString("  \n\t"));
TsTest::throwsCode(
    'non-Container root rejected',
    'VALIDATION_FAILED',
    fn() => $parser->parseString('<?xml version="1.0"?><Docker><Name>x</Name></Docker>')
);
TsTest::throwsCode(
    'oversized string rejected',
    'INVALID_REQUEST',
    fn() => $parser->parseString('<Container>' . str_repeat('x', \TemplateStudio\Config::MAX_TEMPLATE_BYTES + 8) . '</Container>')
);

// Stray text directly under <Container> (e.g. "<Name>x</Name>garbage") is
// well-formed XML but almost certainly a mistake; it must be surfaced, not
// silently carried through a save.
$stray = $parser->parseString('<?xml version="1.0"?><Container version="2"><Name>my-container</Name>garbage</Container>');
TsTest::ok(
    'stray text under Container reported as warning',
    count(array_filter(
        $stray->warnings(),
        static fn(array $w): bool => $w['code'] === 'stray-text-node'
    )) === 1
);
$clean = $parser->parseString('<?xml version="1.0"?><Container version="2"><Name>my-container</Name></Container>');
TsTest::ok(
    'indentation-only whitespace is not a stray-text warning',
    count(array_filter(
        $clean->warnings(),
        static fn(array $w): bool => $w['code'] === 'stray-text-node'
    )) === 0
);

$bom = $parser->parseString("\xEF\xBB\xBF" . '<?xml version="1.0"?><Container version="2"><Name>b</Name></Container>');
TsTest::eq('UTF-8 BOM tolerated', 'b', $bom->container()['name']);

// Unraid users label templates in their own language, so CJK names, full-width
// punctuation and emoji have to survive a save. A serializer that turned them
// into character references would still parse, but it would rewrite the file
// the user diffed in Git and change what Docker Manager shows.
$unicode = $parseable['non-ascii-unicode.xml'] ?? null;
TsTest::eq('non-ASCII container name survives parsing', '我的笔记 · 中文容器', $unicode?->container()['name'] ?? '');

$unicodeXml = $unicode === null ? '' : TemplateSerializer::toXml($unicode);
TsTest::ok(
    'non-ASCII text is written literally, not as character references',
    str_contains($unicodeXml, '我的笔记 · 中文容器') && !str_contains($unicodeXml, '&#25105;')
);
TsTest::ok('an emoji in Overview survives serialization', str_contains($unicodeXml, '🚀'));
TsTest::ok(
    'a multi-line description keeps both lines',
    str_contains($unicodeXml, '第一行') && str_contains($unicodeXml, '第二行')
);

$unicodeAgain = $unicode === null ? null : $parser->parseString($unicodeXml, 'non-ascii-unicode.xml');
$unicodeConfigs = $unicodeAgain === null
    ? []
    : array_map(static fn($entry): array => [$entry->name, $entry->default], $unicodeAgain->configs());
TsTest::eq(
    'non-ASCII Config names and defaults round-trip unchanged',
    [['数据目录', '/mnt/user/数据'], ['语言', 'zh_CN.UTF-8'], ['口令', '']],
    $unicodeConfigs
);
TsTest::ok(
    'the escaped ampersand in a non-ASCII overview is not double-escaped',
    $unicodeAgain !== null && str_contains((string)$unicodeAgain->container()['overview'], '中文概览：包含 & 转义符号')
);

$xxe = $parseable['xxe-probe.xml'];
foreach ($xxe->configs() as $entry) {
    TsTest::ok('XXE payload not expanded into model', !str_contains($entry->value, 'root:'));
}
TsTest::ok('XXE overview not expanded', !str_contains((string)$xxe->container()['overview'], 'root:'));

TsTest::section('serializer: round-trip model equality');

$stripHash = static function (array $model): array {
    unset($model['source']['sha256']);
    return $model;
};

$roundTripFailures = [];
foreach ($parseable as $name => $doc) {
    try {
        $xml    = TemplateSerializer::toXml($doc);
        $reparsed = $parser->parseString($xml, $name);
        if ($stripHash($doc->toModel()) !== $stripHash($reparsed->toModel())) {
            $roundTripFailures[] = $name;
        }
    } catch (\Throwable $e) {
        $roundTripFailures[] = $name . ' (' . $e->getMessage() . ')';
    }
}
TsTest::ok(
    'parse -> serialize -> parse preserves the model for all fixtures',
    $roundTripFailures === [],
    implode(', ', $roundTripFailures)
);

$out = TemplateSerializer::toXml($comments);
foreach ([
    '<!-- Container-level comment before Name -->' => 'comment',
    '<?targeted instruction data?>'               => 'processing instruction',
    '<![CDATA[Raw CDATA section'                  => 'CDATA',
    'xmlns:custom="http://example.com/custom/1.0"' => 'foreign namespace',
    'custom:Setting'                              => 'namespaced element',
] as $needle => $label) {
    TsTest::ok('round-trip keeps ' . $label, str_contains($out, $needle));
}
TsTest::ok('round-trip keeps carriage-return semantics', str_contains($out, '&#xD;') || str_contains($out, '&#13;'));
TsTest::ok('round-trip keeps escaped ampersand', str_contains($out, '&amp; escaped ampersand'));

TsTest::section('serializer: targeted field edits');

$doc = $parser->parseString((string)file_get_contents(TsTest::fixture('clean-multi-config.xml')));
TemplateSerializer::setContainerField($doc, 'Name', 'renamed-by-test');
$reparsed = $parser->parseString(TemplateSerializer::toXml($doc));
TsTest::eq('setContainerField updates an existing element', 'renamed-by-test', $reparsed->container()['name']);

$doc = $parser->parseString('<?xml version="1.0"?><Container version="2"><Name>n</Name><Repository>r</Repository></Container>');
TemplateSerializer::setContainerField($doc, 'Overview', 'added by test');
$reparsed = $parser->parseString(TemplateSerializer::toXml($doc));
TsTest::eq('setContainerField creates a missing element', 'added by test', $reparsed->container()['overview']);

$doc = $parser->parseString((string)file_get_contents(TsTest::fixture('config-text-values.xml')));
$firstId = $doc->configs()[0]->id;
TsTest::ok('setConfigValue finds the entry', TemplateSerializer::setConfigValue($doc, $firstId, '4000'));
$reparsed = $parser->parseString(TemplateSerializer::toXml($doc));
TsTest::eq('setConfigValue changes only the current value', '4000', $reparsed->configs()[0]->value);
TsTest::eq('setConfigValue keeps the Default attribute', '3000', $reparsed->configs()[0]->default);

TsTest::section('validator: profiles');

$empty = $parser->parseString((string)file_get_contents(TsTest::fixture('empty-template.xml')));
$basic = $validator->validate($empty, TemplateValidator::PROFILE_BASIC);
TsTest::ok('basic profile accepts a well-formed Container', $basic['valid'] === true);

$compat = $validator->validate($empty, TemplateValidator::PROFILE_COMPATIBILITY);
TsTest::ok('compatibility profile rejects empty Name/Repository', $compat['valid'] === false);
TsTest::ok(
    'compatibility errors are field-addressable',
    in_array('name-required', array_column($compat['errors'], 'code'), true)
);

$dupePorts = $parser->parseString('<?xml version="1.0"?><Container version="2">'
    . '<Name>x</Name><Repository>r</Repository>'
    . '<Config Name="P1" Target="8080" Type="Port" Default="8080" Mask="false"/>'
    . '<Config Name="P2" Target="8080" Type="Port" Default="8080" Mask="false"/>'
    . '<Config Name="Path" Target="data" Type="Path" Default="/mnt/x" Mask="false"/>'
    . '</Container>');
$strict = $validator->validate($dupePorts, TemplateValidator::PROFILE_STRICT);
TsTest::ok('strict profile rejects duplicate port targets', $strict['valid'] === false);
TsTest::ok(
    'strict profile rejects relative container paths',
    in_array('path-target-relative', array_column($strict['errors'], 'code'), true)
);
TsTest::ok('strict result carries a policy disclaimer', $strict['policy'] !== '');

$good = $parser->parseFile(TsTest::fixture('path-only.xml'));
TsTest::ok(
    'strict profile accepts a clean template',
    $validator->validate($good, TemplateValidator::PROFILE_STRICT)['valid'] === true
);
