<?php

declare(strict_types=1);

namespace Atom\Component\Task\Driver;

/**
 * Queue backend. Several workers can use it at the same time, because a message belongs to one worker at once.
 */
interface MessageDriverInterface
{
    /**
     * @return iterable<string>
     */
    public function listKeys(): iterable;

    /**
     * @return array<string, mixed>|null
     */
    public function getMessage(string $key): ?array;

    /**
     * @param array<string, mixed> $envelope
     */
    public function saveMessage(array $envelope, string $position = 'append'): string;

    public function remove(string $key): bool;

    /**
     * Takes a ready message for this worker. When the worker stops before `remove()` or `release()`, another one gets
     * the message after `$leaseMs`.
     *
     * @return array<string, mixed>|null Null when the message is gone, not ready yet or taken by another worker
     */
    public function reserve(string $key, int $leaseMs): ?array;

    /**
     * Gives back a reserved message with its new `attempts` and `available_at`, without removing it for a moment.
     *
     * @param array<string, mixed> $envelope
     */
    public function release(array $envelope): void;

    public function isOnline(): bool;
}
