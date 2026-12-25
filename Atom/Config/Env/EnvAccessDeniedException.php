<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use RuntimeException;

/**
 * Thrown when reading or changing an environment variable is refused; the message never contains a value.
 */
final class EnvAccessDeniedException extends RuntimeException
{
}
