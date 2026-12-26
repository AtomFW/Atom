<?php

declare(strict_types=1);

namespace Atom\AllowedValue;

use InvalidArgumentException;

/**
 * A list or a value that the table `allowed_values` does not have. The message names the correct ones.
 */
final class AllowedValueException extends InvalidArgumentException
{
}
