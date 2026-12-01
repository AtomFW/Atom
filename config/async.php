<?php

declare(strict_types=1);

/**
 * Asynchronous Fibers, PHP 8.6 `\Io\Poll\Context`, Swoole & OpenSwoole Coroutines configuration template (`Atom\Async\Async`)
 */

return [
    /**
     * Master switch enabling asynchronous execution acceleration across Atom.
     *
     * @var bool
     */
    'on' => (bool) env('ASYNC_ON', true),

    /**
     * Default asynchronous execution engine driver.
     *
     * - 'auto'       : Uses native C OpenSwoole / Swoole coroutines when available, falling back seamlessly
     *                  to PHP 8.6 `\Fiber` + `\Io\Poll\Context` (`epoll`/`kqueue`/`WSAPoll`) scheduler.
     * - 'openswoole' : Targets OpenSwoole coroutine runtime (falls back seamlessly to 'fiber' when ext-openswoole is absent).
     * - 'swoole'     : Targets Swoole coroutine runtime (falls back seamlessly to 'fiber' when ext-swoole is absent).
     * - 'fiber'      : Uses pure PHP 8.6 `\Fiber` + `\Io\Poll\Context` cooperative scheduler.
     *
     * @var string
     */
    'default' => (string) env('ASYNC_DRIVER', 'auto'),

    /**
     * Available async runtime driver configurations.
     *
     * @var array<string, array<string, mixed>>
     */
    'choices' => [
        /**
         * Adaptive auto-detection driver (OpenSwoole / Swoole Coroutine -> PHP 8.6 Fiber + Io\Poll).
         *
         * @var array<string, mixed>
         */
        'auto' => [
            'driver' => 'auto',
            'enableSwooleCliRun' => (bool) env('ASYNC_SWOOLE_CLI_RUN', true),
            'pollTickMs' => (int) env('ASYNC_POLL_TICK_MS', 5),
        ],

        /**
         * Dedicated OpenSwoole C coroutine runtime configuration.
         *
         * @var array<string, mixed>
         */
        'openswoole' => [
            'driver' => 'openswoole',
            'enablePreemptiveHooks' => (bool) env('ASYNC_OPENSWOOLE_HOOK_ALL', true),
            'enableSwooleCliRun' => (bool) env('ASYNC_SWOOLE_CLI_RUN', true),
            'maxConcurrency' => (int) env('ASYNC_OPENSWOOLE_MAX_CONCURRENCY', 256),
        ],

        /**
         * Dedicated Swoole C coroutine runtime configuration.
         *
         * @var array<string, mixed>
         */
        'swoole' => [
            'driver' => 'swoole',
            'enablePreemptiveHooks' => (bool) env('ASYNC_SWOOLE_HOOK_ALL', true),
            'enableSwooleCliRun' => (bool) env('ASYNC_SWOOLE_CLI_RUN', true),
            'maxConcurrency' => (int) env('ASYNC_SWOOLE_MAX_CONCURRENCY', 256),
        ],

        /**
         * Native PHP 8.6 `\Fiber` + `\Io\Poll\Context` event-loop scheduler configuration.
         *
         * @var array<string, mixed>
         */
        'fiber' => [
            'driver' => 'fiber',
            'pollTickMs' => (int) env('ASYNC_POLL_TICK_MS', 5),
            'maxActiveFibers' => (int) env('ASYNC_MAX_FIBERS', 2048),
        ],
    ],

    /**
     * Deferred & staged asynchronous event queue settings (`Atom\Async\AsyncEventQueue`).
     *
     * @var array<string, mixed>
     */
    'queue' => [
        /**
         * Enable staged `BeforeResponse` and `AfterResponse` async task queueing in Atom core.
         *
         * @var bool
         */
        'on' => (bool) env('ASYNC_QUEUE_ON', true),

        /**
         * Maximum pending async events allowed per request/coroutine bucket (prevents RAM exhaustion).
         *
         * @var int
         */
        'maxPendingEvents' => (int) env('ASYNC_QUEUE_MAX_PENDING', 2048),

        /**
         * Bounded concurrency when flushing `BeforeResponse` / `AfterResponse` async batches.
         *
         * @var int
         */
        'concurrency' => (int) env('ASYNC_QUEUE_CONCURRENCY', 16),

        /**
         * When PHP runs in an `ImmediateOnly` SAPI (without `fastcgi_finish_request` or Swoole),
         * defer `AfterResponse` events until `register_shutdown_function()` if true, or run right before return if false.
         *
         * @var bool
         */
        'deferImmediateFallbackToShutdown' => (bool) env('ASYNC_QUEUE_SHUTDOWN_FALLBACK', false),
    ],

    /**
     * Default concurrency, I/O streaming, channel, and timeout limits (Swoole & memory-leak safe).
     *
     * @var array<string, mixed>
     */
    'limits' => [
        /**
         * Default bounded concurrency for `map()`, `filter()`, `each()`, and `readFilesAsync()`.
         *
         * @var int
         */
        'defaultConcurrency' => (int) env('ASYNC_DEFAULT_CONCURRENCY', 32),

        /**
         * Default operation timeout in milliseconds (`0` = no implicit timeout unless specified).
         *
         * @var int
         */
        'defaultTimeoutMs' => (int) env('ASYNC_DEFAULT_TIMEOUT_MS', 15000),

        /**
         * Default bounded buffer capacity for `Channel` instances.
         *
         * @var int
         */
        'defaultChannelCapacity' => (int) env('ASYNC_CHANNEL_CAPACITY', 64),

        /**
         * Chunk size in bytes for non-blocking file and socket streaming (`64 KiB` -> `O(1)` RAM).
         *
         * @var int
         */
        'streamChunkBytes' => (int) env('ASYNC_STREAM_CHUNK_BYTES', 65536),

        /**
         * Maximum named mutex locks cached simultaneously before pruning idle locks.
         *
         * @var int
         */
        'maxNamedLocks' => (int) env('ASYNC_MAX_NAMED_LOCKS', 512),
    ],
];
