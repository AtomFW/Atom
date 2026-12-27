<?php

declare(strict_types=1);

namespace Atom\Modules\Queue\Driver;

use Atom\Async\Async;
use Atom\Config\Settings;
use Closure;
use Redis;

/**
 * Redis queue driver supporting both injected \Redis instances and lazy factory closures
 * for non-blocking initialization in Swoole and unit tests.
 */
final class RedisDriver implements MessageDriverInterface
{
    private ?Redis $redis = null;
    /** @var (Closure(): Redis)|null */
    private ?Closure $factory = null;

    /** @var array<string, string> Tokens of the messages reserved by this worker */
    private array $locks = [];

    /**
     * @param Redis|Closure(): Redis $redisOrFactory
     */
    public function __construct(
        Redis|Closure $redisOrFactory,
        private readonly string $queueName = 'default',
    ) {
        if ($redisOrFactory instanceof Redis) {
            $this->redis = $redisOrFactory;
        } else {
            $this->factory = $redisOrFactory;
        }
    }

    /**
     * A connection may be used by only one coroutine at a time, so every coroutine makes its own, closed when it ends.
     */
    private function client(): Redis
    {
        $factory = $this->factory;
        $coroutine = $factory !== null ? Async::currentSwooleContext() : null;
        if ($factory !== null && $coroutine !== null) {
            $name = self::class . \spl_object_id($this);
            $redis = $coroutine[$name] ?? null;
            if (!$redis instanceof Redis) {
                $redis = $factory();
                $coroutine[$name] = $redis;
            }

            return $redis;
        }

        return $this->redis ??= $factory !== null
            ? $factory()
            : throw new \RuntimeException('Redis connection factory is not configured.');
    }

    private function listKey(): string
    {
        return "queue:{$this->queueName}:list";
    }

    private function msgKey(string $id): string
    {
        return "queue:{$this->queueName}:msg:{$id}";
    }

    private function lockKey(string $id): string
    {
        return "queue:{$this->queueName}:lock:{$id}";
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function listKeys(): iterable
    {
        $keys = $this->client()->lRange($this->listKey(), 0, -1);
        return \is_array($keys) ? Settings::texts($keys) : [];
    }

    #[\Override]
    public function getMessage(string $key): ?array
    {
        $raw = $this->client()->get($this->msgKey($key));
        if (!\is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = \json_decode($raw, true);
        return \is_array($decoded) ? Settings::of($decoded)->all() : null;
    }

    #[\Override]
    public function saveMessage(array $envelope, string $position = 'append'): string
    {
        $client = $this->client();
        $id = Settings::of($envelope)->string('id') ?: \bin2hex(\random_bytes(8));
        $envelope['id'] = $id;
        $raw = \json_encode($envelope, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);

        $client->set($this->msgKey($id), $raw);
        if ($position === 'prepend') {
            $client->lPush($this->listKey(), $id);
        } else {
            $client->rPush($this->listKey(), $id);
        }

        return $id;
    }

    #[\Override]
    public function remove(string $key): bool
    {
        $client = $this->client();
        $client->del($this->msgKey($key));
        $client->lRem($this->listKey(), $key, 0);
        $this->unlock($key);
        return true;
    }

    #[\Override]
    public function reserve(string $key, int $leaseMs): ?array
    {
        $token = \bin2hex(\random_bytes(16));
        if ($this->client()->set($this->lockKey($key), $token, ['nx', 'px' => \max(1, $leaseMs)]) !== true) {
            return null;
        }
        $this->locks[$key] = $token;

        // Read again, because the previous owner of the lock could finish or postpone the message.
        $envelope = $this->getMessage($key);
        if ($envelope === null || Settings::of($envelope)->int('available_at') > (int) (\microtime(true) * 1000)) {
            $this->unlock($key);

            return null;
        }

        return $envelope;
    }

    #[\Override]
    public function release(array $envelope): void
    {
        $id = Settings::of($envelope)->string('id');
        $raw = \json_encode($envelope, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);

        $this->client()->set($this->msgKey($id), $raw);
        $this->unlock($id);
    }

    /**
     * Removes only the lock of this worker. After a long task the message may already belong to another one.
     */
    private function unlock(string $id): void
    {
        $token = $this->locks[$id] ?? null;
        unset($this->locks[$id]);
        if ($token !== null) {
            $this->client()->eval(
                "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end return 0",
                [$this->lockKey($id), $token],
                1,
            );
        }
    }

    #[\Override]
    public function isOnline(): bool
    {
        try {
            $pong = $this->client()->ping();
            return $pong === true || $pong === '+PONG' || $pong === 'PONG';
        } catch (\Throwable) {
            return false;
        }
    }
}
