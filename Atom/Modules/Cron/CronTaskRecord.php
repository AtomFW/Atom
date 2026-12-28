<?php

declare(strict_types=1);

namespace Atom\Modules\Cron;

use Atom\Config\Settings;
use Time\Duration;

/**
 * Serializable, immutable scheduled task record stored in DB, Redis, File, or Memory (`final readonly`).
 */
final readonly class CronTaskRecord
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $name,
        public string $handler,
        public int $intervalSeconds,
        public array $payload = [],
        public bool $enabled = true,
        public bool $runAsync = true,
        public int $timeoutSeconds = 120,
        public int $lastRunAt = 0,
        public int $nextDueAt = 0,
        public int $lastDurationMs = 0,
        public int $runCount = 0,
        public string $lastStatus = 'pending',
        public ?string $lastError = null,
        /** UUID of the server that ran the task last time */
        public ?string $lastServer = null,
    ) {
    }

    /**
     * The same task after it was run.
     */
    public function afterRun(
        int $executedAt,
        int $nextDueAt,
        int $durationMs,
        bool $succeeded,
        ?string $error,
        ?string $server,
    ): self {
        return clone($this, [
            'lastRunAt' => $executedAt,
            'nextDueAt' => $nextDueAt,
            'lastDurationMs' => \max(0, $durationMs),
            'runCount' => $this->runCount + 1,
            'lastStatus' => $succeeded ? 'ok' : 'failed',
            'lastError' => $succeeded ? null : $error,
            'lastServer' => $server,
        ]);
    }

    public function interval(): Duration
    {
        return Duration::fromSeconds(\max(1, $this->intervalSeconds));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'handler' => $this->handler,
            'interval_seconds' => $this->intervalSeconds,
            'payload' => $this->payload,
            'enabled' => $this->enabled,
            'run_async' => $this->runAsync,
            'timeout_seconds' => $this->timeoutSeconds,
            'last_run_at' => $this->lastRunAt,
            'next_due_at' => $this->nextDueAt,
            'last_duration_ms' => $this->lastDurationMs,
            'run_count' => $this->runCount,
            'last_status' => $this->lastStatus,
            'last_error' => $this->lastError,
            'last_server' => $this->lastServer,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $rawPayload = $row['payload'] ?? [];
        if (\is_string($rawPayload) && $rawPayload !== '') {
            $decoded = \json_decode($rawPayload, true);
            $payload = \is_array($decoded) ? $decoded : [];
        } elseif (\is_array($rawPayload)) {
            $payload = $rawPayload;
        } else {
            $payload = [];
        }

        $saved = Settings::of($row);
        $lastError = $saved->string('last_error');
        $lastServer = $saved->string('last_server');

        return new self(
            name: $saved->string('name'),
            handler: $saved->string('handler'),
            intervalSeconds: \clamp($saved->int('interval_seconds', 60), 1, 31_536_000),
            payload: Settings::of($payload)->all(),
            enabled: $saved->bool('enabled', true),
            runAsync: $saved->bool('run_async', true),
            timeoutSeconds: \clamp($saved->int('timeout_seconds', 120), 1, 86_400),
            lastRunAt: \max(0, $saved->int('last_run_at')),
            nextDueAt: \max(0, $saved->int('next_due_at')),
            lastDurationMs: \max(0, $saved->int('last_duration_ms')),
            runCount: \max(0, $saved->int('run_count')),
            lastStatus: $saved->string('last_status', 'pending'),
            lastError: $lastError !== '' ? $lastError : null,
            lastServer: $lastServer !== '' ? $lastServer : null,
        );
    }
}
