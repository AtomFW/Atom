<?php

declare(strict_types=1);

namespace Atom\Uuid\Exception;

use RuntimeException;

/**
 * Exception thrown when system wall-clock jumps backwards beyond the configured drift tolerance.
 */
final class ClockDriftException extends RuntimeException
{
}
