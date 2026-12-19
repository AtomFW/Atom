<?php

declare(strict_types=1);

namespace Atom\Exception;

use Atom\HttpFoundation\HttpStatus;
use RuntimeException;

/**
 * Thrown at the earliest stage of the `Atom` kernel when an incoming HTTP body exceeds `app.security.maxBodyBytes` (`HTTP 413`).
 */
final class PayloadTooLargeException extends RuntimeException
{
    public function __construct(
        public readonly int $actualBytes,
        public readonly int $maxAllowedBytes,
        string $message = '',
    ) {
        $resolved = $message !== ''
            ? $message
            : \sprintf('Request payload (%d bytes) exceeds maximum allowed limit (%d bytes).', $actualBytes, $maxAllowedBytes);

        parent::__construct($resolved, HttpStatus::PayloadTooLarge->value);
    }
}
