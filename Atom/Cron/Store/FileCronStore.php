<?php

declare(strict_types=1);

namespace Atom\Cron\Store;

use Atom\Cron\Contract\CronStoreInterface;
use Atom\Cron\CronTaskRecord;
use Override;
use RuntimeException;

/**
 * Atomic JSON file-backed `CronStoreInterface` stored strictly inside `runtime/cache/cron/`
 * for `noDB` single-server installations without Redis.
 */
final class FileCronStore implements CronStoreInterface
{
    private string $filePath;

    public function __construct(string $filePath)
    {
        $this->filePath = $filePath;
    }

    #[Override]
    public function getDriverName(): string
    {
        return 'file';
    }

    #[Override]
    public function upsertTask(CronTaskRecord $task): void
    {
        $state = $this->readState();
        $state['tasks'][$task->name] = $task->toArray();
        $this->writeState($state);
    }

    #[Override]
    public function getTask(string $name): ?CronTaskRecord
    {
        $state = $this->readState();
        $raw = $state['tasks'][$name] ?? null;

        return \is_array($raw) ? CronTaskRecord::fromArray($raw) : null;
    }

    #[Override]
    public function listTasks(): iterable
    {
        $state = $this->readState();
        foreach ($state['tasks'] as $raw) {
            if (\is_array($raw)) {
                yield CronTaskRecord::fromArray($raw);
            }
        }
    }

    #[Override]
    public function deleteTask(string $name): bool
    {
        $state = $this->readState();
        if (!isset($state['tasks'][$name])) {
            return false;
        }

        unset($state['tasks'][$name], $state['locks'][$name]);
        $this->writeState($state);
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
        $state = $this->readState();
        $raw = $state['tasks'][$name] ?? null;
        if (!\is_array($raw)) {
            return;
        }

        $existing = CronTaskRecord::fromArray($raw);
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

        $state['tasks'][$name] = $updated->toArray();
        $this->writeState($state);
    }

    #[Override]
    public function acquireLock(string $taskName, string $ownerId, int $nowEpoch, int $ttlSeconds): bool
    {
        $state = $this->readState();
        $cur = $state['locks'][$taskName] ?? null;
        if (\is_array($cur) && (int) ($cur['expires_at'] ?? 0) > $nowEpoch && ($cur['owner'] ?? '') !== $ownerId) {
            return false;
        }

        $state['locks'][$taskName] = [
            'owner' => $ownerId,
            'expires_at' => $nowEpoch + \clamp($ttlSeconds, 1, 86_400),
        ];
        $this->writeState($state);
        return true;
    }

    #[Override]
    public function releaseLock(string $taskName, string $ownerId): void
    {
        $state = $this->readState();
        $cur = $state['locks'][$taskName] ?? null;
        if (\is_array($cur) && ($cur['owner'] ?? '') === $ownerId) {
            unset($state['locks'][$taskName]);
            $this->writeState($state);
        }
    }

    #[Override]
    public function getLastSchedulerTick(): ?int
    {
        $state = $this->readState();
        $tick = $state['last_tick'] ?? null;

        return \is_int($tick) && $tick > 0 ? $tick : null;
    }

    #[Override]
    public function setLastSchedulerTick(int $epochSeconds): void
    {
        $state = $this->readState();
        $state['last_tick'] = $epochSeconds;
        $this->writeState($state);
    }

    /**
     * @return array{tasks: array<string, mixed>, locks: array<string, mixed>, last_tick: ?int}
     */
    private function readState(): array
    {
        if (!\is_file($this->filePath)) {
            return ['tasks' => [], 'locks' => [], 'last_tick' => null];
        }

        $handle = \fopen($this->filePath, 'rb');
        if (!\is_resource($handle)) {
            return ['tasks' => [], 'locks' => [], 'last_tick' => null];
        }

        $json = '';
        try {
            \flock($handle, \LOCK_SH);
            while (!\feof($handle)) {
                $chunk = \fread($handle, 65536);
                if ($chunk === false) {
                    break;
                }
                $json .= $chunk;
            }
            \flock($handle, \LOCK_UN);
        } finally {
            \fclose($handle);
        }

        if ($json === '') {
            return ['tasks' => [], 'locks' => [], 'last_tick' => null];
        }

        $decoded = \json_decode($json, true);
        if (!\is_array($decoded)) {
            return ['tasks' => [], 'locks' => [], 'last_tick' => null];
        }

        return [
            'tasks' => \is_array($decoded['tasks'] ?? null) ? $decoded['tasks'] : [],
            'locks' => \is_array($decoded['locks'] ?? null) ? $decoded['locks'] : [],
            'last_tick' => isset($decoded['last_tick']) ? (int) $decoded['last_tick'] : null,
        ];
    }

    /**
     * @param array{tasks: array<string, mixed>, locks: array<string, mixed>, last_tick: ?int} $state
     */
    private function writeState(array $state): void
    {
        $dir = \dirname($this->filePath);
        if (!\is_dir($dir) && !\mkdir($dir, 0750, true) && !\is_dir($dir)) {
            throw new RuntimeException("Unable to create cron state directory: {$dir}");
        }

        $encoded = \json_encode($state, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (!\is_string($encoded)) {
            throw new RuntimeException('Failed to encode cron state JSON.');
        }

        $tmp = $this->filePath . '.tmp.' . \bin2hex(\random_bytes(4));
        if (\file_put_contents($tmp, $encoded, \LOCK_EX) === false) {
            throw new RuntimeException("Failed writing cron state file: {$tmp}");
        }

        if (!\rename($tmp, $this->filePath)) {
            if (\is_file($tmp)) {
                \unlink($tmp);
            }
            throw new RuntimeException("Failed atomic rename for cron state file: {$this->filePath}");
        }
    }
}
