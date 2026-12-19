<?php

declare(strict_types=1);

namespace Atom\Cron\Store;

use Atom\Cron\Contract\CronStoreInterface;
use Atom\Cron\CronTaskRecord;
use Override;

/**
 * Ephemeral in-memory `CronStoreInterface` implementation (ideal for unit tests and stateless CLI schedules).
 */
final class MemoryCronStore implements CronStoreInterface
{
    /** @var array<string, CronTaskRecord> */
    private array $tasks = [];

    /** @var array<string, array{owner: string, expiresAt: int}> */
    private array $locks = [];

    private ?int $lastSchedulerTick = null;

    #[Override]
    public function getDriverName(): string
    {
        return 'memory';
    }

    #[Override]
    public function upsertTask(CronTaskRecord $task): void
    {
        $this->tasks[$task->name] = $task;
    }

    #[Override]
    public function getTask(string $name): ?CronTaskRecord
    {
        return $this->tasks[$name] ?? null;
    }

    #[Override]
    public function listTasks(): iterable
    {
        foreach ($this->tasks as $task) {
            yield $task;
        }
    }

    #[Override]
    public function deleteTask(string $name): bool
    {
        if (!isset($this->tasks[$name])) {
            return false;
        }

        unset($this->tasks[$name], $this->locks[$name]);
        return true;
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
        $existing = $this->tasks[$name] ?? null;
        if ($existing === null) {
            return;
        }

        $this->tasks[$name] = new CronTaskRecord(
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
    }

    #[Override]
    public function acquireLock(string $taskName, string $ownerId, int $nowEpoch, int $ttlSeconds): bool
    {
        $current = $this->locks[$taskName] ?? null;
        if ($current !== null && $current['expiresAt'] > $nowEpoch && $current['owner'] !== $ownerId) {
            return false;
        }

        $this->locks[$taskName] = [
            'owner' => $ownerId,
            'expiresAt' => $nowEpoch + \clamp($ttlSeconds, 1, 86_400),
        ];

        return true;
    }

    #[Override]
    public function releaseLock(string $taskName, string $ownerId): void
    {
        if (isset($this->locks[$taskName]) && $this->locks[$taskName]['owner'] === $ownerId) {
            unset($this->locks[$taskName]);
        }
    }

    #[Override]
    public function getLastSchedulerTick(): ?int
    {
        return $this->lastSchedulerTick;
    }

    #[Override]
    public function setLastSchedulerTick(int $epochSeconds): void
    {
        $this->lastSchedulerTick = $epochSeconds;
    }
}
