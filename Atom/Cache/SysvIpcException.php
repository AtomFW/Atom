<?php

declare(strict_types=1);

namespace Atom\Cache;

/**
 * Exception thrown by System V IPC cache/queue/semaphore components.
 */
final class SysvIpcException extends \RuntimeException
{
    /** There is no room now, but there would be some after removing other entries. */
    public const int MEMORY_FULL = 1;
    /** The value takes more than half of the whole memory, so other entries should not be removed for it. */
    public const int VALUE_TOO_LARGE = 2;

    public function __construct(string $message, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
