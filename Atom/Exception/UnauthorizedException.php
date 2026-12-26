<?php

declare(strict_types=1);

namespace Atom\Exception;

use Exception;

/**
 * The key or the token sent with the request is not valid (HTTP 401).
 */
final class UnauthorizedException extends Exception
{
    /** @var string */
    protected $message = 'The key is wrong, ended or was removed.';

    /** @var int */
    protected $code = 401;
}
