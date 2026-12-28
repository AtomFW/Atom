<?php

declare(strict_types=1);

namespace Atom\Session\Store;

use Atom\Cache\Contract\RedisAdapterInterface;
use Override;

/**
 * Stores sessions in Redis. A short lock keeps parallel requests of the same visitor from undoing each other.
 */
final readonly class RedisSessionStore implements SessionStoreInterface
{
    private const int LOCK_SECONDS = 2;
    private const int LOCK_ATTEMPTS = 50;
    private const int LOCK_PAUSE_MICROSECONDS = 5_000;

    public function __construct(private RedisAdapterInterface $redis)
    {
    }

    #[Override]
    public function read(string $key): ?StoredSessionData
    {
        return StoredSessionData::decode((string) $this->redis->get($key));
    }

    #[Override]
    public function write(string $key, array $changed, array $removed, int $ttlSeconds): bool
    {
        $lockKey = $key . ':lock';
        $locked = $this->lock($lockKey);
        try {
            $data = StoredSessionData::merge($this->read($key), $changed, $removed, $ttlSeconds);

            return $this->redis->set($key, $data->encode(), \max(1, $ttlSeconds));
        } finally {
            if ($locked) {
                $this->redis->del($lockKey);
            }
        }
    }

    #[Override]
    public function delete(string $key): void
    {
        $this->redis->del($key);
    }

    /**
     * Gives up after a quarter of a second: a session saved without the lock is better than a session not saved.
     */
    private function lock(string $lockKey): bool
    {
        for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; $attempt++) {
            if ($this->redis->setNx($lockKey, '1', self::LOCK_SECONDS)) {
                return true;
            }
            \usleep(self::LOCK_PAUSE_MICROSECONDS);
        }

        return false;
    }
}
