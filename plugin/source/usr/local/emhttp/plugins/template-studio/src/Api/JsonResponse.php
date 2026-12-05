<?php
declare(strict_types=1);
/*
 * JSON envelope (docs/API_SPEC.md §2) and error -> status mapping.
 * The builders are pure so tests can assert the shape without emitting.
 */

namespace TemplateStudio\Api;

use TemplateStudio\Error\TemplateStudioException;

final class JsonResponse
{
    public static function requestId(): string
    {
        return bin2hex(random_bytes(8));
    }

    public static function ok(array $data, string $requestId): array
    {
        return ['ok' => true, 'data' => $data, 'requestId' => $requestId];
    }

    public static function fail(string $code, string $message, array $details, string $requestId): array
    {
        return [
            'ok'        => false,
            'error'     => ['code' => $code, 'message' => $message, 'details' => $details],
            'requestId' => $requestId,
        ];
    }

    public static function fromException(TemplateStudioException $e, string $requestId): array
    {
        return self::fail($e->errorCode, $e->getMessage(), $e->details, $requestId);
    }

    public static function statusFor(string $code): int
    {
        return match ($code) {
            'UNAUTHORIZED'      => 401,
            'FORBIDDEN'         => 403,
            'NOT_FOUND'         => 404,
            'REVISION_CONFLICT' => 409,
            'VALIDATION_FAILED' => 422,
            'PATH_NOT_ALLOWED'  => 400,
            'INVALID_REQUEST'   => 400,
            default             => 500,
        };
    }

    public static function send(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Byte-exact download: the source file, never the reserialised model. */
    public static function sendXml(string $filename, string $xml): void
    {
        $safe = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($filename)) ?: 'template.xml';
        http_response_code(200);
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        header('Content-Length: ' . strlen($xml));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $xml;
    }

    /** Download a portable JSON envelope containing the exact source XML. */
    public static function sendJsonDownload(string $filename, array $payload): void
    {
        $safe = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($filename)) ?: 'template.xml';
        $safe = preg_replace('/\.xml$/i', '', $safe) . '.json';
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($body)) {
            self::send(self::fail('INTERNAL_ERROR', 'The JSON export could not be encoded.', [], self::requestId()), 500);
            return;
        }
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $body;
    }
}
