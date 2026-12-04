<?php
declare(strict_types=1);
/*
 * Append-only JSONL operation log, capped and rotated.
 *
 * Redaction is defence in depth: the writer is expected to pass only safe
 * context, and this class also drops keys that look like values or secrets.
 * Nothing here can log a Config value (SECURITY.md §7, rule 12).
 */

namespace TemplateStudio\Service;

use TemplateStudio\Config;

final class AuditLog
{
    public function __construct(
        private readonly string $path = Config::PLUGIN_DIR . '/logs/operations.jsonl',
        private readonly int $maxBytes = Config::MAX_LOG_BYTES,
    ) {}

    public function path(): string
    {
        return $this->path;
    }

    public function record(string $action, array $context = []): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!is_dir($dir)) {
            return; // logging must never break a save
        }

        clearstatcache(true, $this->path);
        $size = @filesize($this->path);
        if ($size !== false && $size >= $this->maxBytes) {
            @unlink($this->path . '.1');
            @rename($this->path, $this->path . '.1');
        }

        $line = json_encode(
            ['ts' => gmdate('c'), 'action' => $action] + $this->sanitise($context),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if ($line === false) {
            return;
        }
        @file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Newest-first slice of the log for the UI.
     *
     * Only the current file is read: the rotated `.1` file is an archive, not
     * part of "recent activity". Lines are parsed defensively so a truncated
     * or hand-edited log cannot break the page.
     *
     * @return list<array<string,mixed>>
     */
    public function tail(int $limit = 20): array
    {
        if ($limit <= 0 || !is_readable($this->path)) {
            return [];
        }
        clearstatcache(true, $this->path);
        $size = @filesize($this->path);
        if ($size === false || $size === 0) {
            return [];
        }

        // The rotation check runs *before* an append, so the file can sit a
        // single line above the cap. Read only the last cap-sized window
        // instead of refusing to read at that moment; the first line may be
        // cut mid-JSON and is skipped by the decode check below.
        $window = min($size, $this->maxBytes);
        $bytes  = @file_get_contents($this->path, false, null, $size - $window);
        if (!is_string($bytes) || $bytes === '') {
            return [];
        }

        $out = [];
        foreach (array_reverse(preg_split('/\R/', trim($bytes)) ?: []) as $line) {
            if (count($out) >= $limit) {
                break;
            }
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }
        return $out;
    }

    private function sanitise(array $context): array
    {
        $safe = [];
        foreach ($context as $key => $value) {
            $name = strtolower((string)$key);
            if (preg_match('/(^|_)(value|values|default|defaults|secret|password|passwd|token|credential|authorization|cookie|apikey|api_key)$/', $name) === 1) {
                continue;
            }
            if (is_string($value)) {
                $safe[$key] = substr(str_replace(["\r", "\n"], ' ', $value), 0, 200);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $safe[$key] = $value;
            } elseif (is_array($value)) {
                $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);
                $safe[$key] = $encoded === false ? '[unencodable]' : substr($encoded, 0, 300);
            }
        }
        return $safe;
    }
}
