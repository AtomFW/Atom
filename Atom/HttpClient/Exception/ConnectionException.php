<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

/**
 * The server could not be reached or the connection broke before a complete response arrived.
 */
class ConnectionException extends HttpClientException
{
}
