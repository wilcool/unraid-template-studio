<?php
declare(strict_types=1);
/*
 * HTTP shell for the JSON API.
 *
 * Two entry points share this: `api.php` (direct) and the page itself when
 * `format=json` is present. Using the page URL as the transport keeps the API
 * working even if the WebGUI does not execute PHP inside the plugin's api/
 * directory — an on-device assumption we cannot verify off-device.
 *
 * Guarantees:
 *   - mutations require POST + csrf_token form field (fails closed)
 *   - request body is size-capped before parsing
 *   - no stack traces, paths or secrets in responses
 */

namespace TemplateStudio\Api;

use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Factory;

final class Endpoint
{
    /** Handles the current request and terminates. Never returns. */
    public static function run(): void
    {
        $requestId = JsonResponse::requestId();
        $method    = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $input     = array_merge($_GET, $_POST);
        $action    = trim((string)($input['action'] ?? ''));

        try {
            if (Csrf::isMutation($method)) {
                self::guardMutation();
            }

            $data = Factory::router()->handle($method, $action, $input);

            if ($action === 'export' && isset($data['filename'], $data['xml'])) {
                JsonResponse::sendXml((string)$data['filename'], (string)$data['xml']);
                return;
            }

            // An archive is streamed from a temporary file that must not
            // outlive the request, whether the client reads the whole body or
            // not.
            if ($action === 'zip-export' && isset($data['zipPath'], $data['filename'])) {
                try {
                    JsonResponse::sendZip((string)$data['zipPath'], (string)$data['filename']);
                } finally {
                    @unlink((string)$data['zipPath']);
                }
                return;
            }

            JsonResponse::send(JsonResponse::ok($data, $requestId));
        } catch (TemplateStudioException $e) {
            JsonResponse::send(
                JsonResponse::fromException($e, $requestId),
                JsonResponse::statusFor($e->errorCode)
            );
        } catch (\Throwable $e) {
            // Never leak a message that could contain a path or a value.
            error_log('template-studio: internal error (' . get_class($e) . ')');
            JsonResponse::send(
                JsonResponse::fail('INTERNAL_ERROR', 'An internal error occurred.', [], $requestId),
                500
            );
        }
    }

    private static function guardMutation(): void
    {
        $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > Config::MAX_REQUEST_BYTES) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The request body is too large.', ['reason' => 'too-large']);
        }
        // Strict: our own comparison, against our own copy. Callers that can
        // set headers send X-TS-CSRF; a native form submit sends the same token
        // as `ts_csrf_token`, a field name the prepend does not consume. Either
        // way this class reads a token *it* can still see, so the check never
        // depends on inferring that someone else already checked.
        if (!Csrf::verify(Csrf::provided($_POST), Csrf::expected($GLOBALS['var'] ?? null))) {
            throw new TemplateStudioException('UNAUTHORIZED', 'Invalid or missing CSRF token.');
        }
    }
}
