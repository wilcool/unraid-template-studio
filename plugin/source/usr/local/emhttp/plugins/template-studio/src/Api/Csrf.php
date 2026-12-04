<?php
declare(strict_types=1);
/*
 * CSRF for plugin endpoints.
 *
 * Unraid's WebGUI auto-prepended local_prepend.php checks the *form field*
 * `csrf_token` (not a header), so every mutation here is form-encoded and
 * re-verified server-side (PHASE0_REPORT §4.3). Fails closed: if no expected
 * token can be determined, mutations are refused.
 */

namespace TemplateStudio\Api;

final class Csrf
{
    public const FIELD = 'csrf_token';

    /**
     * Second copy of the token, in a header Unraid's prepend does not touch.
     *
     * webGui/include/local_prepend.php validates `csrf_token` on every POST and
     * then *unsets* both the form field and X-CSRF-Token before the plugin runs,
     * so re-verifying here always failed with a bare form field (401 on every
     * mutation over real HTTP, while CLI tests passed because they never go
     * through the prepend). The UI therefore sends the token in this header as
     * well: Unraid consumes the standard one, this one is ours to check.
     */
    public const HEADER = 'X-TS-CSRF';

    private const VAR_INI = '/var/local/emhttp/var.ini';

    /** @param array<string,mixed> $post */
    public static function provided(array $post): ?string
    {
        $header = $_SERVER['HTTP_X_TS_CSRF'] ?? null;
        if (is_string($header) && $header !== '') {
            return $header;
        }
        $token = $post[self::FIELD] ?? null;
        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * The session token, from the WebGUI `$var` array when available, else
     * from var.ini. Returns null when it cannot be determined (then mutations
     * are rejected rather than allowed).
     */
    public static function expected(?array $var = null): ?string
    {
        if (is_array($var) && isset($var[self::FIELD]) && is_string($var[self::FIELD]) && $var[self::FIELD] !== '') {
            return $var[self::FIELD];
        }
        if (is_readable(self::VAR_INI)) {
            $ini = @parse_ini_file(self::VAR_INI);
            if (is_array($ini) && isset($ini[self::FIELD]) && is_string($ini[self::FIELD]) && $ini[self::FIELD] !== '') {
                return $ini[self::FIELD];
            }
        }
        return null;
    }

    public static function verify(?string $provided, ?string $expected): bool
    {
        if ($provided === null || $expected === null || $expected === '') {
            return false;
        }
        return hash_equals($expected, $provided);
    }

    public static function isMutation(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }
}
