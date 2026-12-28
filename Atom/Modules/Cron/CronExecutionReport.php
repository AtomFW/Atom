<?php

declare(strict_types=1);

namespace Atom\Modules\Cron;

/**
 * Immutable summary returned after a `CronScheduler::runDue()` invocation.
 */
final readonly class CronExecutionReport
{
    /**
     * @param list<string> $executedTasks
     * @param array<string, string> $skippedTasks `name => skipReason`
     * @param array<string, string> $failedTasks `name => errorMessage`
     * @param array<string, string> $dueReasons `name => triggerReason`
     */
    public function __construct(
        public bool $enabled,
        public int $evaluatedAtEpoch,
        public int $effectiveTickSeconds,
        public CronTimingMode $timingMode,
        public int $evaluatedCount,
        public array $executedTasks = [],
        public array $skippedTasks = [],
        public array $failedTasks = [],
        public array $dueReasons = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'evaluated_at' => $this->evaluatedAtEpoch,
            'effective_tick_seconds' => $this->effectiveTickSeconds,
            'timing_mode' => $this->timingMode->value,
            'evaluated_count' => $this->evaluatedCount,
            'executed_tasks' => $this->executedTasks,
            'skipped_tasks' => $this->skippedTasks,
            'failed_tasks' => $this->failedTasks,
            'due_reasons' => $this->dueReasons,
        ];
    }
}
