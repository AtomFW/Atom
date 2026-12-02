<?php

declare(strict_types=1);

namespace Atom\Atpi\Exception;

use Atom\Atpi\AtpiErrorCode;
use Atom\HttpFoundation\HttpStatus;
use RuntimeException;
use Throwable;

/**
 * Structured domain/HTTP exception rendered automatically as a clean JSON `AtpiEnvelope` by `Atom\Atpi\Atpi`.
 */
class AtpiException extends RuntimeException
{
    public readonly HttpStatus $httpStatus;

    /**
     * @param array<string, mixed>|null $details
     */
    public function __construct(
        public readonly AtpiErrorCode $errorCode,
        string $message = '',
        ?HttpStatus $httpStatus = null,
        public readonly ?array $details = null,
        ?Throwable $previous = null,
    ) {
        $resolvedStatus = $httpStatus ?? $errorCode->httpStatus();
        $this->httpStatus = $resolvedStatus;
        $resolvedMessage = $message !== '' ? $message : $resolvedStatus->reasonPhrase();

        parent::__construct($resolvedMessage, $resolvedStatus->value, $previous);
    }
}
