<?php

declare(strict_types=1);

namespace Atom\HttpClient\Exception;

/**
 * The connection, the response, or the awaited condition did not arrive in time.
 */
class TimeoutException extends ConnectionException
{
}
