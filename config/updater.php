<?php

declare(strict_types=1);

/**
 * System Updater, Migration Checkpoints & Backup configuration template
 */

return [
    /**
     * Master switch enabling the Atom System Updater & Backup subsystem (`Atom\Updater`).
     *
     * Defaults to true so CLI commands (`update:*`, `backup:*`) and PHP API calls work out of the box,
     * while the remote HTTP endpoint remains strictly disabled by default (`endpoint.on = false`).
     *
     * @var bool
     */
    'on' => (bool) env('UPDATER_ON', true),

    /**
     * Default storage driver for update backups and migration checkpoints.
     *
     * Available drivers: 'local', 'encrypted'
     *
     * @var string
     */
    'default' => (string) env('UPDATER_DRIVER', 'local'),

    /**
     * Available updater storage driver configurations (all paths strictly inside `runtime/`).
     *
     * @var array<string, array<string, mixed>>
     */
    'choices' => [
        /**
         * Standard local runtime storage driver writing `.zip` / `.tar` backups and JSON checkpoints
         * inside `runtime/backups` with SHA-256 integrity manifests.
         *
         * @var array<string, mixed>
         */
        'local' => [
            /**
             * Driver identifier.
             *
             * @var string
             */
            'driver' => 'local',

            /**
             * Directory storing backup archives and sidecar manifests inside `runtime/`.
             *
             * @var string
             */
            'backupPath' => (string) env('UPDATER_BACKUP_PATH', __DIR__ . '/../runtime/backups'),

            /**
             * Directory storing per-update checkpoint snapshots inside `runtime/`.
             *
             * @var string
             */
            'checkpointPath' => (string) env('UPDATER_CHECKPOINT_PATH', __DIR__ . '/../runtime/backups/checkpoints'),

            /**
             * Temporary staging directory inside `runtime/` for atomic archive assembly & extraction.
             *
             * @var string
             */
            'tempPath' => (string) env('UPDATER_TEMP_PATH', __DIR__ . '/../runtime/temp/updater'),

            /**
             * Enforce AEAD archive encryption by default for this driver.
             *
             * @var bool
             */
            'encryptArchives' => (bool) env('UPDATER_BACKUP_ENCRYPT', false),
        ],

        /**
         * Hardened encrypted runtime storage driver enforcing streaming AEAD encryption
         * (XChaCha20-Poly1305 IETF / AES-256-GCM) on every generated backup archive.
         *
         * @var array<string, mixed>
         */
        'encrypted' => [
            /**
             * Driver identifier.
             *
             * @var string
             */
            'driver' => 'encrypted',

            /**
             * Directory storing AEAD-encrypted backup archives inside `runtime/`.
             *
             * @var string
             */
            'backupPath' => (string) env('UPDATER_BACKUP_PATH', __DIR__ . '/../runtime/backups'),

            /**
             * Directory storing per-update checkpoint snapshots inside `runtime/`.
             *
             * @var string
             */
            'checkpointPath' => (string) env('UPDATER_CHECKPOINT_PATH', __DIR__ . '/../runtime/backups/checkpoints'),

            /**
             * Temporary staging directory inside `runtime/` for atomic archive assembly & extraction.
             *
             * @var string
             */
            'tempPath' => (string) env('UPDATER_TEMP_PATH', __DIR__ . '/../runtime/temp/updater'),

            /**
             * Always encrypt archives when the `'encrypted'` driver is active.
             *
             * @var bool
             */
            'encryptArchives' => true,
        ],
    ],

    /**
     * File, configuration, and optional SQL database backup settings.
     *
     * @var array<string, mixed>
     */
    'backup' => [
        /**
         * Enable backup creation and restoration capabilities.
         *
         * @var bool
         */
        'on' => (bool) env('UPDATER_BACKUP_ON', true),

        /**
         * Preferred archive format (`'zip'` uses `ZipArchive` with automatic pure-PHP `'tar'` fallback).
         *
         * Allowed values: 'zip', 'tar'
         *
         * @var string
         */
        'format' => (string) env('UPDATER_BACKUP_FORMAT', 'zip'),

        /**
         * Default backup scope profile used when none is specified (`'essential'` or `'full'`).
         *
         * @var string
         */
        'defaultProfile' => (string) env('UPDATER_BACKUP_PROFILE', 'essential'),

        /**
         * Named backup profiles mapping to relative files and directories inside the project root.
         *
         * `.env` is added only to encrypted backups (`UPDATER_BACKUP_ENCRYPT` or `--encrypt`).
         *
         * @var array<string, list<string>>
         */
        'profiles' => [
            /**
             * Critical configuration, environment secrets, SQL migrations, and dependency lockfiles.
             *
             * @var list<string>
             */
            'essential' => [
                'config',
                '.env',
                'migrations',
                'composer.json',
                'composer.lock',
                'atom.php',
            ],

            /**
             * Complete application, framework core, views/assets, migrations, and configuration snapshot.
             *
             * @var list<string>
             */
            'full' => [
                'config',
                '.env',
                'migrations',
                'app',
                'Atom',
                'resources',
                'public',
                'composer.json',
                'composer.lock',
                'atom.php',
                'cron.php',
            ],
        ],

        /**
         * Relative path prefixes strictly excluded from file backups to prevent recursion or bloat.
         *
         * @var list<string>
         */
        'exclude' => [
            'runtime',
            'vendor',
            '.git',
            'node_modules',
            'logs',
        ],

        /**
         * Include a streaming SQL schema & data dump (`database_dump.sql`) inside backups by default.
         *
         * @var bool
         */
        'includeDatabaseDump' => (bool) env('UPDATER_BACKUP_DB_DUMP', false),

        /**
         * Maximum rows buffered per `INSERT` batch during `O(1)` streaming SQL backup generation.
         *
         * @var int
         */
        'databaseBatchRows' => (int) env('UPDATER_BACKUP_DB_BATCH_ROWS', 250),

        /**
         * Chunk size in bytes for streaming file copy, hashing, and AEAD encryption (`64 KiB` default).
         *
         * @var int
         */
        'streamChunkBytes' => (int) env('UPDATER_BACKUP_STREAM_CHUNK', 65536),

        /**
         * Maximum number of historical backups retained when running `pruneBackups()` (`1..1000`).
         *
         * @var int
         */
        'retentionCount' => (int) env('UPDATER_BACKUP_RETENTION_COUNT', 10),

        /**
         * Cryptographic AEAD settings for encrypted backup archives (`.enc`).
         *
         * @var array<string, mixed>
         */
        'encryption' => [
            /**
             * Enable AEAD encryption for backup archives (`true` overrides driver default).
             *
             * @var bool
             */
            'on' => (bool) env('UPDATER_BACKUP_ENCRYPT', false),

            /**
             * Symmetric secret key material (derived via HKDF-SHA256) for archive encryption & HMAC auth.
             *
             * @var string
             */
            'secretKey' => (string) env('UPDATER_SECRET_KEY', ''),

            /**
             * Active cryptographic key identifier supporting zero-downtime key rotation.
             *
             * @var string
             */
            'keyId' => (string) env('UPDATER_KEY_ID', 'atom-upd-k1'),
        ],
    ],

    /**
     * Automated database migration upgrade, checkpoint tracking, and surgical update downgrade settings.
     *
     * @var array<string, mixed>
     */
    'migrations' => [
        /**
         * Include Atom core migrations (`Atom/DataBase/migrations`) during update upgrades.
         *
         * @var bool
         */
        'includeCore' => (bool) env('UPDATER_MIGRATE_CORE', true),

        /**
         * Include Atom module migrations (`Atom/Modules/<Module>/migration`) during update upgrades.
         *
         * @var bool
         */
        'includeModules' => (bool) env('UPDATER_MIGRATE_MODULES', true),

        /**
         * Include application-level SQL/PHP migrations (`/migrations`) during update upgrades.
         *
         * @var bool
         */
        'includeApp' => (bool) env('UPDATER_MIGRATE_APP', true),

        /**
         * Restrict module migrations strictly to modules enabled in `config/modul.php`.
         *
         * Defaults to false so newly shipped modules with migrations can be upgraded seamlessly.
         *
         * @var bool
         */
        'onlyEnabledModules' => (bool) env('UPDATER_MIGRATE_ONLY_ENABLED_MODULES', false),

        /**
         * Automatically create a backup archive before applying update migrations and link its `backupId`
         * inside the `UpdateCheckpoint` for one-step rollback.
         *
         * @var bool
         */
        'autoBackupBeforeUpgrade' => (bool) env('UPDATER_AUTO_BACKUP_BEFORE_UPGRADE', true),

        /**
         * Automatically roll back newly applied migrations from the current update batch if any migration fails.
         *
         * @var bool
         */
        'autoRollbackOnFailure' => (bool) env('UPDATER_AUTO_ROLLBACK_ON_FAILURE', true),

        /**
         * Automatically clear compiled configuration and runtime caches (`runtime/cache`) after upgrade/downgrade.
         *
         * @var bool
         */
        'clearCacheAfterUpdate' => (bool) env('UPDATER_CLEAR_CACHE_AFTER', true),

        /**
         * Mirror update checkpoints into a dedicated SQL table (`{{prefix}}updater_checkpoints`) when DB is active.
         *
         * @var bool
         */
        'mirrorCheckpointsInDatabase' => (bool) env('UPDATER_MIRROR_CHECKPOINTS_DB', true),
    ],

    /**
     * Updates of files sent as a ZIP or RAR archive by agents (tools `atom.update.*` of the module McpServer).
     *
     * The archive waits in `tempPath` and is unpacked in the main folder of the application after it is confirmed with the token.
     * Replaced files are kept in `backupPath`/packages (as many updates as `backup.retentionCount`). The journal is in
     * `runtime/log/updates.log`.
     *
     * @var array<string, mixed>
     */
    'package' => [
        /**
         * Token that confirms an update, at least 64 characters. Empty: nobody can send an update.
         *
         * Draw it with `php atom.php updater:token-generate`. Agents need also `MCP_ALLOW_WRITE_ACTIONS=true`.
         *
         * @var string
         */
        'token' => (string) env('UPDATER_PACKAGE_TOKEN', ''),

        /**
         * Biggest archive in bytes (`128 MiB` default).
         *
         * @var int
         */
        'maxArchiveBytes' => (int) env('UPDATER_PACKAGE_MAX_BYTES', 134217728),

        /**
         * Most bytes and files after unpacking, so a small archive cannot fill the disk.
         *
         * @var int
         */
        'maxUnpackedBytes' => (int) env('UPDATER_PACKAGE_MAX_UNPACKED_BYTES', 1073741824),
        'maxFiles' => (int) env('UPDATER_PACKAGE_MAX_FILES', 50000),

        /**
         * Files and folders that an update never replaces, in addition to `.git`, `runtime`, and in every folder
         * `.env`, `.env.*` and `.htaccess`.
         *
         * @var list<string>
         */
        'protected' => [
            'storage/private',
        ],

        /**
         * Path of the program bsdtar, which unpacks RAR. Empty: looked for in the usual places (Windows has it built in, on Debian it
         * is in the package `libarchive-tools`).
         *
         * @var string
         */
        'bsdtar' => (string) env('UPDATER_PACKAGE_BSDTAR', ''),
    ],

    /**
     * Optional HMAC-SHA256 signed HTTP control endpoint for remote external updater applications.
     *
     * Disabled by default (`'on' => false`) for zero attack surface on public production nodes.
     *
     * @var array<string, mixed>
     */
    'endpoint' => [
        /**
         * Enable the signed HTTP updater endpoint (`POST /_atom/updater`).
         *
         * Defaults to false.
         *
         * @var bool
         */
        'on' => (bool) env('UPDATER_ENDPOINT_ON', false),

        /**
         * URL path registered in `Atom\Router` when `endpoint.on` is true.
         *
         * @var string
         */
        'path' => (string) env('UPDATER_ENDPOINT_PATH', '/_atom/updater'),

        /**
         * Dedicated shared secret key for verifying `X-Atom-Updater-Signature` HMAC-SHA256 headers.
         *
         * @var string
         */
        'secretKey' => (string) env('UPDATER_ENDPOINT_SECRET_KEY', (string) env('UPDATER_SECRET_KEY', '')),

        /**
         * Expected key identifier in `X-Atom-Updater-Key-Id`.
         *
         * @var string
         */
        'keyId' => (string) env('UPDATER_ENDPOINT_KEY_ID', (string) env('UPDATER_KEY_ID', 'atom-upd-k1')),

        /**
         * Maximum tolerated clock skew / replay window in seconds (`\Time\Duration`).
         *
         * @var int
         */
        'replayWindowSeconds' => (int) env('UPDATER_REPLAY_WINDOW', 60),

        /**
         * Optional comma-separated IP allowlist (`e.g. 127.0.0.1,10.0.0.5`) permitted to call the updater endpoint.
         *
         * @var string
         */
        'allowedIps' => (string) env('UPDATER_ALLOWED_IPS', ''),
    ],
];
