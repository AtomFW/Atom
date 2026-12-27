<?php

declare(strict_types=1);

namespace Atom\Modules\Cron\Contract;

use Atom\Modules\Cron\CronTaskRecord;

/**
 * Persistence & distributed-locking contract for `Atom\Modules\Cron\CronScheduler`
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

    /**
     * @param string|null $server UUID of the server that ran the task
     */
    public function markExecuted(
        string $name,
        int $executedAtEpoch,
        int $nextDueEpoch,
        int $durationMs,
        bool $succeeded,
        ?string $errorMessage = null,
        ?string $server = null,
    ): void;

    /**
     * Acquires an atomic distributed lease so concurrent cluster nodes never double-run the same task.
     */
    public function acquireLock(string $taskName, string $ownerId, int $nowEpoch, int $ttlSeconds): bool;

    public function releaseLock(string $taskName, string $ownerId): void;

    public function getLastSchedulerTick(): ?int;

    public function setLastSchedulerTick(int $epochSeconds): void;
}
