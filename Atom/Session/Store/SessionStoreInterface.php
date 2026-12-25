<?php

declare(strict_types=1);

namespace Atom\Session\Store;

/**
 * Session storage shared by all worker processes of a persistent server (Swoole / OpenSwoole).
 *
 * The key is derived from the session identifier, so a listing of the storage does not reveal any identifier.
 */
interface SessionStoreInterface
{
    /**
     * Returns the stored values, or `null` when the session does not exist or has expired.
     */
    public function read(string $key): ?StoredSessionData;

    /**
     * Applies only the changes of one request, so parallel requests of the same visitor do not undo each other.
     *
     * @param array<string, mixed> $changed
     * @param list<string> $removed
     */
    public function write(string $key, array $changed, array $removed, int $ttlSeconds): bool;

    public function delete(string $key): void;
}
