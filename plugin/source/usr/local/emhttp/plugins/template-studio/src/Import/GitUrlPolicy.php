<?php
declare(strict_types=1);
/*
 * Syntax policy for a Git clone URL.
 *
 * Small and pure on purpose: it runs on a value typed by the user, before that
 * value reaches argv, and it must not touch the network. Address-level checks
 * (is this host public?) belong to the clone itself — `git` resolves the name,
 * and refusing a private address here would need DNS at a moment when a save
 * has to work offline.
 *
 * What is enforced, and why:
 *
 *   scheme   https only. `git://`, `ssh://`, `file://` and the `ext::` transport
 *            are refused: the first two are unauthenticated or need keys, and
 *            the last two execute local programs (`ext::sh -c …` is remote code
 *            execution driven by a URL).
 *   userinfo `https://user:token@host/repo` is refused. A credential in the URL
 *            is written to `.git/config` by clone and then sits in a temporary
 *            directory on flash; it also lands in argv where `ps` can read it.
 *            The token field exists for exactly this reason.
 *   query    a query string or fragment on a clone URL is a mistake or an
 *            attempt to smuggle a second parameter. Git does not accept either.
 *   shape    a host plus at least one path segment, so `https://github.com`
 *            alone is reported as incomplete instead of failing in clone.
 *
 * The URL is NOT lower-cased or rewritten beyond trimming a trailing slash: a
 * path on GitHub/GitLab/Gitea is case-sensitive, and "helpfully" normalising it
 * would break working repositories.
 */

namespace TemplateStudio\Import;

use TemplateStudio\Error\TemplateStudioException;

final class GitUrlPolicy
{
    public const MAX_LENGTH = 2048;

    /** Scheme git must be allowed to use. */
    public const SCHEME = 'https';

    /**
     * Validate and return the URL unchanged apart from a trailing slash.
     *
     * @throws TemplateStudioException with reason `git-url-<cause>`
     */
    public static function normalise(string $input): string
    {
        $raw = trim($input);
        if ($raw === '') {
            throw self::refuse('empty', 'Enter the repository URL.');
        }
        if (strlen($raw) > self::MAX_LENGTH) {
            throw self::refuse('length', 'The URL is longer than ' . self::MAX_LENGTH . ' characters.');
        }
        // A control character or a space in a URL is never legitimate, and is
        // the classic way to smuggle a second argument past a naive check.
        if (preg_match('/[\x00-\x20\x7F]/', $raw) === 1) {
            throw self::refuse('control', 'The URL contains whitespace or control characters.');
        }

        // `ext::` and `-`-prefixed values are refused before parse_url, which
        // would report them as "not a URL" and hide the real reason.
        if (preg_match('/^[a-z0-9+.-]*::/i', $raw) === 1) {
            throw self::refuse('scheme', 'Only https Git URLs are accepted.');
        }
        if (str_starts_with($raw, '-')) {
            throw self::refuse('shape', 'The URL cannot start with a dash.');
        }

        $parts = @parse_url($raw);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            $scheme = isset($parts['scheme']) ? strtolower((string)$parts['scheme']) : '';
            if ($scheme !== '' && $scheme !== self::SCHEME) {
                throw self::refuse('scheme', 'Only https Git URLs are accepted; "' . $scheme . '" is refused.');
            }
            throw self::refuse('shape', 'That is not a complete URL. Expected https://github.com/owner/repo.git');
        }

        if (strtolower((string)$parts['scheme']) !== self::SCHEME) {
            throw self::refuse('scheme', 'Only https Git URLs are accepted; "' . strtolower((string)$parts['scheme']) . '" is refused.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw self::refuse('userinfo', 'Remove the user name and password from the URL; use the token field instead.');
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw self::refuse('query', 'A Git URL cannot carry a query string or fragment.');
        }

        $host = strtolower(rtrim((string)$parts['host'], '.'));
        if ($host === '' || str_contains($host, '..')) {
            throw self::refuse('host', 'The URL has no usable host name.');
        }

        $path = (string)($parts['path'] ?? '');
        $path = rtrim($path, '/');
        if ($path === '' || $path === '/') {
            throw self::refuse('shape', 'Add the repository path, for example /owner/repo.git');
        }
        // A path segment of ".." would be resolved by git into the parent,
        // which is not a repository the user named.
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                throw self::refuse('shape', 'The URL contains a ".." segment.');
            }
        }

        $port = $parts['port'] ?? null;
        if ($port !== null && (int)$port !== 443) {
            throw self::refuse('port', 'Only the standard https port is accepted.');
        }

        return 'https://' . $host . ($port !== null ? ':' . (int)$port : '') . $path;
    }

    /** True when the value would be accepted by clone() without further checks. */
    public static function isCloneUrl(string $input): bool
    {
        try {
            self::normalise($input);
            return true;
        } catch (TemplateStudioException) {
            return false;
        }
    }

    private static function refuse(string $cause, string $message): TemplateStudioException
    {
        return new TemplateStudioException('INVALID_REQUEST', $message, ['reason' => 'git-url-' . $cause]);
    }
}
