<?php
declare(strict_types=1);
/*
 * Deleted-but-recoverable templates.
 *
 * A delete removes the template from templates-user but keeps its backups on
 * flash (AGENTS.md rule 8). Once the file is gone the catalog has no row, so
 * the only evidence left is the backup directory: this class turns that into
 * rows the UI and API can offer as "restore".
 *
 * The original filename comes from the backup name (BackupManager encodes it
 * there precisely so a deletion stays recoverable). Backups written before
 * that change have no filename and are reported as not recoverable rather
 * than silently guessing a destination.
 */

namespace TemplateStudio\Service;

use TemplateStudio\Catalog\TemplateCatalog;
use TemplateStudio\Config;
use TemplateStudio\Fs\BackupManager;

final class RecoveryIndex
{
    public function __construct(
        private readonly TemplateCatalog $catalog,
        private readonly BackupManager $backup,
    ) {}

    /**
     * @return list<array{id:string,filename:?string,backup:string,versions:int,size:int,mtime:int,origin:string,recoverable:bool}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->backup->templateIds() as $id) {
            if ($this->catalog->has($id)) {
                continue;
            }
            $newest = $this->backup->latest($id);
            if ($newest === null) {
                continue;
            }
            $entries  = $this->backup->list($id);
            $filename = $this->backup->filenameFor($newest);
            $rows[] = [
                'id'          => $id,
                'filename'    => $filename,
                'backup'      => $newest,
                'versions'    => count($entries),
                'size'        => $entries[0]['size'] ?? 0,
                'mtime'       => $entries[0]['mtime'] ?? 0,
                'origin'      => str_starts_with($id, 'u-') ? Config::ORIGIN_USER : Config::ORIGIN_SYSTEM,
                'recoverable' => $filename !== null,
            ];
        }
        usort($rows, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return $rows;
    }
}
