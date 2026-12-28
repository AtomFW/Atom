<?php

declare(strict_types=1);

namespace Atom\Uuid\Exception;

use InvalidArgumentException;

/**
 * Exception thrown when parsing, decoding, or constructing a malformed or out-of-range UID.
 */
final class InvalidUidException extends InvalidArgumentException
{
}
