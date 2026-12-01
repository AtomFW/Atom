<?php

declare(strict_types=1);

namespace Atom\Cron\Contract;

use Atom\Cron\CronTaskRecord;

/**
 * Persistence & distributed-locking contract for `Atom\Cron\CronScheduler`
 * (`DatabaseCronStore`, `RedisCronStore`, `FileCronStore`, `MemoryCronStore`).
 */
interface CronStoreInterface
{
    public function getDriverName(): string;

    public function upsertTask(CronTaskRecord $task): void;

    public function getTask(string $name): ?CronTaskRecord;

    /**
     * Streams or returns all stored cron tasks with minimal memory overhead.
     *
     * @return iterable<int, CronTaskRecord>
     */
    public function listTasks(): iterable;

    public function deleteTask(string $name): bool;

    public function markExecuted(
        string $name,
        int $executedAtEpoch,
        int $nextDueEpoch,
        int $durationMs,
        bool $succeeded,
        ?string $errorMessage = null,
    ): void;

    /**
     * Acquires an atomic distributed lease so concurrent cluster nodes never double-run the same task.
     */
    public function acquireLock(string $taskName, string $ownerId, int $nowEpoch, int $ttlSeconds): bool;

    public function releaseLock(string $taskName, string $ownerId): void;

    public function getLastSchedulerTick(): ?int;

    public function setLastSchedulerTick(int $epochSeconds): void;
}
