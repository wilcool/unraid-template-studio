<?php
declare(strict_types=1);
/*
 * Single exception type for all domain failures.
 *
 * The error code is a stable machine-readable token aligned with
 * docs/API_SPEC.md §5. Messages are user-facing and must never contain
 * filesystem paths, secrets or stack traces.
 */

namespace TemplateStudio\Error;

final class TemplateStudioException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function notFound(string $what): self
    {
        return new self('NOT_FOUND', $what . ' was not found.');
    }

    public static function pathNotAllowed(string $reason): self
    {
        return new self('PATH_NOT_ALLOWED', 'The requested path is not allowed.', ['reason' => $reason]);
    }

    public static function validation(string $message, array $details = []): self
    {
        return new self('VALIDATION_FAILED', $message, $details);
    }

    public static function revisionConflict(): self
    {
        return new self(
            'REVISION_CONFLICT',
            'The template was changed by someone else. Reload before saving.'
        );
    }

    /** Shape returned by the JSON API. Never includes a trace. */
    public function toApiError(): array
    {
        return [
            'code'    => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => $this->details,
        ];
    }
}
