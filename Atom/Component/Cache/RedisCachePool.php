<?php

declare(strict_types=1);

namespace Atom\Component\Cache;

use Atom\Async\Async;
use Atom\Async\Exception\AsyncTimeoutException;
use Atom\Async\Semaphore;
use Closure;
use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Throwable;
use Time\Duration;

/**
 * Cache in Redis for a process that serves many visitors at the same time.
 *
 * One connection of the extension `redis` may be used by only one coroutine of Swoole / OpenSwoole at a time; a second one
 * stops the whole worker. So every operation borrows a connection that nobody uses and gives it back right after. When all
 * are taken, the next coroutine waits, because a worker may keep only a limited number of connections and files open.
 *
 * The cache of Symfony does not throw when Redis goes away, it only writes to its log. So every connection has a log of its own,
 * and one that failed is not used again: the extension does not repair it even after Redis is back.
 */
final class RedisCachePool implements TagAwareAdapterInterface
{
    private const int MAX_CONNECTIONS = 32;
    private const int WAIT_SECONDS = 5;
    private const int PAUSE_SECONDS = 5;

    /** @var list<array{AdapterInterface, RedisFailureLog}> */
    private array $idle = [];

    private int $retryAt = 0;

    private ?Semaphore $turns = null;

    /**
     * @param Closure(LoggerInterface): AdapterInterface $connect Makes a cache with its own connection, which writes its errors to the given log
     * @param Closure(Throwable): void $onFailure Told that Redis does not answer; for a few seconds the cache is then empty
     */
    public function __construct(private readonly Closure $connect, private readonly Closure $onFailure)
    {
        $failures = new RedisFailureLog();
        $this->idle[] = [$connect($failures), $failures];
    }

    /**
     * Does all the work on one connection.
     *
     * @template T
     * @param Closure(AdapterInterface): T $work
     * @return T
     */
    public function using(Closure $work): mixed
    {
        if (!Async::isInSwooleCoroutine()) {
            return $this->borrow($work);
        }

        $turns = $this->turns ??= new Semaphore(self::MAX_CONNECTIONS);
        try {
            $turns->acquire(Duration::fromSeconds(self::WAIT_SECONDS));
        } catch (AsyncTimeoutException $e) {
            ($this->onFailure)($e);

            return $work(self::emptyCache());
        }
        try {
            return $this->borrow($work);
        } finally {
            $turns->release();
        }
    }

    /**
     * Closes unused connections. A process about to start others must do it, because they would share its connections.
     */
    public function releaseConnections(): void
    {
        $this->idle = [];
    }

    #[Override]
    public function getItem(mixed $key): CacheItem
    {
        return $this->using(static fn(AdapterInterface $cache): CacheItem => $cache->getItem($key));
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, CacheItem>
     */
    #[Override]
    public function getItems(array $keys = []): iterable
    {
        return $this->using(static fn(AdapterInterface $cache): array => \iterator_to_array($cache->getItems($keys)));
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        return $this->using(static fn(AdapterInterface $cache): bool => $cache->hasItem($key));
    }

    #[Override]
    public function clear(string $prefix = ''): bool
    {
        return $this->using(static fn(AdapterInterface $cache): bool => $cache->clear($prefix));
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        return $this->using(static fn(AdapterInterface $cache): bool => $cache->deleteItem($key));
    }

    /**
     * @param array<int, string> $keys
     */
    #[Override]
    public function deleteItems(array $keys): bool
    {
        return $this->using(static fn(AdapterInterface $cache): bool => $cache->deleteItems($keys));
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->using(static fn(AdapterInterface $cache): bool => $cache->save($item));
    }

    /**
     * Saves at once, because the next operation may use another connection. To save many items together, call `using()`.
     */
    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    #[Override]
    public function commit(): bool
    {
        return true;
    }

    /**
     * @param array<int, string> $tags
     */
    #[Override]
    public function invalidateTags(array $tags): bool
    {
        return $this->using(static fn(AdapterInterface $cache): bool => $cache instanceof TagAwareAdapterInterface && $cache->invalidateTags($tags));
    }

    /**
     * @template T
     * @param Closure(AdapterInterface): T $work
     * @return T
     */
    private function borrow(Closure $work): mixed
    {
        $connection = \array_pop($this->idle) ?? $this->connect();
        if ($connection === null) {
            return $work(self::emptyCache());
        }

        [$cache, $failures] = $connection;
        // After an exception the state of the connection is not known, so it is not used again.
        $result = $work($cache);
        if ($failures->last !== null) {
            // The other unused connections were made before the failure too.
            $this->idle = [];
            ($this->onFailure)($failures->last);

            return $result;
        }
        $this->idle[] = $connection;

        return $result;
    }

    private static function emptyCache(): AdapterInterface
    {
        return new TagAwareAdapter(new NullAdapter());
    }

    /**
     * @return array{AdapterInterface, RedisFailureLog}|null
     */
    private function connect(): ?array
    {
        if ($this->retryAt > \time()) {
            return null;
        }

        try {
            $failures = new RedisFailureLog();

            return [($this->connect)($failures), $failures];
        } catch (Throwable $e) {
            $this->retryAt = \time() + self::PAUSE_SECONDS;
            ($this->onFailure)($e);

            return null;
        }
    }
}
