<?php

declare(strict_types=1);

namespace Atom\HttpFoundation\Exception;

use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\ResponseFormat;
use RuntimeException;

/**
 * Thrown when strict output format enforcement is active (e.g. `atpi` JSON mode or `livedata` SSE mode)
 * and code attempts to render an HTML view, emit raw HTML markup, or set a conflicting `Content-Type`.
 */
final class ResponseFormatViolationException extends RuntimeException
{
    public function __construct(
        public readonly ResponseFormat $expectedFormat,
        public readonly string $attemptedDescription,
        string $message = '',
        int $code = HttpStatus::NotAcceptable->value,
    ) {
        $resolvedMsg = $message !== ''
            ? $message
            : \sprintf(
                "Response format violation: strict format '%s' (%s) is enforced, cannot emit '%s'.",
                $expectedFormat->value,
                $expectedFormat->contentType(),
                $attemptedDescription,
            );

        parent::__construct($resolvedMsg, $code);
    }
}
