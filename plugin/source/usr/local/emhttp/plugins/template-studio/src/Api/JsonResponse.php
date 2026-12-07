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
            'AUTH_FAILED'       => 401,
            'FORBIDDEN'         => 403,
            'NOT_FOUND'         => 404,
            'REPOSITORY_UNAVAILABLE' => 404,
            'CONFLICT',
            'REVISION_CONFLICT' => 409,
            'BACKUP_INTEGRITY_FAILED' => 409,
            'RESPONSE_TOO_LARGE' => 413,
            'VALIDATION_FAILED' => 422,
            'RATE_LIMITED'      => 429,
            'PATH_NOT_ALLOWED'  => 400,
            'INVALID_REQUEST'   => 400,
            // Upstream failures are 502: the plugin worked, GitHub did not.
            'NETWORK_UNAVAILABLE' => 502,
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

    /**
     * Stream a bundle archive.
     *
     * Read in chunks rather than `readfile`: a 4 MiB archive is small, but
     * chunking means the response can start before the whole file is in memory
     * and a read failure mid-stream is detectable instead of silent.
     *
     * The filename is sanitised the same way the XML download does it — the
     * name is generated from a timestamp, but one sanitisation rule for both
     * transports is cheaper to keep correct than two.
     */
    public static function sendZip(string $path, string $filename): void
    {
        $safe = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($filename)) ?: 'templates.zip';
        if (!str_ends_with(strtolower($safe), '.zip')) {
            $safe .= '.zip';
        }
        $size = @filesize($path);

        http_response_code(200);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        if ($size !== false) {
            header('Content-Length: ' . $size);
        }
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return;
        }
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                break;
            }
            echo $chunk;
        }
        fclose($handle);
    }
}
