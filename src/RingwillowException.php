<?php
declare(strict_types=1);

namespace Ringwillow;

/**
 * An API error. Branch on $errorCode (stable, e.g. "invalid_field", "rate_limited"), show getMessage(),
 * highlight $field when set, log $requestId. (PHP reserves $code for the HTTP status.)
 */
final class RingwillowException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?int $retryAfter = null,
        public readonly string $errorCode = '',
        public readonly ?string $field = null,
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($message, $status);
    }
}
