<?php

declare(strict_types=1);

/**
 * Log & Global Error Tracking configuration template (`Atom\Log\T4LOG`)
 */

return [
    /**
     * Default logging driver.
     *
     * Available drivers: 'log', 'stdout', 'native', 'null', 'emergency'.
     *
     * @var string
     */
    'default' => env('LOG_DRIVER', 'log'),

    /**
     * Driver-specific settings resolved by `Atom\Config\Config::get('logger')`.
     *
     * @var array<string, array<string, mixed>>
     */
    'choices' => [
        /**
         * File logger writing into `runtime/log/`.
         *
         * @var array<string, mixed>
         */
        'log' => [
            'driver' => 'log',
            'path' => (\realpath((string) env('LOG_PATH', __DIR__ . '/../runtime/log/')) ?: (__DIR__ . '/../runtime/log')) . \DIRECTORY_SEPARATOR,
            'level' => env('LOG_LEVEL', 'debug'),
            'maxFileSizeBytes' => (int) env('LOG_MAX_FILE_SIZE_BYTES', 10485760),
            'maxFiles' => (int) env('LOG_MAX_FILES', 14),
        ],

        /**
         * Stateless container / Swoole / OpenSwoole / Kubernetes stdout logger.
         *
         * @var array<string, mixed>
         */
        'stdout' => [
            'driver' => 'stdout',
            'path' => (\realpath((string) env('LOG_PATH', __DIR__ . '/../runtime/log/')) ?: (__DIR__ . '/../runtime/log')) . \DIRECTORY_SEPARATOR,
            'level' => env('LOG_LEVEL', 'info'),
            'json' => (bool) env('LOG_STDOUT_JSON', true),
        ],

        /**
         * Native OS syslog driver.
         *
         * @var array<string, mixed>
         */
        'native' => [
            'driver' => 'native',
            'path' => (\realpath((string) env('LOG_PATH', __DIR__ . '/../runtime/log/')) ?: (__DIR__ . '/../runtime/log')) . \DIRECTORY_SEPARATOR,
            'level' => env('LOG_LEVEL', 'debug'),
        ],

        /**
         * Silent driver retaining only emergency logs.
         *
         * @var array<string, mixed>
         */
        'null' => [
            'driver' => 'null',
            'path' => (\realpath((string) env('LOG_PATH', __DIR__ . '/../runtime/log/')) ?: (__DIR__ . '/../runtime/log')) . \DIRECTORY_SEPARATOR,
        ],

        /**
         * Dedicated emergency log directory driver.
         *
         * @var array<string, mixed>
         */
        'emergency' => [
            'driver' => 'emergency',
            'path' => (\realpath((string) env('LOG_EMERGENCY_PATH', __DIR__ . '/../runtime/log/')) ?: (__DIR__ . '/../runtime/log')) . \DIRECTORY_SEPARATOR,
        ],
    ],

    /**
     * Global PHP error, uncaught Throwable, and fatal shutdown capturing settings.
     *
     * @var array<string, mixed>
     */
    'globalErrors' => [
        /**
         * Automatically intercept and log uncaught exceptions and PHP runtime errors in `T4LOG`.
         *
         * @var bool
         */
        'on' => (bool) env('LOG_CAPTURE_GLOBAL_ERRORS', true),

        /**
         * Capture fatal shutdown errors (`E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR`) via shutdown hook.
         *
         * @var bool
         */
        'captureFatalShutdown' => (bool) env('LOG_CAPTURE_FATAL_SHUTDOWN', true),
    ],

    /**
     * Zero-RAM-strain (`O(1)` memory) tracking event stream settings for external tools (`WeakMap` + bounded slots).
     *
     * @var array<string, mixed>
     */
    'traceEvents' => [
        /**
         * Enable inline emission of `LogTraceEvent` and `GlobalErrorEvent` to subscribed tools.
         *
         * @var bool
         */
        'on' => (bool) env('LOG_TRACE_EVENTS_ON', true),

        /**
         * Maximum named listener slots before recycling oldest slot (prevents unbounded RAM growth).
         *
         * @var int
         */
        'maxListeners' => (int) env('LOG_TRACE_MAX_LISTENERS', 32),

        /**
         * Maximum stack frames captured as lightweight scalar summaries per global error.
         *
         * @var int
         */
        'maxFrames' => (int) env('LOG_TRACE_MAX_FRAMES', 12),

        /**
         * Maximum message/string byte length carried inside a trace event.
         *
         * @var int
         */
        'maxMessageBytes' => (int) env('LOG_TRACE_MAX_MESSAGE_BYTES', 2048),
    ],

    /**
     * Automatically redact sensitive keys (passwords, tokens, secrets) from log context.
     *
     * @var list<string>
     */
    'redactKeys' => [
        'password',
        'password_confirmation',
        'secret',
        'token',
        'access_token',
        'refresh_token',
        'api_key',
        'private_key',
        'authorization',
        'cookie',
    ],
];
