<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

use RuntimeException;

/**
 * Base of every exception thrown by `Atom\HttpClient`. Messages never contain credentials or query strings.
 */
class HttpClientException extends RuntimeException
{
}
