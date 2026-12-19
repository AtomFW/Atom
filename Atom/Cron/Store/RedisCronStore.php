<?php

declare(strict_types=1);

namespace Atom\Cron\Store;

use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Cron\Contract\CronStoreInterface;
use Atom\Cron\CronTaskRecord;
use Override;

/**
 * Distributed Redis-backed `CronStoreInterface` using `RedisAdapterInterface`
 * (`ext-redis`, PHP 8.6 `\Io\Poll` RESP2 sockets, or `InMemoryRedisAdapter`)
 * with atomic `SET NX EX` distributed locks across cluster nodes.
 */
final readonly class RedisCronStore implements CronStoreInterface
{
    private const string TASKS_HASH_KEY = 'tasks';
    private const string LAST_TICK_KEY = 'meta:last_tick';
    private const string LOCK_KEY_PREFIX = 'lock:';

    public function __construct(
        private RedisAdapterInterface $redis,
    ) {}

    #[Override]
    public function getDriverName(): string
    {
        return 'redis:' . $this->redis->getDriverName();
    }

    #[Override]
    public function upsertTask(CronTaskRecord $task): void
    {
        $json = \json_encode($task->toArray(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (\is_string($json)) {
            $this->redis->hSet(self::TASKS_HASH_KEY, $task->name, $json);
        }
    }

    #[Override]
    public function getTask(string $name): ?CronTaskRecord
    {
        $raw = $this->redis->hGet(self::TASKS_HASH_KEY, $name);
        if ($raw === null || $raw === '') {
            return null;
        }

        $decoded = \json_decode($raw, true);
        return \is_array($decoded) ? CronTaskRecord::fromArray($decoded) : null;
    }

    #[Override]
    public function listTasks(): iterable
    {
        $all = $this->redis->hGetAll(self::TASKS_HASH_KEY);
        foreach ($all as $raw) {
            $decoded = \json_decode($raw, true);
            if (\is_array($decoded)) {
                yield CronTaskRecord::fromArray($decoded);
            }
        }
    }

    #[Override]
    public function deleteTask(string $name): bool
    {
        $removed = $this->redis->hDel(self::TASKS_HASH_KEY, $name);
        $this->redis->del(self::LOCK_KEY_PREFIX . $name);

        return $removed > 0;
    }

    #[Override]
    public function markExecuted(
        string $name,
        int $executedAtEpoch,
        int $nextDueEpoch,
        int $durationMs,
        bool $succeeded,
        ?string $errorMessage = null,
    ): void {
        $existing = $this->getTask($name);
        if ($existing === null) {
            return;
        }

        $updated = new CronTaskRecord(
            name: $existing->name,
            handler: $existing->handler,
            intervalSeconds: $existing->intervalSeconds,
            payload: $existing->payload,
            enabled: $existing->enabled,
            runAsync: $existing->runAsync,
            timeoutSeconds: $existing->timeoutSeconds,
            lastRunAt: $executedAtEpoch,
            nextDueAt: $nextDueEpoch,
            lastDurationMs: \max(0, $durationMs),
            runCount: $existing->runCount + 1,
            lastStatus: $succeeded ? 'ok' : 'failed',
            lastError: $succeeded ? null : $errorMessage,
        );

        $this->upsertTask($updated);
    }

    #[Override]
    public function acquireLock(string $taskName, string $ownerId, int $nowEpoch, int $ttlSeconds): bool
    {
        $lockKey = self::LOCK_KEY_PREFIX . $taskName;
        $ttl = \clamp($ttlSeconds, 1, 86_400);

        if ($this->redis->setNx($lockKey, $ownerId, $ttl)) {
            return true;
        }

        return $this->redis->get($lockKey) === $ownerId;
    }

    #[Override]
    public function releaseLock(string $taskName, string $ownerId): void
    {
        $lockKey = self::LOCK_KEY_PREFIX . $taskName;
        if ($this->redis->get($lockKey) === $ownerId) {
            $this->redis->del($lockKey);
        }
    }

    #[Override]
    public function getLastSchedulerTick(): ?int
    {
        $raw = $this->redis->get(self::LAST_TICK_KEY);
        if ($raw === null || !\ctype_digit($raw)) {
            return null;
        }

        $val = (int) $raw;
        return $val > 0 ? $val : null;
    }

    #[Override]
    public function setLastSchedulerTick(int $epochSeconds): void
    {
        $this->redis->set(self::LAST_TICK_KEY, (string) $epochSeconds);
    }
}
