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
     * `level` is the least serious level that is written: `dev` (0), `debug` (1), `info` (2), `notice` (3),
     * `warning` (4), `error` (5), `critical` (6), `alert` (7) or `emergency` (8). Empty (no `LOG_LEVEL` in `.env`)
     * writes everything.
     *
     * A file that reached `maxFileSizeBytes` is continued in the next one (`name.2.log`). When a new file is started,
     * only the newest `maxFiles` files stay in the folder. 0 turns either limit off.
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
            'level' => env('LOG_LEVEL', ''),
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
            'level' => env('LOG_LEVEL', ''),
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
            'level' => env('LOG_LEVEL', ''),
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
     * How many seconds the repetitions of one warning or error are only counted. The log gets the entry once and later
     * one line with the number of repetitions. `ALERT` and `EMERG` are always written. 0 writes every entry.
     *
     * @var int
     */
    'repeatSeconds' => (int) env('LOG_REPEAT_SECONDS', 60),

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
     * Separate AI-agent-ready anonymized log files (`runtime/log/agent/`) with project-relative paths.
     *
     * Quickly toggleable via `LOG_AGENT_ON=true` in `.env` without modifying standard operational logs.
     *
     * @var array<string, mixed>
     */
    'agentLog' => [
        /**
         * Master switch writing anonymized, relative-path logs into separate agent files.
         *
         * @var bool
         */
        'on' => (bool) env('LOG_AGENT_ON', false),

        /**
         * Subdirectory inside `runtime/log/` dedicated to anonymized agent logs.
         *
         * @var string
         */
        'subDir' => (string) env('LOG_AGENT_DIR', 'agent'),

        /**
         * Output format for agent logs (`'jsonl'` structured JSON Lines or `'text'`).
         *
         * @var string
         */
        'format' => (string) env('LOG_AGENT_FORMAT', 'jsonl'),

        /**
         * File naming template inside the `agent/` subdirectory.
         *
         * @var string
         */
        'fileScheme' => (string) env('LOG_AGENT_FILE_SCHEME', '{{date_file}}_agent.jsonl'),

        /**
         * Rewrite absolute filesystem paths to paths relative to the project root (`Atom/...`, `app/...`).
         *
         * @var bool
         */
        'relativePaths' => (bool) env('LOG_AGENT_RELATIVE_PATHS', true),

        /**
         * Anonymize IP addresses, emails, usernames, hostnames, DSNs, and tokens in agent logs.
         *
         * @var bool
         */
        'anonymizeSensitive' => (bool) env('LOG_AGENT_ANONYMIZE', true),

        /**
         * Include `START`/`STOP` lifecycle records in agent log files.
         *
         * @var bool
         */
        'includeLifecycle' => (bool) env('LOG_AGENT_INCLUDE_LIFECYCLE', false),

        /**
         * Secret salt used for deterministic HMAC pseudonymization (`ip#...`, `user#...`) across log lines.
         * Empty: every server draws its own and keeps it in `runtime/state/salts.json`.
         *
         * @var string
         */
        'salt' => (string) env('LOG_AGENT_SALT', ''),

        /**
         * Project root directory used to compute relative file paths.
         *
         * @var string
         */
        'projectRoot' => \realpath((string) env('LOG_AGENT_PROJECT_ROOT', __DIR__ . '/..')) ?: (__DIR__ . '/..'),
    ],

    /**
     * Read-only cryptographic log & telemetry streaming settings (`Atom\Modules\LogStream`).
     *
     * Exposes strictly read-only log/telemetry streams authorized by cryptographic key/signature,
     * serving ONLY the scopes explicitly enabled below.
     *
     * @var array<string, mixed>
     */
    'logStream' => [
        /**
         * Enable read-only cryptographic log streaming module & endpoint.
         *
         * @var bool
         */
        'on' => (bool) env('LOG_STREAM_ON', false),

        /**
         * Read-only HTTP endpoint path registered when `endpointOn` is true.
         *
         * @var string
         */
        'path' => (string) env('LOG_STREAM_PATH', '/_atom/logs/stream'),

        /**
         * Register the read-only HTTP GET endpoint automatically on boot when `on` is true.
         *
         * @var bool
         */
        'endpointOn' => (bool) env('LOG_STREAM_ENDPOINT_ON', true),

        /**
         * Cryptographic authorization mode: `'auto'`, `'ed25519'` (public-key signature), or `'hmac'` (HMAC-SHA256).
         *
         * @var string
         */
        'authMode' => (string) env('LOG_STREAM_AUTH_MODE', 'auto'),

        /**
         * Ed25519 public verification key (hex, 64 hex chars / 32 bytes) for asymmetric signature verification.
         *
         * @var string
         */
        'publicKey' => (string) env('LOG_STREAM_PUBLIC_KEY', ''),

        /**
         * Symmetric cryptographic secret key for HMAC-SHA256 authorization and AEAD response encryption.
         *
         * @var string
         */
        'cryptoKey' => (string) env('LOG_STREAM_CRYPTO_KEY', ''),

        /**
         * Expected cryptographic key identifier (`X-Atom-Log-Key-Id`).
         *
         * @var string
         */
        'keyId' => (string) env('LOG_STREAM_KEY_ID', 'atom-log-k1'),

        /**
         * Anti-replay signature validity window in seconds.
         *
         * @var int
         */
        'replayWindowSeconds' => (int) env('LOG_STREAM_REPLAY_WINDOW', 60),

        /**
         * Encrypt transmitted log payloads on the wire (XChaCha20-Poly1305 / AES-256-GCM) when `cryptoKey` is set.
         *
         * @var bool
         */
        'encryptResponse' => (bool) env('LOG_STREAM_ENCRYPT_RESPONSE', false),

        /**
         * Compress exported log payloads on the fly (`'none'`, `'gzip'`, `'deflate'`).
         *
         * @var string
         */
        'compression' => (string) env('LOG_STREAM_COMPRESSION', 'none'),

        /**
         * Maximum lines streamed in a single read request (`O(1)` memory generator).
         *
         * @var int
         */
        'maxLinesPerRequest' => (int) env('LOG_STREAM_MAX_LINES', 500),

        /**
         * Granular read-only data scopes — ONLY scopes set to `true` can ever be read or transmitted.
         *
         * @var array<string, bool>
         */
        'scopes' => [
            'agentLogs' => (bool) env('LOG_STREAM_ALLOW_AGENT_LOGS', true),
            'standardLogs' => (bool) env('LOG_STREAM_ALLOW_STANDARD_LOGS', false),
            'devLogs' => (bool) env('LOG_STREAM_ALLOW_DEV_LOGS', false),
            'errorSummary' => (bool) env('LOG_STREAM_ALLOW_ERROR_SUMMARY', true),
            'systemDiagnostics' => (bool) env('LOG_STREAM_ALLOW_DIAGNOSTICS', false),
        ],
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
