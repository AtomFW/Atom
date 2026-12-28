<?php

declare(strict_types=1);

namespace Atom\Component\Cache;

use Override;
use Psr\Log\AbstractLogger;
use RedisException;
use Stringable;
use Throwable;

/**
 * Remembers that a connection to Redis failed, because the cache of Symfony tells it only to its log.
 *
 * Other entries, for example about a value that cannot be saved, do not concern the connection and are left out.
 */
final class RedisFailureLog extends AbstractLogger
{
    public private(set) ?Throwable $last = null;

    /**
     * @param array<array-key, mixed> $context
     */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        if ($exception instanceof RedisException) {
            $this->last = $exception;
        }
    }
}
