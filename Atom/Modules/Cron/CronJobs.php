<?php

declare(strict_types=1);

namespace Atom\Modules\Cron;

use Time\Duration;

/**
 * Stateless task scheduler descriptor using PHP 8.6 `\Time\Duration` intervals
 * with optional half-time early trigger rounding (`CronTimingMode::Early` vs `CronTimingMode::Late`).
 */
final readonly class CronJobs
{
    public const string VERSION = '2.0.0';

    /**
     * @param array<string, array{interval: Duration, callback: callable}> $jobs
     */
    public function __construct(
        private array $jobs = [],
        private CronTimingMode $timingMode = CronTimingMode::Late,
        private float $halfThresholdRatio = 0.5,
    ) {
    }

    public function withJob(string $name, Duration $interval, callable $callback): self
    {
        $updated = $this->jobs;
        $updated[$name] = [
            'interval' => $interval,
            'callback' => $callback,
        ];

        return new self($updated, $this->timingMode, $this->halfThresholdRatio);
    }

    public function withTimingMode(CronTimingMode $mode, float $halfThresholdRatio = 0.5): self
    {
        return new self($this->jobs, $mode, \clamp($halfThresholdRatio, 0.05, 0.95));
    }

    /**
     * Executes jobs due at `$currentEpochSeconds` given `$lastRunMap` and returns updated timestamps.
     *
     * @param array<string, int> $lastRunMap
     * @return array<string, int>
     */
    public function runDue(int $currentEpochSeconds, array $lastRunMap = [], int $tickSeconds = 0): array
    {
        foreach ($this->jobs as $name => $job) {
            $lastRun = $lastRunMap[$name] ?? 0;
            $intervalSec = (int) $job['interval']->seconds;
            $elapsed = $currentEpochSeconds - $lastRun;
            $remaining = $intervalSec - $elapsed;

            $isDue = $lastRun <= 0 || $remaining <= 0;
            if (!$isDue && $this->timingMode === CronTimingMode::Early) {
                $isDue = $tickSeconds > 0
                    ? ($remaining <= (int) \floor($tickSeconds * $this->halfThresholdRatio))
                    : ($elapsed >= (int) \ceil($intervalSec * $this->halfThresholdRatio));
            }

            if ($isDue) {
                ($job['callback'])();
                $lastRunMap[$name] = $currentEpochSeconds;
            }
        }

        return $lastRunMap;
    }
}
