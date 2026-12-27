<?php

declare(strict_types=1);

/**
 * Cron & Scheduled Tasks configuration template (`Atom\Modules\Cron\CronScheduler`)
 */

return [
    /**
     * Master switch enabling or disabling the Atom Cron scheduler globally.
     *
     * Set `CRON_ON=false` in `.env` to pause all scheduled tasks without touching system crontab.
     *
     * @var bool
     */
    'on' => (bool) env('CRON_ON', true),

    /**
     * Default persistent state & task repository driver for Cron tasks.
     *
     * Available drivers: 'database', 'redis', 'file', 'memory'.
     *
     * @var string
     */
    'default' => (string) env('CRON_DRIVER', 'database'),

    /**
     * When `false` (default), tasks whose remaining countdown is within half of the cron tick window
     * (or >= half of their own interval when tick is unconfigured) start EARLIER rather than slipping late.
     * Set `CRON_RUN_LATE=true` in `.env` to force tasks to wait until at least 100% of their interval has elapsed.
     *
     * @var bool
     */
    'runLate' => (bool) env('CRON_RUN_LATE', false),

    /**
     * Explicit timing policy ('early' or 'late'). Automatically overridden to 'late' when `CRON_RUN_LATE=true`.
     *
     * @var string
     */
    'timingMode' => (string) env('CRON_TIMING_MODE', 'early'),

    /**
     * Midpoint ratio (`0.5` = half of the tick/interval) used to decide whether a nearly-due task starts earlier.
     *
     * @var float
     */
    'halfThresholdRatio' => (float) env('CRON_HALF_RATIO', 0.5),

    /**
     * System crontab invocation period in seconds (e.g. `3600` when OS cron runs once per hour, `60` for every minute).
     * When set to `0`, `CronScheduler` automatically measures the actual elapsed seconds between cron invocations.
     *
     * @var int
     */
    'tickSeconds' => (int) env('CRON_TICK_SECONDS', 0),

    /**
     * Execute due cron tasks concurrently across PHP 8.6 Fibers / Swoole / OpenSwoole coroutines (`Atom\Async\Async`).
     *
     * @var bool
     */
    'async' => (bool) env('CRON_ASYNC', true),

    /**
     * Maximum concurrent cron tasks executed in parallel during a single tick.
     *
     * @var int
     */
    'maxConcurrency' => (int) env('CRON_MAX_CONCURRENCY', 8),

    /**
     * Distributed task lock lease TTL in seconds (prevents duplicate runs across multi-node clusters).
     *
     * @var int
     */
    'lockTtlSeconds' => (int) env('CRON_LOCK_TTL', 300),

    /**
     * Namespaces of classes that a task read from the storage (`Class::method`) may run, separated by commas.
     *
     * Tasks registered in the code of the application are not limited.
     *
     * @var string
     */
    'handlerNamespaces' => (string) env('CRON_HANDLER_NAMESPACES', 'App,Atom'),

    /**
     * Available Cron task storage driver configurations.
     *
     * @var array<string, array<string, mixed>>
     */
    'choices' => [
        /**
         * SQL database driver (`{{prefix}}cron_tasks` table via PDO).
         *
         * @var array<string, mixed>
         */
        'database' => [
            'driver' => 'database',
            'table' => (string) env('CRON_DB_TABLE', 'cron_tasks'),
            'autoCreateTable' => (bool) env('CRON_DB_AUTO_TABLE', true),
        ],

        /**
         * Redis distributed hash & atomic `SET NX` lock driver (`Atom\Cache\RespRedisAdapter`).
         *
         * @var array<string, mixed>
         */
        'redis' => [
            'driver' => 'redis',
            'host' => (string) env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('CRON_REDIS_DB', 0),
            'prefix' => (string) env('CRON_REDIS_PREFIX', 'atom:cron:'),
            'timeoutMs' => (int) env('CRON_REDIS_TIMEOUT_MS', 500),
        ],

        /**
         * Atomic JSON state file inside `runtime/cache/cron/` (for `noDB` single-node deployments).
         *
         * @var array<string, mixed>
         */
        'file' => [
            'driver' => 'file',
            'path' => (string) env('CRON_FILE_PATH', __DIR__ . '/../runtime/cache/cron/cron_tasks.json'),
        ],

        /**
         * Ephemeral in-memory store (testing & stateless one-shot schedules).
         *
         * @var array<string, mixed>
         */
        'memory' => [
            'driver' => 'memory',
        ],
    ],
];
