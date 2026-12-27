<?php

declare(strict_types=1);

namespace Atom\LiveData\Broker;

use Atom\Cache\MemoryCacheManager;
use Atom\Config\Settings;
use Atom\LiveData\Contract\LiveDataBrokerInterface;
use Atom\LiveData\SseEvent;
use Override;
use Time\Duration;

/**
 * Bounded shared-RAM `LiveDataBrokerInterface` (`APCu` / `SysV` / bounded LRU memory) with `O(1)` ring-buffer cap.
 */
final class MemoryLiveDataBroker implements LiveDataBrokerInterface
{
    private MemoryCacheManager $cache;
    private int $maxEventsPerChannel;
    private Duration $channelTtl;

    public function __construct(
        ?MemoryCacheManager $cache = null,
        int $maxEventsPerChannel = 128,
        int|Duration $channelTtl = 3600,
    ) {
        $this->cache = $cache ?? new MemoryCacheManager(namespace: 'atom_livedata', maxItems: 2048);
        $this->maxEventsPerChannel = \clamp($maxEventsPerChannel, 8, 4096);
        $this->channelTtl = $channelTtl instanceof Duration
            ? $channelTtl
            : Duration::fromSeconds(\clamp($channelTtl, 10, 86_400));
    }

    #[Override]
    public function getDriverName(): string
    {
        return 'memory:' . $this->cache->getDriverName();
    }

    #[Override]
    public function publish(string $channel, SseEvent $event): SseEvent
    {
        $safeChan = $this->normalizeChannel($channel);
        $seqKey = "seq:{$safeChan}";
        $ringKey = "ring:{$safeChan}";

        $assignedId = $event->id ?? (string) $this->cache->increment($seqKey, 1, $this->channelTtl);
        $stored = new SseEvent(
            data: $event->data,
            event: $event->event,
            id: $assignedId,
            retryMs: $event->retryMs,
            comment: $event->comment,
        );

        $current = $this->cache->get($ringKey, []);
        $ring = \is_array($current) ? $current : [];
        $ring[] = $stored->toArray();

        if (\count($ring) > $this->maxEventsPerChannel) {
            $ring = \array_slice($ring, -$this->maxEventsPerChannel);
        }

        $this->cache->set($ringKey, $ring, $this->channelTtl);

        return $stored;
    }

    #[Override]
    public function fetchSince(string $channel, ?string $lastEventId = null): array
    {
        $safeChan = $this->normalizeChannel($channel);
        $rawList = $this->cache->get("ring:{$safeChan}", []);
        if (!\is_array($rawList) || $rawList === []) {
            return [];
        }

        $events = [];
        foreach ($rawList as $raw) {
            if (\is_array($raw)) {
                $events[] = SseEvent::fromArray(Settings::of($raw)->all());
            }
        }

        return self::filterAfterId($events, $lastEventId);
    }

    #[Override]
    public function clearChannel(string $channel): void
    {
        $safeChan = $this->normalizeChannel($channel);
        $this->cache->delete("ring:{$safeChan}");
        $this->cache->delete("seq:{$safeChan}");
    }

    /**
     * @param list<SseEvent> $events
     * @return list<SseEvent>
     */
    public static function filterAfterId(array $events, ?string $lastEventId): array
    {
        if ($lastEventId === null || \trim($lastEventId) === '') {
            return $events;
        }

        $needle = \trim($lastEventId);
        $foundIndex = null;
        foreach ($events as $idx => $ev) {
            if ($ev->id === $needle) {
                $foundIndex = $idx;
            }
        }

        if ($foundIndex !== null) {
            return \array_slice($events, $foundIndex + 1);
        }

        if (\ctype_digit($needle)) {
            $minSeq = (int) $needle;
            return \array_values(\array_filter(
                $events,
                static fn(SseEvent $ev): bool => $ev->id !== null && \ctype_digit($ev->id) && (int) $ev->id > $minSeq,
            ));
        }

        return $events;
    }

    private function normalizeChannel(string $channel): string
    {
        return \preg_replace('/[^a-zA-Z0-9._:\-]/', '_', \trim($channel)) ?: 'default';
    }
}
