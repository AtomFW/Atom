<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

use Atom\HttpClient\HttpResponse;

/**
 * The server answered with an error status (4xx or 5xx) and the caller asked for an exception.
 */
final class RequestException extends HttpClientException
{
    public function __construct(public readonly HttpResponse $response)
    {
        parent::__construct(
            \sprintf('HTTP %d returned by %s %s', $response->status, $response->method, $response->safeUrl()),
            $response->status,
        );
    }
}
