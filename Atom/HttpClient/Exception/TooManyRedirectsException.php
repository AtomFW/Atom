<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

/**
 * The server kept redirecting past the configured limit.
 */
class TooManyRedirectsException extends HttpClientException
{
}
