<?php

declare(strict_types=1);

namespace Atom\Exception;

use Atom\HttpFoundation\HttpStatus;
use RuntimeException;

/**
 * Ends the current action with a ready response, from any depth of the code and without `exit`.
 *
 * It is not an error, so the kernel does not write it to the log. The content is sent exactly as given.
 */
final class HttpResponseException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $content = '',
        public readonly int $status = 200,
        public readonly array $headers = [],
    ) {
        parent::__construct('The action ended with a ready response.', $status);
    }

    public static function json(mixed $data, int|HttpStatus $status = 200): self
    {
        return new self(
            \json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            $status instanceof HttpStatus ? $status->value : $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    public static function redirect(string $url, int|HttpStatus $status = 302): self
    {
        return new self(
            status: $status instanceof HttpStatus ? $status->value : $status,
            headers: ['Location' => \str_replace(["\r", "\n", "\0"], '', $url)],
        );
    }
}
