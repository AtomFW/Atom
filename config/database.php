<?php

declare(strict_types=1);

use Pdo\Mysql;

/**
 * Database configuration template
 */

/**
 * Connections of one worker process of Swoole / OpenSwoole. On other servers one request has one connection and this
 * setting changes nothing.
 *
 * Each visitor served at the same time takes a separate connection, whatever is set here. `on` keeps free connections
 * for the next visitors; without it a connection is closed when nobody needs it.
 *
 * - `minConnections`: free connections kept also when nobody uses them
 * - `maxConnections`: limit of one worker. Multiplied by the number of workers it must fit in the limit of the database
 *   (`max_connections`, by default 151 in MySQL and 100 in PostgreSQL)
 * - `waitTimeoutMs`: how long a visitor waits when all connections are taken
 * - `maxIdleTimeSeconds`: a connection not used for this long is closed
 * - `heartbeatIntervalSeconds`: a connection not used for this long is checked before use
 */
$pool = [
    'on' => (bool) env('DB_POOL_ON', true),
    'minConnections' => (int) env('DB_POOL_MIN', 2),
    'maxConnections' => (int) env('DB_POOL_MAX', 10),
    'waitTimeoutMs' => (int) env('DB_POOL_WAIT_TIMEOUT_MS', 5000),
    'maxIdleTimeSeconds' => (int) env('DB_POOL_MAX_IDLE_SECONDS', 60),
    'heartbeatIntervalSeconds' => (int) env('DB_POOL_HEARTBEAT_SECONDS', 30),
];

return [
    /**
     * Disable database connections when running in stateless `noDB` or `microservice` mode.
     *
     * Defaults to false.
     *
     * @var bool
     */
    'noDB' => (bool) env('DB_NO_DB', (bool) env('APP_NO_DB', false)),

    /**
     * Custom `Atom\DataBase\Database` subclass instantiated by the Atom kernel on boot.
     *
     * Allows applications to extend `Atom\DataBase\Database` BEFORE `APP_AUTO_MIGRATE`,
     * `ServerDataVariable`, and `SafetyDataStructureVariable` execute.
     *
     * Defaults to `\Atom\DataBase\Database::class`.
     *
     * @var class-string<\Atom\DataBase\Database>
     */
    'wrapperClass' => (string) env('DB_WRAPPER_CLASS', \Atom\DataBase\Database::class),

    /**
     * Lists of values from the table `allowed_values`, such as roles and statuses (in code `allowed('users.status_id')`).
     *
     * - `checkModels`: models refuse to store a value that is not on the list of its column
     * - `cacheSeconds`: how long other processes may still see an old list after a change
     * - `scriptLists`: lists that anybody may read as JSON at `/_atom/allowed`, for example `users.account_type_id`
     *   (module `AllowedValueScript`, in JavaScript `AtomAllowed.load()`)
     * - `usedIn`: other columns with values of a list, checked before a value is deleted, for example
     *   `'users.status_id' => ['invitations.status_id']`
     * - `api`: addresses `/atpi/v1/values/...` for changing the lists over HTTP (needs the same module)
     *
     * @var array{checkModels: bool, cacheSeconds: int, scriptLists: string|list<string>, usedIn: array<string, list<string>>, api: bool}
     */
    'allowedValues' => [
        'checkModels' => (bool) env('DB_ALLOWED_VALUES_CHECK', true),
        'cacheSeconds' => (int) env('DB_ALLOWED_VALUES_CACHE_SECONDS', 60),
        'scriptLists' => env('DB_ALLOWED_VALUES_SCRIPT_LISTS', ''),
        'usedIn' => [],
        'api' => (bool) env('DB_ALLOWED_VALUES_API', false),
    ],

    /**
     * Name of the driver block from `choices` used by the application.
     *
     * Core tables, migrations and queries are written once and run on every listed database.
     * Each driver needs its PHP extension (`pdo_mysql`, `pdo_sqlite`, `pdo_pgsql`, `pdo_sqlsrv`).
     *
     * Defaults to 'mysql'.
     *
     * @var 'mysql'|'sqlite'|'pgsql'|'sqlsrv'|'clusterRemote'
     */
    'default' => env('DB_DRIVER', 'mysql'),

    /**
     * The choices of database drivers that the application can use.
     *
     * Each driver has its own configuration options.
     *
     * @var array<string, array<string, mixed>>
     */
    'choices' => [
        /**
         * The MySQL database driver, used for MariaDB as well (the server type is recognised from its version).
         *
         * @var array
         */
        'mysql' => [
            'dsn'      => 'mysql:host='. env('DB_HOST', '127.0.0.1') .';port='. env('DB_PORT', 3306) .';dbname='. env('DB_DATABASE', 'Atom') . ';charset='. env('DB_CHARSET', 'utf8mb4'),
            'driver'   => 'mysql',
            'host'     => env('DB_HOST', '127.0.0.1'),
            'port'     => env('DB_PORT', 3306),
            'dbname'   => env('DB_DATABASE', 'Atom'),
            'user'     => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset'  => env('DB_CHARSET', 'utf8mb4'),
            'prefix'   => env('DB_PREFIX', ''),

            // PDO-specific options
            'options'  => [
                // Throwing exceptions instead of silent errors
                PDO::ATTR_ERRMODE            => env('DB_ERRMODE', PDO::ERRMODE_EXCEPTION),
                // Data return format (associative array by default)
                PDO::ATTR_DEFAULT_FETCH_MODE => env('DB_DEFAULT_FETCH_MODE', PDO::FETCH_ASSOC),
                // Disabling emulation of prepared queries
                PDO::ATTR_EMULATE_PREPARES   => env('DB_EMULATE_PREPARES', false),
                // Returning native types without stringifying numeric values
                PDO::ATTR_STRINGIFY_FETCHES  => env('DB_STRINGIFY_FETCHES', false),
                // Permanent connection (not used under Swoole / OpenSwoole, which has its own pool)
                PDO::ATTR_PERSISTENT         => env('DB_PERSISTENT', false),
                // Strict connection timeout in seconds
                PDO::ATTR_TIMEOUT            => (int) env('DB_TIMEOUT', 5),
                // Exception mode
                // PDO::ERRMODE_EXCEPTION       => env('DB_ERRMODE_EXCEPTION', false),
            ] + (\class_exists(Mysql::class) ? [
                // Dates are stored in UTC, so the session always works in this time zone
                Mysql::ATTR_INIT_COMMAND => 'SET NAMES '. env('DB_CHARSET', 'utf8mb4') .', time_zone = \'+00:00\'',
            ] : []),

            // Additional settings (e.g. for migration or cache)
            'engine'    => 'InnoDB',
            'collation' => env('DB_COLLATION', 'utf8mb4_0900_ai_ci'),
            'version'   => env('DB_VERSION', '9.6'),
            'cluster'   => env('DB_CLUSTER', false),
            'atom_replication' => env('DB_ATOM_REPLICATION', false),

            'pool' => $pool,
        ],
        /**
         * The SQLite database driver (`DB_DRIVER=sqlite`): the whole database is one file, no server is needed.
         *
         * @var array<string, mixed>
         */
        'sqlite' => [
            // Keep the file outside `public/`; it is created by the first connection
            'dsn'      => 'sqlite:' . env('DB_PATH', \dirname(__DIR__) . '/storage/private/database.sqlite'),
            'driver'   => 'sqlite',
            'prefix'   => env('DB_PREFIX', ''),
            'options'  => [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
                // Seconds to wait until another process finishes writing
                PDO::ATTR_TIMEOUT            => (int) env('DB_TIMEOUT', 5),
            ],
            'pool' => $pool,
        ],

        /**
         * The PostgreSQL database driver (`DB_DRIVER=pgsql`).
         *
         * Dates are stored in UTC, so the session always works in this time zone.
         *
         * @var array<string, mixed>
         */
        'pgsql' => [
            'dsn'      => 'pgsql:host=' . env('DB_HOST', '127.0.0.1') . ';port=' . env('DB_PORT', 5432) . ';dbname=' . env('DB_DATABASE', 'atom')
                . ";client_encoding=UTF8;options='-c TimeZone=UTC'",
            'driver'   => 'pgsql',
            'user'     => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'prefix'   => env('DB_PREFIX', ''),
            'options'  => [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_PERSISTENT         => (bool) env('DB_PERSISTENT', false),
                PDO::ATTR_TIMEOUT            => (int) env('DB_TIMEOUT', 5),
            ],
            'pool' => $pool,
        ],

        /**
         * The Microsoft SQL Server database driver (`DB_DRIVER=sqlsrv`).
         *
         * @var array<string, mixed>
         */
        'sqlsrv' => [
            'dsn'      => 'sqlsrv:Server=' . env('DB_HOST', '127.0.0.1') . ',' . env('DB_PORT', 1433) . ';Database=' . env('DB_DATABASE', 'Atom')
                . ';LoginTimeout=' . (int) env('DB_TIMEOUT', 5),
            'driver'   => 'sqlsrv',
            'user'     => env('DB_USERNAME', 'sa'),
            'password' => env('DB_PASSWORD', ''),
            'prefix'   => env('DB_PREFIX', ''),
            'options'  => [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ],
            'pool' => $pool,
        ],

        /**
         * Unified remote Atom Cluster database driver (`DB_DRIVER=clusterRemote`).
         *
         * Allows all Atom nodes in a cluster pool to share a remote primary SQL database
         * using the exact same `Atom\DataBase\Database` interface.
         *
         * @var array<string, mixed>
         */
        'clusterRemote' => [
            'dsn' => (string) env(
                'CLUSTER_REMOTE_DB_DSN',
                'mysql:host=' . env('CLUSTER_REMOTE_DB_HOST', env('DB_HOST', '127.0.0.1'))
                . ';port=' . env('CLUSTER_REMOTE_DB_PORT', env('DB_PORT', 3306))
                . ';dbname=' . env('CLUSTER_REMOTE_DB_NAME', env('DB_DATABASE', 'Atom'))
                . ';charset=' . env('CLUSTER_REMOTE_DB_CHARSET', 'utf8mb4')
            ),
            'driver' => (string) env('CLUSTER_REMOTE_DB_DRIVER', 'mysql'),
            'host' => (string) env('CLUSTER_REMOTE_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => (int) env('CLUSTER_REMOTE_DB_PORT', env('DB_PORT', 3306)),
            'dbname' => (string) env('CLUSTER_REMOTE_DB_NAME', env('DB_DATABASE', 'Atom')),
            'user' => (string) env('CLUSTER_REMOTE_DB_USER', env('DB_USERNAME', 'root')),
            'password' => (string) env('CLUSTER_REMOTE_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => (string) env('CLUSTER_REMOTE_DB_CHARSET', 'utf8mb4'),
            'prefix' => (string) env('CLUSTER_REMOTE_DB_PREFIX', env('DB_PREFIX', '')),
            'cluster' => true,
            'atom_replication' => true,
            'options' => [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_TIMEOUT => (int) env('CLUSTER_REMOTE_DB_TIMEOUT', 5),
            ],
            'pool' => [
                'on' => (bool) env('CLUSTER_REMOTE_DB_POOL_ON', true),
                'minConnections' => (int) env('CLUSTER_REMOTE_DB_POOL_MIN', 2),
                'maxConnections' => (int) env('CLUSTER_REMOTE_DB_POOL_MAX', 10),
                'waitTimeoutMs' => (int) env('CLUSTER_REMOTE_DB_POOL_WAIT_MS', 3000),
                'maxIdleTimeSeconds' => (int) env('CLUSTER_REMOTE_DB_POOL_IDLE_SEC', 60),
                'heartbeatIntervalSeconds' => 30,
            ],
        ],
    ],

    /**
     * Configuration for core and application migrations.
     *
     * @var array
     */
    'migrations' => [
        /**
         * Automatically execute pending migrations during kernel startup.
         *
         * Disabled by default (`false`). Ignored when `noDB` or `microservice` mode is active.
         *
         * @var bool
         */
        'autoMigrate' => (bool) env('DB_AUTO_MIGRATE', (bool) env('APP_AUTO_MIGRATE', false)),

        /**
         * Table to store applied core and application migrations.
         *
         * @var string
         */
        'table' => 'migrations',

        /**
         * Whether to update the timestamp of the migration.
         *
         * @var bool
         */
        'update_timestamp' => true,

        /**
         * Directory containing Atom's internal core migration files (`at0001_*.schema.php`).
         *
         * @var string
         */
        'corePath' => __DIR__ . '/../Atom/DataBase/migrations',

        /**
         * Directory containing application-specific migration files (`/migrations`).
         *
         * @var string
         */
        'appPath' => __DIR__ . '/../migrations',
    ],

    /**
     * Redis configuration
     *
     * @var array
     */
    'redis' => [
        /**
         * Is Redis a cluster?
         *
         * @var bool
         */
        'cluster' => (bool) env('REDIS_CLUSTER', false),

        /**
         * Default Redis settings
         *
         * @var array
         */
        'default' => [
            /**
             * Host of the Redis server
             *
             * @var string
             */
            'host'     => env('REDIS_HOST', '127.0.0.1'),

            /**
             * Port of the Redis server
             *
             * @var int
             */
            'port'     => (int) env('REDIS_PORT', 6379),

            /**
             * Optional Redis authentication username (ACL)
             *
             * @var string|null
             */
            'username' => env('REDIS_USERNAME', null),

            /**
             * Optional Redis authentication password
             *
             * @var string|null
             */
            'password' => env('REDIS_PASSWORD', null),

            /**
             * Database number of the Redis server
             *
             * @var int
             */
            'database' => (int) env('REDIS_DATABASE', 0),

            /**
             * Connection timeout in seconds
             *
             * @var float
             */
            'timeout'  => (float) env('REDIS_TIMEOUT', 1.5),

            /**
             * Read/write stream timeout in seconds
             *
             * @var float
             */
            'readTimeout' => (float) env('REDIS_READ_TIMEOUT', 1.5),

            /**
             * Key prefix for multi-service isolation
             *
             * @var string
             */
            'prefix'   => env('REDIS_PREFIX', str_replace(' ', '_', (string) env('APP_NAME', 'Atom')) . '_'),

            /**
             * Connection pool configuration for Swoole coroutines
             *
             * @var array
             */
            'pool'     => [
                'on' => (bool) env('REDIS_POOL_ON', false),
                'minConnections' => (int) env('REDIS_POOL_MIN', 2),
                'maxConnections' => (int) env('REDIS_POOL_MAX', 64),
                'waitTimeoutMs' => (int) env('REDIS_POOL_WAIT_TIMEOUT_MS', 2000),
                'maxIdleTimeSeconds' => (int) env('REDIS_POOL_MAX_IDLE_SECONDS', 60),
            ],
        ],
    ],
    
];
