<?php
declare(strict_types=1);
/*
 * Explicit require list: Unraid's plugin directory has no autoloader and no
 * Composer, so the load order is part of the contract. Keep it alphabetical
 * by layer, parents before children.
 */

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Error/TemplateStudioException.php';
require_once __DIR__ . '/Fs/PathPolicy.php';
require_once __DIR__ . '/Fs/FilesystemAdapter.php';
// Settings before BackupManager: the backup root is resolved from settings.
require_once __DIR__ . '/Service/SettingsStore.php';
require_once __DIR__ . '/Fs/BackupManager.php';
require_once __DIR__ . '/Service/BackupRelocator.php';
require_once __DIR__ . '/Domain/ConfigEntry.php';
require_once __DIR__ . '/Domain/TemplateDocument.php';
require_once __DIR__ . '/Domain/TemplateParser.php';
require_once __DIR__ . '/Domain/TemplateSerializer.php';
require_once __DIR__ . '/Domain/TemplateValidator.php';
require_once __DIR__ . '/Catalog/TemplateCatalog.php';
require_once __DIR__ . '/Service/AuditLog.php';
require_once __DIR__ . '/Service/RecoveryIndex.php';
require_once __DIR__ . '/Service/TemplateEditor.php';
require_once __DIR__ . '/Service/TemplateDiff.php';
require_once __DIR__ . '/Service/ValidationSettingsStore.php';
require_once __DIR__ . '/Service/PluginDataPurger.php';
require_once __DIR__ . '/Service/TemplateWriter.php';
require_once __DIR__ . '/Service/ComposeImporter.php';
require_once __DIR__ . '/Api/Csrf.php';
require_once __DIR__ . '/Api/JsonResponse.php';
require_once __DIR__ . '/Api/Router.php';
require_once __DIR__ . '/Api/Endpoint.php';
require_once __DIR__ . '/Ui/PageView.php';
require_once __DIR__ . '/Factory.php';
