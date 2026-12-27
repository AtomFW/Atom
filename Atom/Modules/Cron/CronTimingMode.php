<?php

declare(strict_types=1);

namespace Atom\Modules\Cron;

/**
 * Controls how `CronScheduler` handles tasks whose nominal due time falls between coarse system cron ticks.
 */
enum CronTimingMode: string
{
    /**
     * Default: if remaining time to target interval is `<= half` of the tick window (or elapsed `>= half`
     * when tick period is unconfigured), start the task earlier on the current tick.
     */
    case Early = 'early';

    /**
     * Strict / Late (`CRON_RUN_LATE=true`): never start a task until at least 100% of its interval has elapsed.
     */
    case Late = 'late';
}
