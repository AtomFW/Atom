<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

/**
 * The address is not allowed: unsupported scheme, or a private network target (SSRF protection).
 */
class BlockedUrlException extends HttpClientException
{
}
