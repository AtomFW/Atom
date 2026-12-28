<?php

declare(strict_types=1);

namespace Atom\Async;

use Time\Duration;

/**
 * Immutable handle representing an asynchronous event scheduled in `AsyncEventQueue`.
 *
 * @template TResult
 */
final readonly class QueuedAsyncEvent
{
    /**
     * @param Future<TResult> $future
     */
    public function __construct(
        public string $id,
        public string $name,
        public AsyncQueueStage $stage,
        public Future $future,
        public ?Duration $delay = null,
        public int $dueAtNs = 0,
    ) {
    }

    /**
     * Awaits and returns the resolved result of this queued async event.
     *
     * @return TResult
     */
    public function await(?Duration $timeout = null): mixed
    {
        return $this->future->await($timeout);
    }

    public function isSettled(): bool
    {
        return $this->future->isSettled();
    }

    public function cancel(string $reason = 'Queued async event cancelled.'): bool
    {
        return $this->future->cancel($reason);
    }
}
