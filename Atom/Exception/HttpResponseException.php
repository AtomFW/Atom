<?php

declare(strict_types=1);

namespace Atom\Exception;

use Atom\HttpFoundation\HttpStatus;
use Atom\Security\RedirectGuard;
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

    /**
     * Allows the same addresses as `Response::redirect()`.
     *
     * @throws UnsafeRedirectException
     */
    public static function redirect(string $url, int|HttpStatus $status = 302): self
    {
        return self::to(RedirectGuard::forApplication()->check($url), $status);
    }

    /**
     * Leads to another site, as `Response::redirectExternal()`. Never give it an address that came with the request.
     *
     * @throws UnsafeRedirectException
     */
    public static function redirectExternal(string $url, int|HttpStatus $status = 302): self
    {
        return self::to(RedirectGuard::checkExternal($url), $status);
    }

    private static function to(string $safeUrl, int|HttpStatus $status): self
    {
        return new self(
            status: $status instanceof HttpStatus ? $status->value : $status,
            headers: ['Location' => $safeUrl],
        );
    }
}
