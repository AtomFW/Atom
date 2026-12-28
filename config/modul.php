<?php

declare(strict_types=1);

/**
 * Modules configuration template for `Atom\Modules\Modul`.
 *
 * Defines active modules in `Atom/Modules/`, strictly required modules that must remain
 * enabled for the application to boot, and module-specific runtime options.
 */
return [
    /**
     * Map of Atom modules and their activation status (`'on' => bool`).
     *
     * @var array<string, array{on: bool}>
     */
    'enabled' => [
        /**
         * Cryptographically secure identifier and token generator (`Atom/Modules/NameGenerator`).
         *
         * @var array{on: bool}
         */
        'NameGenerator' => [
            'on' => (bool) env('MODULE_NAME_GENERATOR', true),
        ],

        /**
         * Graphical PHP exception and error inspector active when `APP_DEBUG=true` (`Atom/Modules/ErrorDebugger`).
         *
         * @var array{on: bool}
         */
        'ErrorDebugger' => [
            'on' => (bool) env('MODULE_ERROR_DEBUGGER', true),
        ],

        /**
         * Internal user authentication, session login/logout, and `users` SQL module (`Atom/Modules/UserAuth`).
         *
         * @var array{on: bool}
         */
        'UserAuth' => [
            'on' => (bool) env('MODULE_USER_AUTH', true),
        ],

        /**
         * Ultra-fast AEAD-encrypted inter-Atom binary data exchange module (`Atom/Modules/AtomExchange`).
         *
         * @var array{on: bool}
         */
        'AtomExchange' => [
            'on' => (bool) env('MODULE_ATOM_EXCHANGE', true),
        ],

        /**
         * Distributed Atom cluster auto-balancer, real-time sync, Redis router & Supervisor (`Atom/Modules/AtomCluster`).
         *
         * @var array{on: bool}
         */
        'AtomCluster' => [
            'on' => (bool) env('MODULE_ATOM_CLUSTER', (bool) env('CLUSTER_ON', false)),
        ],

        /**
         * OAuth 2.0 / PKCE authorization & Bearer token module integrated with `UserAuth` & Redis (`Atom/Modules/OAuth`).
         *
         * @var array{on: bool}
         */
        'OAuth' => [
            'on' => (bool) env('MODULE_OAUTH', true),
        ],

        /**
         * Model Context Protocol (MCP) JSON-RPC agent management server (`Atom/Modules/McpServer`).
         *
         * @var array{on: bool}
         */
        'McpServer' => [
            'on' => (bool) env('MODULE_MCP_SERVER', (bool) env('MCP_SERVER_ON', false)),
        ],

        /**
         * Bottleneck & CPU/RAM/Disk profiler with visual flow, AI agent export, and Timonix Cloud telemetry (`Atom/Modules/PerformanceProfiler`).
         *
         * @var array{on: bool}
         */
        'PerformanceProfiler' => [
            'on' => (bool) env('MODULE_PERFORMANCE_PROFILER', (bool) env('PROFILER_ON', false)),
        ],

        /**
         * Visual HTTP request/response origin, payload, file-trail, and status reason inspector (`Atom/Modules/TrafficInspector`).
         *
         * @var array{on: bool}
         */
        'TrafficInspector' => [
            'on' => (bool) env('MODULE_TRAFFIC_INSPECTOR', (bool) env('TRAFFIC_INSPECTOR_ON', false)),
        ],

        /**
         * Strictly read-only cryptographic log & telemetry streaming module (`Atom/Modules/LogStream`).
         *
         * @var array{on: bool}
         */
        'LogStream' => [
            'on' => (bool) env('MODULE_LOG_STREAM', (bool) env('LOG_STREAM_ON', false)),
        ],

        /**
         * Early-kernel IP, CIDR, client fingerprint, country, ASN & threat blocking module (`Atom/Modules/AccessGuard`).
         *
         * @var array{on: bool}
         */
        'AccessGuard' => [
            'on' => (bool) env('MODULE_ACCESS_GUARD', (bool) env('SECURITY_BLOCKER_ON', true)),
        ],

        /**
         * Roles and permissions kept in the database, with tools to manage them safely (`Atom/Modules/PermissionManager`).
         * Its parts are switched in `config/permission.php`.
         *
         * @var array{on: bool}
         */
        'PermissionManager' => [
            'on' => (bool) env('MODULE_PERMISSION_MANAGER', false),
        ],

        /**
         * Safe changes of the lists from the table `allowed_values`: permission, history, API and terminal commands
         * (`Atom/Modules/AllowedValueManager`). Its settings are in `config/database.php` (`allowedValues`).
         *
         * @var array{on: bool}
         */
        'AllowedValueManager' => [
            'on' => (bool) env('MODULE_ALLOWED_VALUE_MANAGER', false),
        ],

        /**
         * Lists from the table `allowed_values` for JavaScript (`Atom/Modules/AllowedValueScript`). It gives only the lists
         * named in `DB_ALLOWED_VALUES_SCRIPT_LISTS`, so without this setting it does nothing.
         *
         * @var array{on: bool}
         */
        'AllowedValueScript' => [
            'on' => (bool) env('MODULE_ALLOWED_VALUE_SCRIPT', true),
        ],

        /**
         * Email through SMTP, sendmail or a log, with settings in `config/mail.php` (`Atom/Modules/Mail`).
         *
         * @var array{on: bool}
         */
        'Mail' => [
            'on' => (bool) env('MODULE_MAIL', true),
        ],

        /**
         * Changing images and their metadata (`Atom/Modules/Images`).
         *
         * @var array{on: bool}
         */
        'Images' => [
            'on' => (bool) env('MODULE_IMAGES', true),
        ],

        /**
         * Tasks done later by a worker, kept in Redis or in the database (`Atom/Modules/Queue`).
         *
         * @var array{on: bool}
         */
        'Queue' => [
            'on' => (bool) env('MODULE_QUEUE', true),
        ],

        /**
         * Messages of the browser (web push), with keys in `config/app.php` (`Atom/Modules/WebPush`).
         *
         * @var array{on: bool}
         */
        'WebPush' => [
            'on' => (bool) env('MODULE_WEB_PUSH', true),
        ],

        /**
         * Removing dangerous code from HTML written by visitors (`Atom/Modules/HtmlCleaner`).
         *
         * @var array{on: bool}
         */
        'HtmlCleaner' => [
            'on' => (bool) env('MODULE_HTML_CLEANER', true),
        ],

        /**
         * Receiving files from browsers, also in parts, with a check of their content (`Atom/Modules/Upload`).
         *
         * @var array{on: bool}
         */
        'Upload' => [
            'on' => (bool) env('MODULE_UPLOAD', true),
        ],

        /**
         * Tasks done at a set time by `cron.php`, with settings in `config/cron.php` (`Atom/Modules/Cron`).
         *
         * @var array{on: bool}
         */
        'Cron' => [
            'on' => (bool) env('MODULE_CRON', true),
        ],

        /**
         * Updates with migrations, backups and a way back, with settings in `config/updater.php` (`Atom/Modules/Updater`).
         *
         * @var array{on: bool}
         */
        'Updater' => [
            'on' => (bool) env('MODULE_UPDATER', true),
        ],

        /**
         * Smaller CSS and JavaScript files, with settings `shrink` in `config/app.php` (`Atom/Modules/Shrink`).
         *
         * @var array{on: bool}
         */
        'Shrink' => [
            'on' => (bool) env('MODULE_SHRINK', true),
        ],

        /**
         * File `manifest.json` for browsers, with settings `webManifest` in `config/app.php` (`Atom/Modules/WebManifest`).
         *
         * @var array{on: bool}
         */
        'WebManifest' => [
            'on' => (bool) env('MODULE_WEB_MANIFEST', true),
        ],

        /**
         * Data about pages for search engines (JSON-LD), with settings `scheme` in `config/app.php` (`Atom/Modules/SchemaOrg`).
         *
         * @var array{on: bool}
         */
        'SchemaOrg' => [
            'on' => (bool) env('MODULE_SCHEMA_ORG', true),
        ],

        /**
         * Browser, bot and connection of the visitor, the tables `connections` and `system_events` (`Atom/Modules/VisitorStats`).
         * Nothing is saved until `connectionSaving` and `actionEventSaving` are on in `config/app.php`.
         *
         * @var array{on: bool}
         */
        'VisitorStats' => [
            'on' => (bool) env('MODULE_VISITOR_STATS', true),
        ],

        /**
         * Reading and changing HTML with the library Tdom (`Atom/Modules/Dom`). Tdom has its own license: by switching the module on
         * you accept `Atom/Modules/Dom/Tdom/LICENSE` and agree to follow it.
         *
         * @var array{on: bool}
         */
        'Dom' => [
            'on' => (bool) env('MODULE_DOM', false),
        ],

        /**
         * Texts in many languages, also for JavaScript (`Atom/Modules/Translation`), with settings in `config/translation.php`.
         *
         * @var array{on: bool}
         */
        'Translation' => [
            'on' => (bool) env('MODULE_TRANSLATION', true),
        ],

        /**
         * Regular change of the keys shared by applications of Atom, with a test of connections (`Atom/Modules/KeyRotation`).
         * Its settings are in `config/rotation.php`.
         *
         * @var array{on: bool}
         */
        'KeyRotation' => [
            'on' => (bool) env('MODULE_KEY_ROTATION', false),
        ],

        /**
         * Command `audit`: mistakes in settings, outdated names, open doors, missing migrations (`Atom/Modules/Audit`).
         *
         * @var array{on: bool}
         */
        'Audit' => [
            'on' => (bool) env('MODULE_AUDIT', true),
        ],
    ],

    /**
     * Modules strictly required by the application.
     *
     * Disabling any module listed here causes `Atom\Modules\Modul` to throw an English
     * `MissingRequiredModuleException` during startup.
     *
     * @var list<string>
     */
    'required' => [],

    /**
     * Module-specific options passed to module constructors (`var_export`-safe scalar/array values).
     *
     * @var array<string, array<string, mixed>>
     */
    'options' => [
        /**
         * Options for `ErrorDebugger` module (`-5` / `+5` context lines by default).
         *
         * @var array<string, mixed>
         */
        'ErrorDebugger' => [
            'contextLines' => (int) env('MODULE_ERROR_DEBUGGER_CONTEXT_LINES', 5),
            'convertPhpErrors' => (bool) env('MODULE_ERROR_DEBUGGER_CONVERT_ERRORS', true),
        ],

        /**
         * Options for `UserAuth` module.
         *
         * @var array<string, mixed>
         */
        'UserAuth' => [
            'userModel' => (string) env('AUTH_MODEL', App\Models\User::class),
            'hashing' => [
                'driver' => (string) env('AUTH_HASH_DRIVER', 'argon2id'),
                'memoryCost' => (int) env('AUTH_HASH_MEMORY_COST', 65536),
                'timeCost' => (int) env('AUTH_HASH_TIME_COST', 4),
                'bcryptCost' => (int) env('AUTH_HASH_BCRYPT_COST', 12),
            ],
        ],
    ],
];
