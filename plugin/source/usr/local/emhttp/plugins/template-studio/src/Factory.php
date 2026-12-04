<?php
declare(strict_types=1);
/*
 * Composition root for request handlers.
 *
 * One instance per request; no shared mutable state, no database, no cache.
 * Paths come from Config, so a handler never has to accept one from the
 * browser (AGENTS.md rule 3).
 */

namespace TemplateStudio;

use TemplateStudio\Api\Router;
use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Domain\TemplateParser;
use TemplateStudio\Domain\TemplateValidator;
use TemplateStudio\Fs\BackupManager;
use TemplateStudio\Fs\FilesystemAdapter;
use TemplateStudio\Service\AuditLog;
use TemplateStudio\Service\TemplateWriter;

final class Factory
{
    private static ?FilesystemAdapter $fs = null;
    private static ?TemplateParser $parser = null;
    private static ?TemplateCatalog $catalog = null;

    public static function filesystem(): FilesystemAdapter
    {
        return self::$fs ??= new FilesystemAdapter();
    }

    public static function parser(): TemplateParser
    {
        return self::$parser ??= new TemplateParser();
    }

    public static function catalog(): TemplateCatalog
    {
        return self::$catalog ??= new TemplateCatalog(self::filesystem(), self::parser());
    }

    public static function validator(): TemplateValidator
    {
        return new TemplateValidator();
    }

    public static function backup(): BackupManager
    {
        return new BackupManager();
    }

    public static function log(): AuditLog
    {
        return new AuditLog();
    }

    public static function writer(): TemplateWriter
    {
        return new TemplateWriter(
            self::filesystem(),
            self::catalog(),
            self::parser(),
            self::validator(),
            self::backup(),
            self::log()
        );
    }

    public static function router(): Router
    {
        return new Router(
            self::filesystem(),
            self::catalog(),
            self::writer(),
            self::parser(),
            self::validator(),
            self::backup(),
            self::log()
        );
    }
}
