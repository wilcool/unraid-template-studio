<?php
declare(strict_types=1);

use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Service\TemplateDiff;

TsTest::section('phase 3: XML diff');

$diffParser = new TemplateParser();
$diffBefore = $diffParser->parseString(
    '<Container><Name>before-name</Name><Repository>example/before</Repository>'
    . '<Config Name="Token" Target="TOKEN" Type="Variable" Mask="true" Default="DIFF-SECRET-DEFAULT">DIFF-SECRET-TEXT</Config>'
    . '<VendorNote>before-vendor</VendorNote></Container>',
    'diff.xml'
);
$diffAfter = $diffParser->parseString(
    '<Container><Name>after-name</Name><Repository>example/after</Repository>'
    . '<Config Name="Token" Target="TOKEN" Type="Variable" Mask="true" Default="OTHER-SECRET-DEFAULT">OTHER-SECRET-TEXT</Config>'
    . '<VendorNote>after-vendor</VendorNote></Container>',
    'diff.xml'
);
$diffResult = (new TemplateDiff())->compare($diffBefore, $diffAfter);
$diffText = implode("\n", array_column($diffResult['lines'], 'text'));
TsTest::ok('XML diff identifies removed and added lines', $diffResult['removed'] > 0 && $diffResult['added'] > 0);
TsTest::ok('XML diff retains meaningful container changes', str_contains($diffText, 'before-name') && str_contains($diffText, 'after-name'));
TsTest::ok('XML diff includes unknown XML changes', str_contains($diffText, 'before-vendor') && str_contains($diffText, 'after-vendor'));
TsTest::ok('XML diff redacts masked Config values on both sides', $diffResult['redacted']
    && str_contains($diffText, '[REDACTED]')
    && !str_contains($diffText, 'DIFF-SECRET')
    && !str_contains($diffText, 'OTHER-SECRET'));

$unmaskedVersion = $diffParser->parseString(
    '<Container><Name>before-name</Name><Repository>example/before</Repository>'
    . '<Config Name="Token" Target="TOKEN" Type="Variable" Mask="false" Default="REVEALED-DEFAULT">REVEALED-TEXT</Config></Container>',
    'diff.xml'
);
$maskToggleDiff = (new TemplateDiff())->compare($diffBefore, $unmaskedVersion);
$maskToggleText = implode("\n", array_column($maskToggleDiff['lines'], 'text'));
TsTest::ok('diff redacts both snapshots when Mask changes from true to false', $maskToggleDiff['redacted']
    && !str_contains($maskToggleText, 'REVEALED-DEFAULT')
    && !str_contains($maskToggleText, 'REVEALED-TEXT'));

$sameDiff = (new TemplateDiff())->compare(
    $diffParser->parseString('<Container><Name>same</Name></Container>', 'same.xml'),
    $diffParser->parseString('<Container><Name>same</Name></Container>', 'same.xml')
);
TsTest::eq('identical documents have no additions or removals', [0, 0], [$sameDiff['added'], $sameDiff['removed']]);
TsTest::ok('identical documents are not truncated', $sameDiff['truncated'] === false);
