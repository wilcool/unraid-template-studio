<?php
declare(strict_types=1);
/*
 * Git as an import source: clone, scan, hand over, clean up.
 *
 * This is the only place a repository is involved, and it is deliberately
 * narrow. There is no repository list, no primary repository, no branch cache,
 * no fetch/refresh, no update check and no remote write — a repository is a way
 * to obtain XML files once, not a thing the plugin manages. Everything a user
 * might expect from "Git integration" that is not that has been removed rather
 * than implemented, because keeping it would have required a cache with a TTL,
 * an import-association table and a background refresh, none of which serve the
 * actual goal.
 *
 * Lifetime, which is the delicate part:
 *
 *   clone()   creates a workspace, shallow-clones into it, scans it and returns
 *             the classified plan. The workspace is KEPT, because the user has
 *             not chosen anything yet — deleting it here is the mistake the
 *             requirements call out explicitly.
 *   read()    re-reads the candidate bytes from the same workspace when the
 *             user finally presses Import.
 *   finish()  removes the workspace. Called from a `finally` by the import
 *             path, by the cancel path, and by the sweep that handles a process
 *             that died before either could run.
 *
 * The workspace id is opaque and validated on every use, so a request cannot
 * name a directory of its choosing.
 */

namespace TemplateStudio\Import;

use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;

final class GitImportService
{
    /** Files a single clone may yield for scanning. Bounds the walk itself. */
    public const MAX_FILES = 2000;

    /**
     * Directory levels scanned below the clone root.
     *
     * `git clone` fetches the whole branch working tree; this limit is about
     * how deep the *listing* goes, so a repository used for docs or examples
     * does not flood the candidate list.
     */
    public const MAX_DEPTH = PathScanner::MAX_DEPTH;

    public function __construct(
        private readonly ImportWorkspace $workspaces,
        private readonly GitCli $git,
        private readonly PathScanner $scanner,
        private readonly TemplateImportPipeline $pipeline,
    ) {}

    /**
     * Clone a repository and return its classified candidates.
     *
     * The workspace remains on disk: the caller must eventually call import()
     * or cancel(). Both remove it, and sweep() covers the case where neither
     * happens.
     *
     * @return array{
     *   workspace:string,
     *   repository:array{url:string,branch:string},
     *   entries:list<array<string,mixed>>,
     *   summary:array<string,int>,
     *   skipped:string,
     *   counts:array{scanned:int,candidates:int,maxDepth:int}
     * }
     */
    public function clone(string $url, string $branch = '', ?string $token = null, string $subPath = ''): array
    {
        $url    = GitUrlPolicy::normalise($url);
        $branch = $this->normaliseBranch($branch);
        $sub    = $this->normaliseSubPath($subPath);

        if (!$this->git->available()) {
            throw new TemplateStudioException(
                'REPOSITORY_UNAVAILABLE',
                'Git is not available on this server, so a repository cannot be cloned. Use a ZIP or an XML file instead.',
                ['reason' => 'git-missing']
            );
        }

        $workspace = $this->workspaces->create();
        // A hooks directory that is guaranteed empty: core.hooksPath points at
        // it, so a repository cannot supply a hook that runs on our clone.
        $emptyHook = $workspace . DIRECTORY_SEPARATOR . '.no-hooks';
        @mkdir($emptyHook, 0700);

        try {
            $checkout = $workspace . DIRECTORY_SEPARATOR . 'repo';
            @mkdir($checkout, 0700);

            $this->git->clone($url, $checkout, $branch, $token, $emptyHook);
            $this->workspaces->touch($workspace);

            $root = $sub === '' ? $checkout : $checkout . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sub);
            if (!is_dir($root)) {
                throw new TemplateStudioException(
                    'NOT_FOUND',
                    'The folder "' . $sub . '" does not exist in that repository.',
                    ['reason' => 'sub-path']
                );
            }

            $scan = $this->scan($root);
            $candidates = [];
            foreach ($scan['candidates'] as $candidate) {
                $bytes = @file_get_contents($candidate['absolute']);
                if ($bytes === false) {
                    continue; // vanished between listing and read: reported below
                }
                $candidates[] = [
                    'name'   => $candidate['filename'],
                    'bytes'  => $bytes,
                    'origin' => 'git',
                ];
            }

            if ($candidates === []) {
                throw new TemplateStudioException(
                    'NOT_FOUND',
                    'No Unraid XML templates were found in the first ' . self::MAX_DEPTH . ' folder levels of that repository.',
                    ['reason' => 'no-candidates']
                );
            }

            $plan = $this->pipeline->analyse($candidates);

            return [
                'workspace'  => basename($workspace),
                'repository' => ['url' => $url, 'branch' => $branch],
                'entries'    => TemplateImportPipeline::publicEntries($plan['entries']),
                'summary'    => $plan['summary'],
                'skipped'    => PathScanner::describeSkips($scan),
                'counts'     => [
                    'scanned'    => $scan['scanned'],
                    'candidates' => count($candidates),
                    'maxDepth'   => self::MAX_DEPTH,
                ],
            ];
        } catch (\Throwable $e) {
            // A clone that failed has nothing worth keeping, and leaving the
            // partial tree behind would be a temp directory nobody sweeps until
            // the TTL expires.
            $this->workspaces->remove($workspace);
            throw $e;
        }
    }

    /**
     * Re-read the candidate bytes from a kept workspace.
     *
     * Used by the import request, so the write happens against the exact files
     * the user saw rather than against a second clone.
     *
     * @return list<array{name:string,bytes:string,origin:string}>
     */
    public function read(string $workspaceId, string $subPath = ''): array
    {
        $workspace = $this->requireWorkspace($workspaceId);
        $checkout  = $workspace . DIRECTORY_SEPARATOR . 'repo';
        $sub       = $this->normaliseSubPath($subPath);
        $root      = $sub === '' ? $checkout : $checkout . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sub);

        if (!is_dir($root)) {
            throw new TemplateStudioException('NOT_FOUND', 'The cloned repository is gone. Clone it again.', ['reason' => 'workspace']);
        }

        $scan = $this->scan($root);
        $candidates = [];
        foreach ($scan['candidates'] as $candidate) {
            $bytes = @file_get_contents($candidate['absolute']);
            if ($bytes === false) {
                continue;
            }
            $candidates[] = ['name' => $candidate['filename'], 'bytes' => $bytes, 'origin' => 'git'];
        }
        if ($candidates === []) {
            throw new TemplateStudioException('NOT_FOUND', 'The cloned repository no longer contains any templates.', ['reason' => 'workspace']);
        }
        return $candidates;
    }

    /**
     * Delete a workspace. Safe to call twice, and safe to call on an id that no
     * longer exists — a cancel after a successful import must not be an error.
     */
    public function discard(string $workspaceId): bool
    {
        $workspace = $this->workspaces->resolve($workspaceId);
        if ($workspace === null) {
            return false;
        }
        return $this->workspaces->remove($workspace);
    }

    /** Remove workspaces left behind by a crash or a reboot. */
    public function sweep(): array
    {
        return $this->workspaces->sweep();
    }

    /* ---------- internals ---------- */

    /**
     * Enumerate candidate files under `$root`.
     *
     * A manual walk rather than RecursiveDirectoryIterator so the depth rule,
     * the symlink refusal and the file cap are all visible in one place and can
     * be asserted without a fixture tree that happens to match.
     *
     * @return array{candidates:list<array{filename:string,absolute:string,relative:string}>,skipped:list<array{path:string,reason:string}>,scanned:int}
     */
    private function scan(string $root): array
    {
        $rows    = [];
        $scanned = 0;
        $queue   = [['', 0]]; // [relative dir, depth]

        while ($queue !== []) {
            [$relative, $depth] = array_shift($queue);
            $dir = $relative === '' ? $root : $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $entries = @scandir($dir);
            if ($entries === false) {
                continue;
            }

            foreach ($entries as $name) {
                if ($name === '.' || $name === '..' || $name === '.git') {
                    continue;
                }
                if (++$scanned > self::MAX_FILES) {
                    break 2;
                }
                $absolute = $dir . DIRECTORY_SEPARATOR . $name;
                $path     = $relative === '' ? $name : $relative . '/' . $name;

                if (is_link($absolute)) {
                    // A repository may contain a symlink; it is never followed,
                    // and never reported as a candidate.
                    $rows[] = ['path' => $path, 'type' => 'link', 'size' => 0];
                    continue;
                }
                if (is_dir($absolute)) {
                    // Depth is the count of directories below the root, so a
                    // file at depth 3 may sit inside three nested folders.
                    if ($depth < self::MAX_DEPTH) {
                        $queue[] = [$path, $depth + 1];
                    } else {
                        $rows[] = ['path' => $path, 'type' => 'dir', 'size' => 0];
                    }
                    continue;
                }
                $size = @filesize($absolute);
                $rows[] = ['path' => $path, 'type' => 'file', 'size' => $size === false ? 0 : $size];
            }
        }

        $result = $this->scanner->scan($rows, Config::MAX_TEMPLATE_BYTES);
        $candidates = [];
        foreach ($result['candidates'] as $candidate) {
            $relative = (string)$candidate['path'];
            $candidates[] = [
                'filename' => (string)$candidate['filename'],
                'relative' => $relative,
                'absolute' => $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative),
            ];
        }

        return [
            'candidates' => $candidates,
            'skipped'    => $result['skipped'],
            'scanned'    => $scanned,
        ];
    }

    private function requireWorkspace(string $id): string
    {
        $workspace = $this->workspaces->resolve($id);
        if ($workspace === null) {
            throw new TemplateStudioException(
                'NOT_FOUND',
                'That cloned repository has expired or was already cleaned up. Clone it again.',
                ['reason' => 'workspace']
            );
        }
        return $workspace;
    }

    /**
     * A branch name, or empty for the repository default.
     *
     * Git refuses most of these itself, but the argument reaches argv, so it is
     * constrained here: no leading dash (which would be parsed as an option), no
     * whitespace, no control characters, no "..".
     */
    private function normaliseBranch(string $branch): string
    {
        $branch = trim($branch);
        if ($branch === '') {
            return '';
        }
        if (strlen($branch) > 200 || preg_match('/^[A-Za-z0-9._\/-]+$/', $branch) !== 1) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That branch name is not valid.', ['reason' => 'branch']);
        }
        if ($branch[0] === '-' || str_contains($branch, '..') || str_ends_with($branch, '/') || str_contains($branch, '//')) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That branch name is not valid.', ['reason' => 'branch']);
        }
        return $branch;
    }

    /**
     * A repository-relative folder, or empty for the repository root.
     */
    private function normaliseSubPath(string $path): string
    {
        $path = trim($path);
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '') {
            return '';
        }
        if (strlen($path) > 300) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That folder path is too long.', ['reason' => 'sub-path']);
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new TemplateStudioException('INVALID_REQUEST', 'That folder path is not valid.', ['reason' => 'sub-path']);
            }
            if (preg_match('/^[A-Za-z0-9._ -]+$/', $segment) !== 1) {
                throw new TemplateStudioException('INVALID_REQUEST', 'That folder path is not valid.', ['reason' => 'sub-path']);
            }
        }
        return $path;
    }
}
