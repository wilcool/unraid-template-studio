<?php
declare(strict_types=1);
/*
 * JSON API entry point.
 *
 * Preferred URL: /plugins/template-studio/api.php?format=json&action=...
 * The page URL also accepts format=json, so the UI does not depend on PHP
 * execution inside the plugin directory (see src/Api/Endpoint.php).
 */

require_once __DIR__ . '/src/bootstrap.php';

\TemplateStudio\Api\Endpoint::run();
