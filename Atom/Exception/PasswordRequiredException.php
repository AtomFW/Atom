<?php

declare(strict_types=1);

namespace Atom\Exception;

use Exception;

/**
 * The person is signed in, but must type the password again before this operation (HTTP 403).
 */
final class PasswordRequiredException extends Exception
{
    /** @var string */
    protected $message = 'Type your password again to do this.';

    /** @var int */
    protected $code = 403;
}
