<?php

declare(strict_types=1);

namespace Atom\LiveData\Broker;

use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Config\Settings;
use Atom\LiveData\Contract\LiveDataBrokerInterface;
use Atom\LiveData\SseEvent;
use Override;

/**
 * Distributed Redis-backed `LiveDataBrokerInterface` using bounded Redis lists (`rPush` with `maxLength`)
 * and `publish()` notifications for horizontal scaling across microservices and OpenSwoole workers.
 */
final readonly class RedisLiveDataBroker implements LiveDataBrokerInterface
{
    private int $maxEventsPerChannel;
    private int $ttlSeconds;

    public function __construct(
        private RedisAdapterInterface $redis,
        int $maxEventsPerChannel = 128,
        int $ttlSeconds = 3600,
    ) {
        $this->maxEventsPerChannel = \clamp($maxEventsPerChannel, 8, 4096);
        $this->ttlSeconds = \clamp($ttlSeconds, 10, 86_400);
    }

    #[Override]
    public function getDriverName(): string
    {
        return 'redis:' . $this->redis->getDriverName();
    }

    #[Override]
    public function publish(string $channel, SseEvent $event): SseEvent
    {
        $safeChan = $this->normalizeChannel($channel);
        $seqKey = "livedata:seq:{$safeChan}";
        $ringKey = "livedata:ring:{$safeChan}";

        $assignedId = $event->id ?? (string) $this->redis->incr($seqKey, $this->ttlSeconds);
        $stored = new SseEvent(
            data: $event->data,
            event: $event->event,
            id: $assignedId,
            retryMs: $event->retryMs,
            comment: $event->comment,
        );

        $encoded = \json_encode($stored->toArray(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (\is_string($encoded)) {
            $this->redis->rPush($ringKey, $encoded, $this->maxEventsPerChannel);
            $this->redis->publish("livedata:pub:{$safeChan}", $encoded);
        }

        return $stored;
    }

    #[Override]
    public function fetchSince(string $channel, ?string $lastEventId = null): array
    {
        $safeChan = $this->normalizeChannel($channel);
        $rawItems = $this->redis->lRange("livedata:ring:{$safeChan}", 0, -1);
        if ($rawItems === []) {
            return [];
        }

        $events = [];
        foreach ($rawItems as $json) {
            $decoded = \json_decode($json, true);
            if (\is_array($decoded)) {
                $events[] = SseEvent::fromArray(Settings::of($decoded)->all());
            }
        }

        return MemoryLiveDataBroker::filterAfterId($events, $lastEventId);
    }

    #[Override]
    public function clearChannel(string $channel): void
    {
        $safeChan = $this->normalizeChannel($channel);
        $this->redis->del("livedata:ring:{$safeChan}", "livedata:seq:{$safeChan}");
    }

    private function normalizeChannel(string $channel): string
    {
        return \preg_replace('/[^a-zA-Z0-9._:\-]/', '_', \trim($channel)) ?: 'default';
    }
}
