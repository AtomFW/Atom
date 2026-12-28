<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

/**
 * The (decompressed) response body exceeded the configured size limit.
 */
class ResponseTooLargeException extends HttpClientException
{
}
