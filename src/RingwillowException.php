<?php
declare(strict_types=1);

namespace Ringwillow;

final class RingwillowException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $status);
    }
}
