<?php

declare(strict_types=1);

namespace Atom\Async;

use Atom\Async\Exception\AsyncException;
use Atom\Log\T4LOG;
use Closure;
use Throwable;
use Time\Duration;

/**
 * Coroutine-isolated, memory-bounded asynchronous event queue (`O(1)` cleanup, Swoole & Fiber safe).
 *
 * Supports three execution modes:
 * 1. `atTime()` (`AsyncQueueStage::Timed`) — schedules async execution after an optional `\Time\Duration` delay
 *    and returns a `QueuedAsyncEvent` (`Future<T>`) whose result can be awaited/returned.
 * 2. `beforeResponse()` (`AsyncQueueStage::BeforeResponse`) — runs queued async events concurrently right before
 *    returning the HTTP response to the user.
 * 3. `afterResponse()` (`AsyncQueueStage::AfterResponse`) — runs queued async events right AFTER flushing the
 *    response payload to the user when PHP allows (`FPM` / `Swoole` / `OpenSwoole` / `FrankenPHP` / `LiteSpeed`),
 *    or falls back seamlessly when the SAPI requires immediate execution.
 */
final class AsyncEventQueue
{
    private const string COROUTINE_BUCKET_KEY = '_atom_async_event_queue_bucket';

    private int $maxPendingEvents;
    private int $concurrency;
    private bool $deferImmediateFallbackToShutdown;
    private int $sequence = 0;

    /**
     * Root-context bucket used in single-request SAPIs (`FPM` / `CLI`);
     * active Swoole/OpenSwoole coroutines automatically use isolated coroutine context instead.
     *
     * @var array{
     *     timed: array<string, QueuedAsyncEvent<mixed>>,
     *     before: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>,
     *     after: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>
     * }
     */
    private array $rootBucket = [
        'timed' => [],
        'before' => [],
        'after' => [],
    ];

    public function __construct(
        private readonly Async $async,
        private ?RuntimeDetector $runtime = null,
        private readonly ?T4LOG $logger = null,
        int $maxPendingEvents = 2048,
        int $concurrency = 16,
        bool $deferImmediateFallbackToShutdown = false,
    ) {
        $this->maxPendingEvents = \clamp($maxPendingEvents, 16, 65_536);
        $this->concurrency = \clamp($concurrency, 1, 1024);
        $this->deferImmediateFallbackToShutdown = $deferImmediateFallbackToShutdown;
    }

    public function runtime(): RuntimeDetector
    {
        if ($this->runtime === null) {
            $this->runtime = RuntimeDetector::detect();
        }

        return $this->runtime;
    }

    public function withRuntime(RuntimeDetector $runtime): self
    {
        $this->runtime = $runtime;
        return $this;
    }

    /**
     * Enqueues an asynchronous task for `Timed`, `BeforeResponse`, or `AfterResponse` execution.
     *
     * @template T
     * @param callable(): T $task
     * @return QueuedAsyncEvent<T>
     */
    public function enqueue(
        callable $task,
        AsyncQueueStage $stage = AsyncQueueStage::AfterResponse,
        Duration|int|float|null $delay = null,
        string $name = '',
    ): QueuedAsyncEvent {
        $this->assertCapacityAvailable();

        $normalizedDelay = $this->normalizeOptionalDuration($delay);
        $delayNs = $normalizedDelay !== null
            ? (($normalizedDelay->seconds * 1_000_000_000) + $normalizedDelay->nanoseconds)
            : 0;
        $due = $delayNs > 0 ? \hrtime(true) + $delayNs : 0;
        // A delay of centuries does not fit in an integer.
        $dueAtNs = \is_int($due) ? $due : \PHP_INT_MAX;

        $id = 'aq_' . (++$this->sequence);
        $label = $name !== '' ? $name : $id;

        if ($stage === AsyncQueueStage::Timed) {
            $asyncRef = $this->async;
            $loggerRef = $this->logger;

            /** @var Future<T> $future */
            $future = $this->async->spawn(static function () use ($task, $normalizedDelay, $delayNs, $asyncRef, $loggerRef, $label): mixed {
                if ($normalizedDelay !== null && $delayNs > 0) {
                    $asyncRef->sleep($normalizedDelay);
                }

                try {
                    return $task();
                } catch (Throwable $e) {
                    $loggerRef?->captureThrowable($e, 'async_queue.timed', ['event' => $label]);
                    throw $e;
                }
            });

            /** @var QueuedAsyncEvent<T> $queued */
            $queued = new QueuedAsyncEvent(
                id: $id,
                name: $label,
                stage: $stage,
                future: $future,
                delay: $normalizedDelay,
                dueAtNs: $dueAtNs,
            );

            $bucket = $this->readBucket();
            $bucket['timed'][$id] = $queued;
            $this->writeBucket($bucket);

            return $queued;
        }

        /** @var Future<T> $deferredFuture */
        $deferredFuture = new Future();

        /** @var QueuedAsyncEvent<T> $queuedDeferred */
        $queuedDeferred = new QueuedAsyncEvent(
            id: $id,
            name: $label,
            stage: $stage,
            future: $deferredFuture,
            delay: $normalizedDelay,
            dueAtNs: $dueAtNs,
        );

        $deferredFuture->bindCallbacks(
            awaiter: function (?Duration $timeout) use ($stage, $deferredFuture): mixed {
                if (!$deferredFuture->isSettled()) {
                    if ($stage === AsyncQueueStage::BeforeResponse) {
                        $this->flushBeforeResponse($timeout);
                    } else {
                        $this->flushAfterResponse($timeout);
                    }
                }
                return null;
            },
        );

        $closureTask = Closure::fromCallable($task);
        $bucket = $this->readBucket();
        if ($stage === AsyncQueueStage::BeforeResponse) {
            $bucket['before'][$id] = ['event' => $queuedDeferred, 'task' => $closureTask];
        } else {
            $bucket['after'][$id] = ['event' => $queuedDeferred, 'task' => $closureTask];
        }
        $this->writeBucket($bucket);

        return $queuedDeferred;
    }

    /**
     * Schedules an async task to run after `$delay` (or immediately on the Fiber/Swoole loop)
     * and settle its `Future<T>` so the caller can await/return its value.
     *
     * @template T
     * @param callable(): T $task
     * @return QueuedAsyncEvent<T>
     */
    public function atTime(
        callable $task,
        Duration|int|float|null $delay = null,
        string $name = '',
    ): QueuedAsyncEvent {
        return $this->enqueue($task, AsyncQueueStage::Timed, $delay, $name);
    }

    /**
     * Schedules an async task to execute at the end of controller processing, right BEFORE sending the response.
     *
     * @template T
     * @param callable(): T $task
     * @return QueuedAsyncEvent<T>
     */
    public function beforeResponse(
        callable $task,
        Duration|int|float|null $delay = null,
        string $name = '',
    ): QueuedAsyncEvent {
        return $this->enqueue($task, AsyncQueueStage::BeforeResponse, $delay, $name);
    }

    /**
     * Schedules an async task to execute immediately AFTER sending the response to the user when PHP allows
     * (`FPM` / `Swoole` / `OpenSwoole` / `FrankenPHP` / `LiteSpeed`), or safely before exit otherwise.
     *
     * @template T
     * @param callable(): T $task
     * @return QueuedAsyncEvent<T>
     */
    public function afterResponse(
        callable $task,
        Duration|int|float|null $delay = null,
        string $name = '',
    ): QueuedAsyncEvent {
        return $this->enqueue($task, AsyncQueueStage::AfterResponse, $delay, $name);
    }

    /**
     * Awaits all pending `Timed` async tasks and returns their settled values (`id => value`).
     *
     * @return array<string, mixed>
     */
    public function flushTimed(Duration|int|float|null $timeout = null): array
    {
        $bucket = $this->readBucket();
        $timed = $bucket['timed'];
        if ($timed === []) {
            return [];
        }

        $bucket['timed'] = [];
        $this->writeBucket($bucket);

        $dur = $this->normalizeOptionalDuration($timeout);
        $results = [];

        $this->async->run(static function () use ($timed, $dur, &$results): void {
            foreach ($timed as $id => $event) {
                $results[$id] = $event->future->await($dur);
            }
        });

        return $results;
    }

    /**
     * Executes all pending `Timed` and `BeforeResponse` tasks concurrently before flushing the HTTP response.
     *
     * If the current PHP runtime is `ImmediateOnly` and `$deferImmediateFallbackToShutdown` is `false`,
     * `AfterResponse` tasks are also drained here so they are guaranteed to complete before response return.
     *
     * @return array<string, mixed>
     */
    public function flushBeforeResponse(Duration|int|float|null $timeout = null): array
    {
        $results = $this->flushTimed($timeout);

        $bucket = $this->readBucket();
        $beforeEntries = $bucket['before'];
        $bucket['before'] = [];

        $includeAfterHere = $this->runtime()->mustExecuteImmediately() && !$this->deferImmediateFallbackToShutdown;
        $promotedAfterEntries = [];
        if ($includeAfterHere && $bucket['after'] !== []) {
            $promotedAfterEntries = $bucket['after'];
            $bucket['after'] = [];
        }

        $this->writeBucket($bucket);

        if ($beforeEntries !== []) {
            $results = [...$results, ...$this->executeBatch($beforeEntries, 'async_queue.before_response', $timeout)];
        }

        if ($promotedAfterEntries !== []) {
            $results = [...$results, ...$this->executeBatch($promotedAfterEntries, 'async_queue.after_response_immediate', $timeout)];
        }

        return $results;
    }

    /**
     * Executes all pending `AfterResponse` tasks concurrently across Fibers / Swoole coroutines
     * after the user has already received the HTTP response.
     *
     * @return array<string, mixed>
     */
    public function flushAfterResponse(Duration|int|float|null $timeout = null): array
    {
        $bucket = $this->readBucket();
        $afterEntries = $bucket['after'];
        if ($afterEntries === []) {
            return [];
        }

        $bucket['after'] = [];
        $this->writeBucket($bucket);

        return $this->executeBatch($afterEntries, 'async_queue.after_response', $timeout);
    }

    /**
     * Drains every remaining queued task across all stages (used by `register_shutdown_function()` safety net).
     *
     * @return array<string, mixed>
     */
    public function drainAll(Duration|int|float|null $timeout = null): array
    {
        $timedResults = $this->flushTimed($timeout);

        $bucket = $this->readBucket();
        $beforeEntries = $bucket['before'];
        $afterEntries = $bucket['after'];
        $bucket['before'] = [];
        $bucket['after'] = [];
        $this->writeBucket($bucket);

        $beforeResults = $beforeEntries !== []
            ? $this->executeBatch($beforeEntries, 'async_queue.shutdown_before', $timeout)
            : [];
        $afterResults = $afterEntries !== []
            ? $this->executeBatch($afterEntries, 'async_queue.shutdown_after', $timeout)
            : [];

        return [...$timedResults, ...$beforeResults, ...$afterResults];
    }

    public function pendingCount(?AsyncQueueStage $stage = null): int
    {
        $bucket = $this->readBucket();

        return match ($stage) {
            AsyncQueueStage::Timed => \count($bucket['timed']),
            AsyncQueueStage::BeforeResponse => \count($bucket['before']),
            AsyncQueueStage::AfterResponse => \count($bucket['after']),
            null => \count($bucket['timed']) + \count($bucket['before']) + \count($bucket['after']),
        };
    }

    public function clear(): void
    {
        $bucket = $this->readBucket();
        foreach ($bucket['timed'] as $ev) {
            $ev->cancel('AsyncEventQueue cleared.');
        }
        foreach ($bucket['before'] as $entry) {
            $entry['event']->cancel('AsyncEventQueue cleared.');
        }
        foreach ($bucket['after'] as $entry) {
            $entry['event']->cancel('AsyncEventQueue cleared.');
        }

        $this->writeBucket([
            'timed' => [],
            'before' => [],
            'after' => [],
        ]);
    }

    /**
     * @param array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}> $entries
     * @return array<string, mixed>
     */
    private function executeBatch(
        array $entries,
        string $errorSource,
        Duration|int|float|null $timeout = null,
    ): array {
        $asyncRef = $this->async;
        $loggerRef = $this->logger;

        $callables = [];
        foreach ($entries as $id => $item) {
            $event = $item['event'];
            $task = $item['task'];

            if ($event->future->isCancelled()) {
                continue;
            }

            $callables[$id] = static function () use ($event, $task, $asyncRef): mixed {
                if ($event->dueAtNs > 0) {
                    $remainingNs = $event->dueAtNs - \hrtime(true);
                    if ($remainingNs > 0) {
                        $asyncRef->sleep(Duration::fromNanoseconds($remainingNs));
                    }
                }

                return $task();
            };
        }

        if ($callables === []) {
            return [];
        }

        $settled = $this->async->allSettled($callables, $this->concurrency, $timeout);
        $results = [];

        foreach ($settled as $id => $outcome) {
            $event = $entries[$id]['event'];
            if ($outcome['status'] === 'fulfilled') {
                $val = $outcome['value'] ?? null;
                $event->future->resolve($val);
                $results[$id] = $val;
            } else {
                $reason = $outcome['reason'] ?? new AsyncException("Queued task '{$event->name}' failed.");
                $event->future->reject($reason);
                $loggerRef?->captureThrowable($reason, $errorSource, [
                    'event_id' => $event->id,
                    'event_name' => $event->name,
                    'stage' => $event->stage->value,
                ]);
            }
        }

        return $results;
    }

    private function assertCapacityAvailable(): void
    {
        if ($this->pendingCount() >= $this->maxPendingEvents) {
            throw new AsyncException("AsyncEventQueue capacity limit ({$this->maxPendingEvents}) reached.");
        }
    }

    /**
     * @return array{
     *     timed: array<string, QueuedAsyncEvent<mixed>>,
     *     before: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>,
     *     after: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>
     * }
     */
    private function readBucket(): array
    {
        if (Async::isInSwooleCoroutine()) {
            $coroCls = Async::resolveSwooleCoroutineClass();
            if ($coroCls !== null && \method_exists($coroCls, 'getContext')) {
                $ctx = $coroCls::getContext();
                if (($ctx instanceof \ArrayAccess || \is_array($ctx)) && isset($ctx[self::COROUTINE_BUCKET_KEY]) && \is_array($ctx[self::COROUTINE_BUCKET_KEY])) {
                    /** @var array{timed: array<string, QueuedAsyncEvent<mixed>>, before: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>, after: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>} $existing */
                    $existing = $ctx[self::COROUTINE_BUCKET_KEY];
                    return $existing;
                }
            }

            return ['timed' => [], 'before' => [], 'after' => []];
        }

        return $this->rootBucket;
    }

    /**
     * @param array{
     *     timed: array<string, QueuedAsyncEvent<mixed>>,
     *     before: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>,
     *     after: array<string, array{event: QueuedAsyncEvent<mixed>, task: Closure(): mixed}>
     * } $bucket
     */
    private function writeBucket(array $bucket): void
    {
        if (Async::isInSwooleCoroutine()) {
            $coroCls = Async::resolveSwooleCoroutineClass();
            if ($coroCls !== null && \method_exists($coroCls, 'getContext')) {
                $ctx = $coroCls::getContext();
                if ($ctx instanceof \ArrayAccess) {
                    $ctx[self::COROUTINE_BUCKET_KEY] = $bucket;
                    return;
                }
            }
        }

        $this->rootBucket = $bucket;
    }

    private function normalizeOptionalDuration(Duration|int|float|null $duration): ?Duration
    {
        if ($duration === null) {
            return null;
        }
        if ($duration instanceof Duration) {
            return $duration;
        }
        if (\is_int($duration)) {
            return Duration::fromSeconds(\max(0, $duration));
        }

        return Duration::fromNanoseconds((int) \max(0.0, \round($duration * 1_000_000_000)));
    }
}
