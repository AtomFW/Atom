<?php

declare(strict_types=1);

namespace Atom\Exception;

use Exception;

/**
 * Thrown when the address exists, but only for other HTTP methods (HTTP 405).
 */
final class MethodNotAllowedException extends Exception
{
    /**
     * @param list<string> $allowedMethods Upper-case names, sent to the client in the `Allow` header
     */
    public function __construct(
        public readonly array $allowedMethods,
        string $message = 'This address does not accept this method.',
    ) {
        parent::__construct($message, 405);
    }
}
