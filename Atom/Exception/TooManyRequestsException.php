<?php

declare(strict_types=1);

namespace Atom\Exception;

use Atom\HttpFoundation\HttpStatus;
use Atom\Security\RateLimitDecision;
use RuntimeException;

/**
 * Thrown at the earliest stage of the `Atom` kernel when a client exceeds its `RateLimiter` quota (`HTTP 429`).
 */
final class TooManyRequestsException extends RuntimeException
{
    public function __construct(
        public readonly RateLimitDecision $decision,
        string $message = 'Too Many Requests.',
    ) {
        parent::__construct($message, HttpStatus::TooManyRequests->value);
    }

    public function retryAfterSeconds(): int
    {
        return \max(1, $this->decision->retryAfterSeconds);
    }
}
