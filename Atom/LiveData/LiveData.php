<?php

declare(strict_types=1);

namespace Atom\LiveData;

use Atom\Async\Async;
use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Cache\MemoryCacheManager;
use Atom\Config\Settings;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\LiveData\Broker\MemoryLiveDataBroker;
use Atom\LiveData\Broker\RedisLiveDataBroker;
use Atom\LiveData\Contract\LiveDataBrokerInterface;
use Generator;
use Stringable;
use Throwable;
use Time\Duration;
use UnexpectedValueException;

/**
 * Core LiveData (`EventSource` / Server-Sent Events) subsystem for Atom (`Atom::$app->liveData`).
 *
 * Powers both dedicated `APP_ATOM_ROLE=livedata` microservice servers and individual real-time SSE
 * routes in hybrid applications with `O(1)` memory generators, automatic `Last-Event-ID` catch-up,
 * non-blocking `Async::sleep()` polling across Fibers & OpenSwoole/Swoole coroutines, and keep-alive heartbeats.
 */
final class LiveData
{
    public const string VERSION = '1.0.0';

    private LiveDataBrokerInterface $broker;
    private Async $async;
    private int $defaultRetryMs;
    private Duration $defaultHeartbeatInterval;
    private Duration $defaultMaxStreamDuration;

    public function __construct(
        ?LiveDataBrokerInterface $broker = null,
        ?Async $async = null,
        int $defaultRetryMs = 3000,
        int|Duration $defaultHeartbeatInterval = 15,
        int|Duration $defaultMaxStreamDuration = 25,
    ) {
        $this->broker = $broker ?? new MemoryLiveDataBroker();
        $this->async = $async ?? new Async();
        $this->defaultRetryMs = \clamp($defaultRetryMs, 100, 300_000);
        $this->defaultHeartbeatInterval = self::toDuration($defaultHeartbeatInterval, 1);
        $this->defaultMaxStreamDuration = self::toDuration($defaultMaxStreamDuration, 0);
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public static function fromConfig(
        array $appConfig = [],
        ?Async $async = null,
        ?MemoryCacheManager $memoryCache = null,
        ?RedisAdapterInterface $redis = null,
    ): self {
        $settings = Settings::of($appConfig)->section('liveData');
        $maxRing = $settings->int('maxChannelBuffer', 128);
        $ttl = $settings->int('channelTtlSeconds', 3600);

        $broker = $redis !== null && $redis->isAvailable()
            ? new RedisLiveDataBroker($redis, $maxRing, $ttl)
            : new MemoryLiveDataBroker($memoryCache, $maxRing, $ttl);

        return new self(
            broker: $broker,
            async: $async,
            defaultRetryMs: $settings->int('retryMs', 3000),
            defaultHeartbeatInterval: $settings->int('heartbeatSeconds', 15),
            defaultMaxStreamDuration: $settings->int('maxStreamSeconds', 25),
        );
    }

    public function broker(): LiveDataBrokerInterface
    {
        return $this->broker;
    }

    public function withBroker(LiveDataBrokerInterface $broker): self
    {
        $this->broker = $broker;
        return $this;
    }

    /**
     * Publishes a real-time event onto `$channel` so connected `EventSource` subscribers receive it immediately.
     */
    public function publish(
        string $channel,
        mixed $payload,
        string $event = 'message',
        ?string $id = null,
        int|Duration|null $retry = null,
    ): SseEvent {
        $sse = SseEvent::data($payload, $event, $id, $retry);
        return $this->broker->publish($channel, $sse);
    }

    /**
     * Returns buffered events on `$channel` published after `$lastEventId`.
     *
     * @return list<SseEvent>
     */
    public function history(string $channel, ?string $lastEventId = null): array
    {
        return $this->broker->fetchSince($channel, $lastEventId);
    }

    /**
     * Configures `$response` as a strict `text/event-stream` SSE response and attaches an `O(1)` memory
     * frame generator for incremental flushing in FPM / FrankenPHP / OpenSwoole / Swoole!
     *
     * @param iterable<mixed>|callable(): iterable<mixed> $eventsOrProducer
     */
    public function stream(
        Response $response,
        iterable|callable $eventsOrProducer,
        int|Duration|null $retry = null,
        bool $sendInitialRetryHint = true,
    ): string {
        $response->lockFormat(ResponseFormat::EventStream, strict: true);
        $response->prepareEventStreamHeaders();

        $retryMs = $retry !== null
            ? ($retry instanceof Duration ? (int) \round(($retry->seconds * 1000) + ($retry->nanoseconds / 1_000_000)) : $retry)
            : $this->defaultRetryMs;

        $generatorFactory = static function () use ($eventsOrProducer, $retryMs, $sendInitialRetryHint): Generator {
            if ($sendInitialRetryHint && $retryMs > 0) {
                yield "retry: {$retryMs}\n\n";
            }

            $iterable = \is_callable($eventsOrProducer) ? $eventsOrProducer() : $eventsOrProducer;
            if (!\is_iterable($iterable)) {
                throw new UnexpectedValueException('The producer of events must return a list or a generator, not ' . \get_debug_type($iterable) . '.');
            }
            foreach ($iterable as $key => $item) {
                if (\connection_aborted() === 1) {
                    break;
                }

                if ($item instanceof SseEvent) {
                    yield $item->toFrame();
                } elseif ($item instanceof Stringable || \is_string($item)) {
                    $str = (string) $item;
                    yield \str_ends_with($str, "\n\n") ? $str : SseEvent::data($str)->toFrame();
                } else {
                    $eventName = \is_string($key) && $key !== '' ? $key : 'message';
                    yield SseEvent::data($item, event: $eventName)->toFrame();
                }
            }
        };

        $response->withStream($generatorFactory, ResponseFormat::EventStream);

        return '';
    }

    /**
     * Streams a named LiveData channel to an `EventSource` client, automatically replaying missed events
     * after `Last-Event-ID`, polling non-blockingly via `Async::sleep()`, and emitting `: heartbeat` frames.
     */
    public function subscribe(
        Request $request,
        Response $response,
        string $channel,
        int|Duration|null $maxDuration = null,
        float|Duration $pollInterval = 0.25,
        int|Duration|null $heartbeatInterval = null,
        int $maxEvents = 0,
    ): string {
        $lastId = $request->getLastEventId();
        $maxDur = $maxDuration !== null ? self::toDuration($maxDuration, 0) : $this->defaultMaxStreamDuration;
        $hbDur = $heartbeatInterval !== null ? self::toDuration($heartbeatInterval, 1) : $this->defaultHeartbeatInterval;
        $pollDur = $pollInterval instanceof Duration
            ? $pollInterval
            : Duration::fromNanoseconds((int) \max(1_000_000.0, \round($pollInterval * 1_000_000_000)));

        $maxDurationNs = ($maxDur->seconds * 1_000_000_000) + $maxDur->nanoseconds;
        $heartbeatNs = ($hbDur->seconds * 1_000_000_000) + $hbDur->nanoseconds;

        $brokerRef = $this->broker;
        $asyncRef = $this->async;

        return $this->stream($response, static function () use (
            $brokerRef,
            $asyncRef,
            $channel,
            $lastId,
            $maxDurationNs,
            $heartbeatNs,
            $pollDur,
            $maxEvents,
        ): Generator {
            $cursorId = $lastId;
            $emittedCount = 0;
            $startNs = \hrtime(true);
            $lastActivityNs = $startNs;

            try {
                while (\connection_aborted() === 0) {
                    $batch = $brokerRef->fetchSince($channel, $cursorId);
                    foreach ($batch as $event) {
                        if ($event->id !== null) {
                            $cursorId = $event->id;
                        }
                        yield $event;
                        $emittedCount++;
                        $lastActivityNs = \hrtime(true);

                        if ($maxEvents > 0 && $emittedCount >= $maxEvents) {
                            return;
                        }
                    }

                    $nowNs = \hrtime(true);
                    if ($maxDurationNs <= 0 || ($nowNs - $startNs) >= $maxDurationNs) {
                        break;
                    }

                    if (($nowNs - $lastActivityNs) >= $heartbeatNs) {
                        yield SseEvent::heartbeat();
                        $lastActivityNs = $nowNs;
                    }

                    $asyncRef->sleep($pollDur);
                }
            } catch (Throwable $e) {
                yield SseEvent::error($e->getMessage(), 'livedata_stream_exception');
            }
        });
    }

    /**
     * Collects all frames of a streamed `Response` into a single wire-formatted `text/event-stream` string
     * (useful when `Atom::handle()` is called synchronously in tests or buffered gateways).
     */
    public static function collectBufferedStream(Response $response): string
    {
        $stream = $response->consumeStream();
        if ($stream === null) {
            return '';
        }

        $buffer = '';
        foreach ($stream as $chunk) {
            $buffer .= (string) $chunk;
        }

        return $buffer;
    }

    private static function toDuration(int|Duration $val, int $minSeconds): Duration
    {
        if ($val instanceof Duration) {
            return $val;
        }

        return Duration::fromSeconds(\max($minSeconds, $val));
    }
}
