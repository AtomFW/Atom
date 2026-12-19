<?php

declare(strict_types=1);

namespace Atom\LiveData\Contract;

use Atom\LiveData\SseEvent;

/**
 * Bounded event-ring broker contract supporting `EventSource` (`Last-Event-ID`) catch-up and real-time polling
 * across Redis (`RedisLiveDataBroker`) or shared RAM (`MemoryLiveDataBroker`).
 */
interface LiveDataBrokerInterface
{
    public function getDriverName(): string;

    /**
     * Publishes an event onto `$channel` (auto-assigning a monotonic sequential ID when `$event->id === null`)
     * and returns the stored `SseEvent`.
     */
    public function publish(string $channel, SseEvent $event): SseEvent;

    /**
     * Fetches events published on `$channel` strictly AFTER `$lastEventId` (or all buffered events when `null`).
     *
     * @return list<SseEvent>
     */
    public function fetchSince(string $channel, ?string $lastEventId = null): array;

    public function clearChannel(string $channel): void;
}
