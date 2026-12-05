<?php
declare(strict_types=1);
/*
 * Committed test entry point.
 *
 * Run: php tests/run.php
 * Exit code 0 = all assertions passed, 1 = at least one failure.
 *
 * Suites are plain PHP files sharing the TsTest harness (tests/support.php),
 * so the plugin keeps zero test dependencies. Every parser, serializer,
 * validator, catalog and filesystem behaviour change must extend a suite
 * (AGENTS.md rule 15).
 */

require __DIR__ . '/support.php';
require __DIR__ . '/../plugin/source/usr/local/emhttp/plugins/template-studio/src/bootstrap.php';

foreach (['phase0', 'filesystem', 'parser', 'catalog', 'writer', 'api', 'diff', 'editor', 'compose', 'package'] as $suite) {
    require __DIR__ . '/suites/' . $suite . '.php';
}

exit(TsTest::summary());
