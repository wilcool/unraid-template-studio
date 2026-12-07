<?php
declare(strict_types=1);
/*
 * Which paths inside a cloned repository are template candidates.
 *
 * Pure: takes `[path => type/size]` rows, returns a candidate list and a report.
 * No git, no directory walk of its own and no network, so every filter rule is
 * a table-driven test and a 500-file repository can be reasoned about without
 * cloning it.
 *
 * Recognition is deliberately two-stage. This class is stage 1: it decides what
 * *could* be a template from the path, the type and the size. Whether the bytes
 * really are a template is decided by TemplateImportPipeline — one validator for
 * every source, rather than a second, slightly different rule set invented here.
 *
 * Every rejection carries a reason and is returned, never dropped: a list that
 * silently omits a file the user can see in the repository is a bug report
 * waiting to happen.
 */

namespace TemplateStudio\Import;

final class PathScanner
{
    /**
     * a.xml is depth 0, so depth 3 is a/b/c/x.xml and depth 4 is refused.
     *
     * This is a *scan* limit, not a clone limit: `git clone` fetches the whole
     * branch working tree. The depth rule exists so a repository used for
     * something else (docs, examples, test data) does not flood the list.
     */
    public const MAX_DEPTH = 3;

    public const SKIP_DEPTH     = 'depth';
    public const SKIP_EXTENSION = 'extension';
    public const SKIP_TYPE      = 'type';
    public const SKIP_SIZE      = 'size';
    public const SKIP_DUPLICATE = 'duplicate';

    /**
     * @param list<array{path:string,type:string,size:int}> $entries
     *        `path` is relative to the scan root, `type` is one of file|dir|link.
     * @return array{candidates:list<array<string,mixed>>,skipped:list<array{path:string,reason:string}>}
     */
    public function scan(array $entries, int $maxBytes = 2097152): array
    {
        $candidates = [];
        $skipped    = [];
        $seen       = [];

        foreach ($entries as $entry) {
            $path = (string)($entry['path'] ?? '');
            if ($path === '') {
                continue;
            }

            $reason = $this->reject($path, (string)($entry['type'] ?? ''), (int)($entry['size'] ?? 0), $maxBytes);
            if ($reason !== null) {
                $skipped[] = ['path' => $path, 'reason' => $reason];
                continue;
            }

            // A flattened directory cannot repeat a filename, but two paths in
            // different directories can reduce to one basename — and the local
            // template folder is flat. First one wins and the duplicate is
            // named here; the pipeline refuses both, because picking a winner
            // would silently drop a file the user selected.
            $key = strtolower($path);
            if (isset($seen[$key])) {
                $skipped[] = ['path' => $path, 'reason' => self::SKIP_DUPLICATE];
                continue;
            }
            $seen[$key] = true;

            $segments = explode('/', $path);
            $candidates[] = [
                'path'     => $path,
                'filename' => $segments[count($segments) - 1],
                'depth'    => count($segments) - 1,
                'size'     => (int)($entry['size'] ?? 0),
            ];
        }

        usort($candidates, static fn(array $a, array $b): int => strcasecmp($a['path'], $b['path']));

        return [
            'candidates' => $candidates,
            'skipped'    => $skipped,
        ];
    }

    /** @return string|null the reason, or null when the entry passes */
    private function reject(string $path, string $type, int $size, int $maxBytes): ?string
    {
        // 1. Type. A symlink is never followed: git can store one, and its
        //    target is outside anything this import may read.
        if ($type !== 'file') {
            return self::SKIP_TYPE;
        }

        // 2. Extension. Case-insensitive, because a repository may store
        //    "Plex.XML". `.xml.fixture` / `.xml.disabled` end in neither .xml
        //    after this check, so they are excluded by the same rule rather
        //    than by a second list.
        if (preg_match('/\.xml$/i', $path) !== 1) {
            return self::SKIP_EXTENSION;
        }

        // 3. Depth, counted in directories below the scan root.
        if (substr_count($path, '/') > self::MAX_DEPTH) {
            return self::SKIP_DEPTH;
        }

        // 4. Size. Reported, not read: the point of the cap is to never load a
        //    file we would refuse anyway.
        if ($size > $maxBytes) {
            return self::SKIP_SIZE;
        }

        return null;
    }

    /**
     * Turn the report into one line the import panel can show.
     *
     * @param array{skipped:list<array{path:string,reason:string}>} $result
     */
    public static function describeSkips(array $result): string
    {
        if ($result['skipped'] === []) {
            return '';
        }
        $counts = [];
        foreach ($result['skipped'] as $row) {
            $counts[$row['reason']] = ($counts[$row['reason']] ?? 0) + 1;
        }
        ksort($counts);
        $parts = [];
        foreach ($counts as $reason => $count) {
            $parts[] = $count . ' ' . match ($reason) {
                self::SKIP_DEPTH     => 'too deep',
                self::SKIP_EXTENSION => 'not .xml',
                self::SKIP_TYPE      => 'not a file',
                self::SKIP_SIZE      => 'over the size cap',
                self::SKIP_DUPLICATE => 'duplicate path',
                default              => $reason,
            };
        }
        return implode(', ', $parts);
    }
}
