<?php

declare(strict_types=1);

namespace Atom\HttpClient\Engine;

use Atom\Async\Exception\AsyncTimeoutException;
use Atom\Async\FiberScheduler;
use Atom\Async\Future;
use Atom\Async\PollSourceInterface;
use Atom\HttpClient\Exception\HttpClientException;
use Closure;
use CurlHandle;
use CurlMultiHandle;
use CurlSharePersistentHandle;
use SplPriorityQueue;
use SplQueue;
use Throwable;
use Time\Duration;

/**
 * Event loop running any number of HTTP transfers at once on one cURL multi handle.
 *
 * - Waiting uses `curl_multi_select()` (PHP's binding of libcurl's `curl_multi_wait()`): the process sleeps
 *   until the network has something to say, without busy polling.
 * - The engine is a poll source of `FiberScheduler`: requests, fibers, timers, and streams advance together,
 *   and a transfer does not occupy a fiber of its own.
 * - Connections, TLS sessions, and cURL handles are reused; HTTP/2 requests to one host share a connection.
 *
 * @internal Use `Atom\HttpClient\HttpClient`.
 */
final class CurlEngine implements PollSourceInterface
{
    private const int MAX_IDLE_HANDLES = 64;

    private ?CurlMultiHandle $multi = null;
    private ?CurlSharePersistentHandle $share = null;

    /** @var array<int, Transfer> Running transfers by cURL handle id */
    private array $active = [];

    /** @var array<string, int> Number of running transfers per host */
    private array $activePerHost = [];

    /** @var array<string, SplQueue<Transfer>> Transfers waiting for a free slot, per host */
    private array $waiting = [];
    private int $waitingCount = 0;

    /** @var SplPriorityQueue<int, int> */
    private SplPriorityQueue $timers;

    /** @var array<int, Closure(): void> */
    private array $timerCallbacks = [];
    private int $timerSequence = 0;

    /** @var SplQueue<Closure(): void> Work postponed until cURL returns control */
    private SplQueue $postponed;

    /** @var list<CurlHandle> */
    private array $idleHandles = [];

    private bool $insideCurl = false;
    private bool $polling = false;

    /**
     * @param FiberScheduler|null $scheduler `null` = the engine drives itself while a future is awaited (Swoole coroutine)
     * @param (Closure(): void)|null $yield Lets another coroutine run when it is already driving this engine
     */
    public function __construct(
        private readonly EngineSettings $settings,
        private readonly ?FiberScheduler $scheduler = null,
        private readonly ?Closure $yield = null,
    ) {
        $this->timers = new SplPriorityQueue();
        $this->postponed = new SplQueue();
    }

    /**
     * @param (Closure(): void)|null $canceller
     * @return Future<mixed>
     */
    public function createFuture(?Closure $canceller = null): Future
    {
        if ($this->scheduler !== null) {
            return $this->scheduler->createAwaitableFuture($canceller);
        }

        $future = new Future();
        $future->bindCallbacks(
            awaiter: function (?Duration $timeout) use ($future): mixed {
                $this->drive($future, $timeout);
                return null;
            },
            canceller: $canceller,
        );

        return $future;
    }

    public function submit(Transfer $transfer): void
    {
        $transfer->queued = true;
        if (!isset($this->waiting[$transfer->hostKey])) {
            /** @var SplQueue<Transfer> $queue */
            $queue = new SplQueue();
            $this->waiting[$transfer->hostKey] = $queue;
        }
        $this->waiting[$transfer->hostKey]->enqueue($transfer);
        $this->waitingCount++;
        $this->scheduler?->attachPollSource($this);
    }

    /**
     * Pushes queued requests out without waiting, so they travel while the caller does something else.
     */
    public function kick(): void
    {
        if (!$this->polling && !$this->insideCurl) {
            $this->poll(0.0);
        }
    }

    /**
     * Stops a transfer. Its `onDone` is not called afterwards.
     */
    public function abort(Transfer $transfer): void
    {
        if ($transfer->aborted) {
            return;
        }
        $transfer->aborted = true;

        if ($transfer->queued) {
            return; // Skipped when its turn comes
        }

        if ($this->insideCurl) {
            $this->postpone(fn() => $this->release($transfer));
        } else {
            $this->release($transfer);
        }
    }

    /**
     * Runs `$callback` after `$seconds` (retry back-off, polling intervals).
     *
     * @param Closure(): void $callback
     */
    public function delay(float $seconds, Closure $callback): int
    {
        $id = ++$this->timerSequence;
        $this->timerCallbacks[$id] = $callback;
        $this->timers->insert($id, -(\hrtime(true) + (int) (\max(0.0, $seconds) * 1e9)));
        $this->scheduler?->attachPollSource($this);

        return $id;
    }

    public function cancelDelay(int $timerId): void
    {
        unset($this->timerCallbacks[$timerId]);
    }

    /**
     * Runs `$callback` as soon as cURL is not executing (a cURL callback must not call back into cURL).
     *
     * @param Closure(): void $callback
     */
    public function postpone(Closure $callback): void
    {
        $this->postponed->enqueue($callback);
        $this->scheduler?->attachPollSource($this);
    }

    public function pause(Transfer $transfer): void
    {
        if ($transfer->handle !== null) {
            \curl_pause($transfer->handle, \CURLPAUSE_RECV);
        }
    }

    public function resume(Transfer $transfer): void
    {
        if ($transfer->handle === null || $transfer->aborted) {
            return;
        }

        // Unpausing may deliver buffered data at once, that is run the write callback right here.
        $before = $this->insideCurl;
        $this->insideCurl = true;
        try {
            \curl_pause($transfer->handle, \CURLPAUSE_CONT);
        } finally {
            $this->insideCurl = $before;
        }
    }

    #[\Override]
    public function hasPending(): bool
    {
        return $this->active !== []
            || $this->waitingCount > 0
            || $this->timerCallbacks !== []
            || !$this->postponed->isEmpty();
    }

    #[\Override]
    public function poll(float $maxWaitSeconds): void
    {
        if ($this->insideCurl) {
            throw new HttpClientException(
                'A synchronous HTTP request cannot be awaited inside a progress or body callback of another request.',
            );
        }

        $this->polling = true;
        try {
            if (!$this->step() && $maxWaitSeconds > 0.0 && $this->hasPending()) {
                $this->wait($maxWaitSeconds);
                $this->step();
            }
        } finally {
            $this->polling = false;
        }

        if (!$this->hasPending()) {
            $this->scheduler?->detachPollSource($this);
        }
    }

    /**
     * @return array{active: int, waiting: int, idleHandles: int, persistentConnections: bool}
     */
    public function stats(): array
    {
        return [
            'active' => \count($this->active),
            'waiting' => $this->waitingCount,
            'idleHandles' => \count($this->idleHandles),
            'persistentConnections' => $this->settings->persistentConnections,
        ];
    }

    /**
     * @param Future<mixed> $future
     */
    private function drive(Future $future, ?Duration $timeout): void
    {
        $seconds = $timeout !== null ? $timeout->seconds + ($timeout->nanoseconds / 1e9) : null;
        $deadline = $seconds !== null ? \hrtime(true) + (int) ($seconds * 1e9) : null;

        while ($future->isPending()) {
            $left = $deadline !== null ? ($deadline - \hrtime(true)) / 1e9 : 1.0;
            if ($left <= 0.0) {
                $ms = \round((float) $seconds * 1000, 2);
                $future->reject(new AsyncTimeoutException("Async operation timed out after {$ms} ms."));
                return;
            }

            if ($this->polling && $this->yield !== null) {
                ($this->yield)();
                continue;
            }

            if (!$this->hasPending()) {
                throw new HttpClientException('Deadlock detected: nothing is in progress that could settle the awaited request.');
            }

            $this->poll(\min($left, 1.0));
        }
    }

    /**
     * One non-blocking round.
     *
     * @return bool Whether anything has been settled or handed to a caller
     */
    private function step(): bool
    {
        $progress = $this->fireTimers();
        $this->startWaiting();

        $multi = $this->multi;
        if ($this->active !== [] && $multi !== null) {
            $running = 0;
            $this->insideCurl = true;
            try {
                \curl_multi_exec($multi, $running);
            } finally {
                $this->insideCurl = false;
            }

            while (($message = \curl_multi_info_read($multi)) !== false) {
                if ($message['handle'] instanceof CurlHandle && \is_int($message['result'])) {
                    $this->finish($message['handle'], $message['result']);
                }
            }
        }

        // Only what is queued now: callbacks may add more, and that belongs to the next round.
        for ($i = $this->postponed->count(); $i > 0 && !$this->postponed->isEmpty(); $i--) {
            $progress = true;
            $callback = $this->postponed->dequeue();
            $callback();
        }

        return $progress;
    }

    private function wait(float $maxWaitSeconds): void
    {
        $wait = \min($maxWaitSeconds, $this->secondsToNextTimer() ?? $maxWaitSeconds);
        if ($wait <= 0.0) {
            return;
        }

        if ($this->active === [] || $this->multi === null) {
            \usleep((int) \ceil($wait * 1e6));
            return;
        }

        $startedAt = \hrtime(true);
        $ready = \curl_multi_select($this->multi, \max(0.001, $wait));

        // Without a socket yet (name resolution in progress) cURL returns at once: a short nap prevents a busy loop.
        if ($ready <= 0 && $wait > 0.0005 && \hrtime(true) - $startedAt < 200_000) {
            \usleep(500);
        }
    }

    private function startWaiting(): void
    {
        while ($this->waitingCount > 0 && \count($this->active) < $this->settings->maxConcurrent) {
            $startedAny = false;

            // One transfer per host in turn, so a host with a long queue does not starve the others.
            foreach ($this->waiting as $hostKey => $queue) {
                if (\count($this->active) >= $this->settings->maxConcurrent) {
                    break;
                }
                if (($this->activePerHost[$hostKey] ?? 0) >= $this->settings->maxPerHost) {
                    continue;
                }

                $transfer = $queue->dequeue();
                $transfer->queued = false;
                $this->waitingCount--;
                if ($queue->isEmpty()) {
                    unset($this->waiting[$hostKey]);
                }

                $startedAny = true;
                if (!$transfer->aborted) {
                    $this->start($transfer);
                }
            }

            if (!$startedAny) {
                return;
            }
        }
    }

    private function start(Transfer $transfer): void
    {
        $handle = \array_pop($this->idleHandles) ?? \curl_init();
        $transfer->handle = $handle;

        try {
            $applied = \curl_setopt_array($handle, $transfer->options + [
                \CURLOPT_HEADERFUNCTION => static function (CurlHandle $ch, string $line) use ($transfer): int {
                    return self::guarded($transfer, static fn() => $transfer->receiveHeader($line)) ? \strlen($line) : 0;
                },
                \CURLOPT_WRITEFUNCTION => static function (CurlHandle $ch, string $chunk) use ($transfer): int {
                    return self::guarded($transfer, static fn() => $transfer->receiveBody($chunk)) ? \strlen($chunk) : 0;
                },
            ]);
            if ($this->settings->persistentConnections) {
                \curl_setopt($handle, \CURLOPT_SHARE, $this->share ??= self::openShare());
            }
            $error = $applied ? '' : \curl_error($handle);
        } catch (Throwable $e) {
            $applied = false;
            $error = $e->getMessage();
        }

        if (!$applied) {
            $transfer->handle = null;
            $transfer->failure = new HttpClientException('cURL rejected the request options: ' . $error);
            $this->postpone(static fn() => ($transfer->onDone)($transfer));
            return;
        }

        $this->active[\spl_object_id($handle)] = $transfer;
        $this->activePerHost[$transfer->hostKey] = ($this->activePerHost[$transfer->hostKey] ?? 0) + 1;
        \curl_multi_add_handle($this->multi ??= $this->openMulti(), $handle);
    }

    /**
     * Runs a callback called by cURL. An exception must not fly through cURL: it is kept and the transfer is stopped.
     *
     * @param Closure(): void $callback
     */
    private static function guarded(Transfer $transfer, Closure $callback): bool
    {
        if ($transfer->aborted || $transfer->failure !== null) {
            return false;
        }

        try {
            $callback();
            return true;
        } catch (Throwable $e) {
            $transfer->failure = $e;
            return false;
        }
    }

    private function finish(CurlHandle $handle, int $errno): void
    {
        $transfer = $this->active[\spl_object_id($handle)] ?? null;
        if ($transfer === null) {
            return;
        }

        $transfer->errno = $errno;
        $transfer->error = $errno !== 0 ? (\curl_error($handle) ?: (string) \curl_strerror($errno)) : '';
        $info = \curl_getinfo($handle);
        $transfer->info = \is_array($info) ? $info : [];
        $this->release($transfer);

        $this->postpone(static function () use ($transfer): void {
            if ($transfer->aborted) {
                return;
            }
            if ($transfer->errno === 0 && $transfer->failure === null) {
                try {
                    $transfer->start();
                } catch (Throwable $e) {
                    $transfer->failure = $e;
                }
            }
            ($transfer->onDone)($transfer);
        });
    }

    private function release(Transfer $transfer): void
    {
        $handle = $transfer->handle;
        if ($handle === null) {
            return;
        }

        $transfer->handle = null;
        unset($this->active[\spl_object_id($handle)]);

        $left = ($this->activePerHost[$transfer->hostKey] ?? 1) - 1;
        if ($left > 0) {
            $this->activePerHost[$transfer->hostKey] = $left;
        } else {
            unset($this->activePerHost[$transfer->hostKey]);
        }

        if ($this->multi !== null) {
            \curl_multi_remove_handle($this->multi, $handle);
        }

        // The reset also drops the callbacks, which point back to the transfer.
        \curl_reset($handle);
        if (\count($this->idleHandles) < self::MAX_IDLE_HANDLES) {
            $this->idleHandles[] = $handle;
        }
    }

    private function fireTimers(): bool
    {
        $fired = false;
        while (($timer = $this->nextTimer()) !== null && $timer['at'] <= \hrtime(true)) {
            $this->timers->extract();
            $callback = $this->timerCallbacks[$timer['id']];
            unset($this->timerCallbacks[$timer['id']]);
            $callback();
            $fired = true;
        }

        return $fired;
    }

    private function secondsToNextTimer(): ?float
    {
        $timer = $this->nextTimer();

        return $timer === null ? null : ($timer['at'] - \hrtime(true)) / 1e9;
    }

    /**
     * Leaves the timer in the queue, but removes the cancelled ones before it.
     *
     * @return array{id: int, at: int}|null
     */
    private function nextTimer(): ?array
    {
        $this->timers->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        while (!$this->timers->isEmpty()) {
            $timer = $this->timers->top();
            if (\is_array($timer) && isset($this->timerCallbacks[$timer['data']])) {
                return ['id' => $timer['data'], 'at' => -$timer['priority']];
            }
            $this->timers->extract(); // Cancelled
        }

        return null;
    }

    private function openMulti(): CurlMultiHandle
    {
        $multi = \curl_multi_init();
        \curl_multi_setopt($multi, \CURLMOPT_PIPELINING, \CURLPIPE_MULTIPLEX);
        \curl_multi_setopt($multi, \CURLMOPT_MAXCONNECTS, $this->settings->maxIdleConnections);

        return $multi;
    }

    /**
     * Keeps DNS answers, TLS sessions, and open connections between requests served by the same PHP worker.
     */
    private static function openShare(): CurlSharePersistentHandle
    {
        return \curl_share_init_persistent([
            \CURL_LOCK_DATA_DNS,
            \CURL_LOCK_DATA_SSL_SESSION,
            \CURL_LOCK_DATA_CONNECT,
        ]);
    }
}
