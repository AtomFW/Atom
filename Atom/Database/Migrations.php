<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Atom\Atom;
use Atom\DateTime\DateTime;
use PDO;
use PDOStatement;
use RuntimeException;

use function array_keys;
use function array_slice;
use function clamp;
use function count;
use function date;
use function file_get_contents;
use function gethostname;
use function hash;
use function hash_file;
use function is_array;
use function is_dir;
use function is_file;
use function ksort;
use function pathinfo;
use function php_uname;
use function preg_match;
use function preg_replace;
use function preg_split;
use function rtrim;
use function scandir;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * Database schema migration runner supporting SQL (`.up.sql` / `.down.sql` / `.sql`)
 * and PHP migrations across Atom's internal `Atom/DataBase/migrations` directory
 * and the application's `/migrations` directory, with SHA-512/256 integrity hashing.
 */
final class Migrations
{
    /**
     * Canonical core (`at*`) and `UserAuth` (`ua*`) migration slugs that supersede legacy `a0001..a0019` / `m*` / `0001_*` files.
     *
     * @var array<string, true>
     */
    private const array CANONICAL_SUPERSEDED_SLUGS = [
        'create_servers' => true,
        'create_allowed_values' => true,
        'create_connections' => true,
        'create_connections_banned' => true,
        'create_system_events' => true,
        'keys_servers' => true,
        'keys_allowed_values' => true,
        'keys_connections' => true,
        'keys_connections_banned' => true,
        'keys_system_events' => true,
        'insert_servers' => true,
        'insert_allowed_values' => true,
        'constraint_connections' => true,
        'constraint_connections_banned' => true,
        'constraint_system_events' => true,
        'create_cron_tasks' => true,
        'create_users' => true,
        'keys_users' => true,
        'insert_users' => true,
        'create_password_resets_token' => true,
    ];

    /** @var array<string, mixed> */
    public array $config;

    private readonly SqlMigrationExecutor $sqlExecutor;

    public function __construct(
        public readonly Database $database,
        public readonly DateTime $datetime,
    ) {
        $this->config = $this->database->getConfig();
        $this->sqlExecutor = new SqlMigrationExecutor($this->database->pdo);
    }

    public function coreMigrationsDir(): string
    {
        return __DIR__ . \DIRECTORY_SEPARATOR . 'migrations';
    }

    public function appMigrationsDir(): string
    {
        $root = Atom::$ROOT_DIR !== '' ? \rtrim(Atom::$ROOT_DIR, '/\\') : \dirname(__DIR__, 2);

        return $root . \DIRECTORY_SEPARATOR . 'migrations';
    }

    /**
     * Applies pending Atom core SQL migrations (`Atom/DataBase/migrations`) and/or
     * application migrations (`/migrations`).
     *
     * @return list<string> Applied migration identifiers
     */
    public function applyMigrations(
        bool $includeCore = true,
        bool $includeApp = true,
        ?string $coreDir = null,
        ?string $appDir = null,
    ): array {
        $this->assertDatabaseAllowed();

        return $this->sqlExecutor->withMigrationLock(
            $this->migrationsTableName(),
            function () use ($includeCore, $includeApp, $coreDir, $appDir): array {
                $this->createMigrationsTable();

                $applied = [];

                if ($includeCore) {
                    $applied = [...$applied, ...$this->applyDirectoryMigrations($coreDir ?? $this->coreMigrationsDir(), requiredDir: false, isCoreScope: true)];
                }

                if ($includeApp) {
                    $applied = [...$applied, ...$this->applyDirectoryMigrations($appDir ?? $this->appMigrationsDir(), requiredDir: false, isCoreScope: false)];
                }

                if ($applied === []) {
                    $this->log('There are no migrations to apply');
                }

                return $applied;
            },
        );
    }

    /**
     * Applies only Atom's internal SQL migrations located in `Atom/DataBase/migrations`.
     *
     * @return list<string>
     */
    public function applyCoreMigrations(?string $coreDir = null): array
    {
        return $this->applyMigrations(includeCore: true, includeApp: false, coreDir: $coreDir);
    }

    /**
     * Applies only application-level migrations located in `/migrations`.
     *
     * @return list<string>
     */
    public function applyAppMigrations(?string $appDir = null): array
    {
        return $this->applyMigrations(includeCore: false, includeApp: true, appDir: $appDir);
    }

    /**
     * Rolls back applied migrations (`down`) in reverse chronological order.
     *
     * @return list<string>
     */
    public function rollbackMigrations(
        int $steps = 1,
        ?string $coreDir = null,
        ?string $appDir = null,
    ): array {
        $this->assertDatabaseAllowed();

        return $this->sqlExecutor->withMigrationLock(
            $this->migrationsTableName(),
            function () use ($steps, $coreDir, $appDir): array {
                $this->createMigrationsTable();

                $safeSteps = \clamp($steps, 1, 100_000);
                $historyDesc = $this->fetchAppliedDesc();
                $toRollback = \array_slice($historyDesc, 0, $safeSteps);

                if ($toRollback === []) {
                    return [];
                }

                $catalog = [
                    ...$this->discoverMigrationsInDirectory($coreDir ?? $this->coreMigrationsDir()),
                    ...$this->discoverMigrationsInDirectory($appDir ?? $this->appMigrationsDir()),
                ];

                $rolledBack = [];
                foreach ($toRollback as $name) {
                    if (!isset($catalog[$name])) {
                        throw new RuntimeException("Cannot downgrade missing migration '{$name}'.");
                    }

                    if (!$this->isSqlite() && $this->downTouchesServersTable($name, $catalog[$name])) {
                        $this->dropServerForeignKeyIfExists();
                    }

                    $this->executeDown($name, $catalog[$name]);
                    $this->deleteMigrationRecord($name);
                    $rolledBack[] = $name;
                }

                $this->ensureServerForeignKeyIfReady();

                return $rolledBack;
            },
        );
    }

    /**
     * Rolls back an explicit ordered list of migration identifiers (used by `Atom\Updater\UpdateManager`
     * to surgically downgrade only migrations applied within a specific update checkpoint).
     *
     * @param list<string> $migrationNames
     * @return list<string>
     */
    public function rollbackSpecificMigrations(
        array $migrationNames,
        ?string $coreDir = null,
        ?string $appDir = null,
    ): array {
        $this->assertDatabaseAllowed();

        return $this->sqlExecutor->withMigrationLock(
            $this->migrationsTableName(),
            function () use ($migrationNames, $coreDir, $appDir): array {
                $this->createMigrationsTable();

                if ($migrationNames === []) {
                    return [];
                }

                $appliedSet = [];
                foreach ($this->getAppliedMigrations() as $appliedName) {
                    $appliedSet[$appliedName] = true;
                }

                $catalog = [
                    ...$this->discoverMigrationsInDirectory($coreDir ?? $this->coreMigrationsDir()),
                    ...$this->discoverMigrationsInDirectory($appDir ?? $this->appMigrationsDir()),
                ];

                $rolledBack = [];
                foreach ($migrationNames as $name) {
                    if (!isset($appliedSet[$name])) {
                        continue;
                    }

                    if (!isset($catalog[$name])) {
                        throw new RuntimeException("Cannot downgrade missing migration '{$name}'.");
                    }

                    if (!$this->isSqlite() && $this->downTouchesServersTable($name, $catalog[$name])) {
                        $this->dropServerForeignKeyIfExists();
                    }

                    $this->executeDown($name, $catalog[$name]);
                    $this->deleteMigrationRecord($name);
                    unset($appliedSet[$name]);
                    $rolledBack[] = $name;
                }

                $this->ensureServerForeignKeyIfReady();

                return $rolledBack;
            },
        );
    }

    /**
     * Returns all currently applied Core and Application migration names in chronological order.
     *
     * @return list<string>
     */
    public function listAppliedMigrations(): array
    {
        $this->assertDatabaseAllowed();
        $this->createMigrationsTable();

        return $this->getAppliedMigrations();
    }

    /**
     * Returns detailed migration status (`core` and `app`) with pending/applied flags.
     *
     * @return list<array{scope: string, migration: string, applied: bool, hash: string}>
     */
    public function status(
        bool $includeCore = true,
        bool $includeApp = true,
        ?string $coreDir = null,
        ?string $appDir = null,
    ): array {
        $this->assertDatabaseAllowed();
        $this->createMigrationsTable();

        $appliedSet = [];
        foreach ($this->getAppliedMigrations() as $appliedName) {
            $appliedSet[$appliedName] = true;
        }

        $rows = [];
        if ($includeCore) {
            foreach ($this->discoverMigrationsInDirectory($coreDir ?? $this->coreMigrationsDir()) as $name => $spec) {
                $rows[] = [
                    'scope' => 'core',
                    'migration' => $name,
                    'applied' => isset($appliedSet[$name]),
                    'hash' => $spec['hash'],
                ];
            }
        }

        if ($includeApp) {
            foreach ($this->discoverMigrationsInDirectory($appDir ?? $this->appMigrationsDir()) as $name => $spec) {
                if ($this->isSupersededLegacyMigration($name)) {
                    continue;
                }
                $rows[] = [
                    'scope' => 'app',
                    'migration' => $name,
                    'applied' => isset($appliedSet[$name]),
                    'hash' => $spec['hash'],
                ];
            }
        }

        return $rows;
    }

    /**
     * Discovers SQL and PHP migrations inside a directory sorted naturally by base identifier.
     *
     * @return array<string, array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string}>
     */
    public function discoverMigrationsInDirectory(string $directory): array
    {
        if (!\is_dir($directory)) {
            return [];
        }

        $entries = \scandir($directory);
        if ($entries === false) {
            return [];
        }

        /** @var array<string, array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string}> $discovered */
        $discovered = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.gitkeep') {
                continue;
            }

            $fullPath = $directory . \DIRECTORY_SEPARATOR . $entry;
            if (!\is_file($fullPath)) {
                continue;
            }

            if (\str_ends_with($entry, '.up.sql')) {
                $baseName = \substr($entry, 0, -7);
                $sql = $this->readFileStrict($fullPath);
                $existing = $discovered[$baseName] ?? ['upSql' => null, 'downSql' => null, 'phpFile' => null, 'hash' => ''];
                $existing['upSql'] = $sql;
                $existing['hash'] = \hash('sha512/256', $sql . '|' . ($existing['downSql'] ?? ''));
                $discovered[$baseName] = $existing;
                continue;
            }

            if (\str_ends_with($entry, '.down.sql')) {
                $baseName = \substr($entry, 0, -9);
                $sql = $this->readFileStrict($fullPath);
                $existing = $discovered[$baseName] ?? ['upSql' => null, 'downSql' => null, 'phpFile' => null, 'hash' => ''];
                $existing['downSql'] = $sql;
                $existing['hash'] = \hash('sha512/256', ($existing['upSql'] ?? '') . '|' . $sql);
                $discovered[$baseName] = $existing;
                continue;
            }

            if (\str_ends_with($entry, '.sql')) {
                $baseName = \pathinfo($entry, \PATHINFO_FILENAME);
                $rawSql = $this->readFileStrict($fullPath);
                [$upSql, $downSql] = $this->parseCombinedSql($rawSql);
                $discovered[$baseName] = [
                    'upSql' => $upSql,
                    'downSql' => $downSql,
                    'phpFile' => null,
                    'hash' => \hash('sha512/256', $rawSql),
                ];
                continue;
            }

            if (\str_ends_with($entry, '.php')) {
                $fileHash = \hash_file('sha512/256', $fullPath);
                $discovered[$entry] = [
                    'upSql' => null,
                    'downSql' => null,
                    'phpFile' => $fullPath,
                    'hash' => $fileHash !== false ? $fileHash : '',
                ];
            }
        }

        \ksort($discovered, \SORT_NATURAL);

        return $discovered;
    }

    /**
     * @return list<string>
     */
    private function applyDirectoryMigrations(string $migrationsDir, bool $requiredDir, bool $isCoreScope = false): array
    {
        if (!\is_dir($migrationsDir)) {
            if ($requiredDir) {
                throw new RuntimeException("Migrations directory does not exist: {$migrationsDir}");
            }

            return [];
        }

        $available = $this->discoverMigrationsInDirectory($migrationsDir);
        if ($available === []) {
            return [];
        }

        $appliedSet = [];
        foreach ($this->getAppliedMigrations() as $name) {
            $appliedSet[$name] = true;
        }

        $appliedNames = [];

        foreach ($available as $name => $spec) {
            if (!$isCoreScope && $this->isSupersededLegacyMigration($name)) {
                $this->withdrawMigrationRecord($name, $appliedSet);
                continue;
            }

            if (isset($appliedSet[$name])) {
                continue;
            }

            $this->log("Applying migration {$name}");
            $this->executeUp($name, $spec);
            $this->retireLegacyAliasesFor($name, $appliedSet);
            $this->saveMigrations([
                [
                    'name' => $name,
                    'hash' => $spec['hash'],
                ],
            ]);
            $appliedSet[$name] = true;
            $this->log("Applied migration {$name}");

            $appliedNames[] = $name;
        }

        return $appliedNames;
    }

    /**
     * @param array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string} $spec
     */
    private function executeUp(string $name, array $spec): void
    {
        if ($spec['phpFile'] !== null) {
            require_once $spec['phpFile'];
            $className = \pathinfo($spec['phpFile'], \PATHINFO_FILENAME);
            $instance = new $className();
            $instance->db = $this;
            $instance->up();
            return;
        }

        if ($spec['upSql'] === null || \trim($spec['upSql']) === '') {
            throw new RuntimeException("Migration '{$name}' does not define UP SQL statements.");
        }

        $this->executeSqlBatch($this->adaptMigration($spec['upSql']));
    }

    /**
     * @param array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string} $spec
     */
    private function executeDown(string $name, array $spec): void
    {
        if ($spec['phpFile'] !== null) {
            require_once $spec['phpFile'];
            $className = \pathinfo($spec['phpFile'], \PATHINFO_FILENAME);
            $instance = new $className();
            $instance->db = $this;
            if (!\method_exists($instance, 'down')) {
                throw new RuntimeException("PHP migration '{$name}' does not define a down() method.");
            }
            $instance->down();
            return;
        }

        if ($spec['downSql'] === null || \trim($spec['downSql']) === '') {
            throw new RuntimeException("SQL migration '{$name}' does not define DOWN SQL statements.");
        }

        $this->executeSqlBatch($this->adaptMigration($spec['downSql']));
    }

    private function executeSqlBatch(string $sqlBatch): void
    {
        $this->sqlExecutor->executeBatch($sqlBatch);
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function parseCombinedSql(string $rawSql): array
    {
        if (\preg_match('/^\s*--\s*@down\b/im', $rawSql, $downMatch, \PREG_OFFSET_CAPTURE) === 1) {
            $downOffset = $downMatch[0][1];
            $upPart = \substr($rawSql, 0, $downOffset);
            $downPart = \substr($rawSql, $downOffset + \strlen($downMatch[0][0]));
            $upClean = \preg_replace('/^\s*--\s*@up\b[^\r\n]*\r?\n?/im', '', $upPart) ?? $upPart;

            return [\trim($upClean), \trim($downPart)];
        }

        $upOnly = \preg_replace('/^\s*--\s*@up\b[^\r\n]*\r?\n?/im', '', $rawSql) ?? $rawSql;

        return [\trim($upOnly), null];
    }

    protected function createMigrationsTable(): void
    {
        $table = $this->migrationsTableName();

        if ($this->isSqlite()) {
            $this->database->pdo->exec("
                CREATE TABLE IF NOT EXISTS \"{$table}\" (
                    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                    \"migration\" TEXT NOT NULL UNIQUE,
                    \"migration_hash_file\" TEXT NOT NULL,
                    \"withdrawn\" INTEGER NOT NULL DEFAULT 0,
                    \"server_id\" INTEGER NOT NULL DEFAULT 1,
                    \"updated_at\" TEXT NOT NULL,
                    \"created_at\" TEXT NOT NULL
                )
            ");
            return;
        }

        $this->database->pdo->exec("
            CREATE TABLE IF NOT EXISTS `{$table}` (
                `id` int NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `migration` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'migration name file',
                `migration_hash_file` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'to verify existing migrations',
                `withdrawn` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0 = used, 1 = withdrawn',
                `server_id` mediumint UNSIGNED NOT NULL COMMENT 'from which server it was added | id from servers table',
                `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT 'time when the data was updated',
                `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT 'time when migration was added'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='control of all migrations in the instance';
        ");

        $idxName = $this->safePrefix() . 'idx_migrations_server_id';
        $stmt = $this->database->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND COLUMN_NAME = :col
        ');
        $stmt->execute(['table' => $table, 'col' => 'server_id']);
        try {
            $exists = (int) $stmt->fetchColumn() > 0;
        } finally {
            $stmt->closeCursor();
        }

        if (!$exists) {
            $this->database->pdo->exec("ALTER TABLE `{$table}` ADD KEY `{$idxName}` (`server_id`);");
        }
    }

    /**
     * @return list<string>
     */
    protected function getAppliedMigrations(): array
    {
        $table = $this->migrationsTableName();
        $sql = $this->isSqlite()
            ? "SELECT \"migration\" FROM \"{$table}\" WHERE \"withdrawn\" = 0 ORDER BY \"id\" ASC"
            : "SELECT `migration` FROM `{$table}` WHERE `withdrawn` = 0 ORDER BY `id` ASC";

        $statement = $this->database->pdo->prepare($sql);
        $statement->execute();

        $items = [];
        try {
            while (($col = $statement->fetchColumn()) !== false) {
                $items[] = (string) $col;
            }
        } finally {
            $statement->closeCursor();
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function fetchAppliedDesc(): array
    {
        $table = $this->migrationsTableName();
        $sql = $this->isSqlite()
            ? "SELECT \"migration\" FROM \"{$table}\" WHERE \"withdrawn\" = 0 ORDER BY \"id\" DESC"
            : "SELECT `migration` FROM `{$table}` WHERE `withdrawn` = 0 ORDER BY `id` DESC";

        $statement = $this->database->pdo->prepare($sql);
        $statement->execute();

        $items = [];
        try {
            while (($col = $statement->fetchColumn()) !== false) {
                $items[] = (string) $col;
            }
        } finally {
            $statement->closeCursor();
        }

        return $items;
    }

    /**
     * @param list<array{name: string, hash: string}> $newMigrations
     */
    protected function saveMigrations(array $newMigrations): void
    {
        $table = $this->migrationsTableName();
        $datetimeSQL = $this->datetime->utc()->now()->format('Y-m-d H:i:s.u');
        $isSqlite = $this->isSqlite();

        $existsSql = $isSqlite
            ? "SELECT \"id\" FROM \"{$table}\" WHERE \"migration\" = :name LIMIT 1"
            : "SELECT `id` FROM `{$table}` WHERE `migration` = :name LIMIT 1";

        $updateSql = $isSqlite
            ? "UPDATE \"{$table}\" SET \"migration_hash_file\" = :hash, \"withdrawn\" = 0, \"updated_at\" = :updated_at WHERE \"migration\" = :name"
            : "UPDATE `{$table}` SET `migration_hash_file` = :hash, `withdrawn` = 0, `updated_at` = :updated_at WHERE `migration` = :name";

        $insertSql = $isSqlite
            ? "INSERT INTO \"{$table}\" (\"migration\", \"migration_hash_file\", \"withdrawn\", \"server_id\", \"updated_at\", \"created_at\")
               VALUES (:name, :hash, 0, 1, :updated_at, :created_at)"
            : "INSERT INTO `{$table}` (`migration`, `migration_hash_file`, `withdrawn`, `server_id`, `updated_at`, `created_at`)
               VALUES (:name, :hash, 0, 1, :updated_at, :created_at)";

        $existsStmt = $this->database->pdo->prepare($existsSql);
        $updateStmt = $this->database->pdo->prepare($updateSql);
        $insertStmt = $this->database->pdo->prepare($insertSql);

        foreach ($newMigrations as $migration) {
            $existsStmt->execute(['name' => $migration['name']]);
            try {
                $existingId = $existsStmt->fetchColumn();
            } finally {
                $existsStmt->closeCursor();
            }

            if ($existingId !== false) {
                $updateStmt->execute([
                    'name' => $migration['name'],
                    'hash' => $migration['hash'],
                    'updated_at' => $datetimeSQL,
                ]);
            } else {
                $insertStmt->execute([
                    'name' => $migration['name'],
                    'hash' => $migration['hash'],
                    'updated_at' => $datetimeSQL,
                    'created_at' => $datetimeSQL,
                ]);
            }
        }

        $this->ensureServerForeignKeyIfReady();
    }

    /**
     * Returns true when `$migrationName` is a pre-split legacy migration (`a0001..a0019`, `m0001..`, `0001..`,
     * with or without `.php`) whose schema responsibility moved into Atom Core (`at*`) or `UserAuth` (`ua*`).
     */
    private function isSupersededLegacyMigration(string $migrationName): bool
    {
        if (\preg_match('/^(?:a|m)?\d{4}_([a-z0-9_]+)(?:\.php)?$/i', $migrationName, $m) !== 1) {
            return false;
        }

        return isset(self::CANONICAL_SUPERSEDED_SLUGS[\strtolower($m[1])]);
    }

    /**
     * @param array<string, bool> $appliedSet
     */
    private function withdrawMigrationRecord(string $legacyName, array &$appliedSet): void
    {
        if (!isset($appliedSet[$legacyName])) {
            return;
        }

        $table = $this->migrationsTableName();
        $datetimeSQL = $this->datetime->utc()->now()->format('Y-m-d H:i:s.u');
        $withdrawSql = $this->isSqlite()
            ? "UPDATE \"{$table}\" SET \"withdrawn\" = 1, \"updated_at\" = :updated_at WHERE \"migration\" = :legacy AND \"withdrawn\" = 0"
            : "UPDATE `{$table}` SET `withdrawn` = 1, `updated_at` = :updated_at WHERE `migration` = :legacy AND `withdrawn` = 0";

        $stmt = $this->database->pdo->prepare($withdrawSql);
        $stmt->execute([
            'legacy' => $legacyName,
            'updated_at' => $datetimeSQL,
        ]);
        unset($appliedSet[$legacyName]);
    }

    /**
     * Marks superseded legacy migration names (e.g. `a0008_keys_servers.php`, `a0011_insert_servers`, or `0011_insert_servers`
     * replaced by `at0006_keys_servers` / `at0011_insert_servers`) as `withdrawn = 1` once the canonical migration succeeds.
     *
     * @param array<string, bool> $appliedSet
     */
    private function retireLegacyAliasesFor(string $canonicalName, array &$appliedSet): void
    {
        if (\preg_match('/^[a-z]{2}(\d{4}_([a-z0-9_]+))$/i', $canonicalName, $m) !== 1) {
            return;
        }

        $numericSlug = $m[1];
        $actionSlug = \strtolower($m[2]);

        foreach ([$numericSlug, 'a' . $numericSlug, 'm' . $numericSlug] as $baseCandidate) {
            foreach ([$baseCandidate, $baseCandidate . '.php'] as $candidate) {
                if ($candidate !== $canonicalName) {
                    $this->withdrawMigrationRecord($candidate, $appliedSet);
                }
            }
        }

        foreach (\array_keys($appliedSet) as $appliedName) {
            if ($appliedName === $canonicalName) {
                continue;
            }
            if (
                \preg_match('/^(?:a|m)?\d{4}_([a-z0-9_]+)(?:\.php)?$/i', $appliedName, $am) === 1
                && \strtolower($am[1]) === $actionSlug
            ) {
                $this->withdrawMigrationRecord($appliedName, $appliedSet);
            }
        }
    }

    /**
     * Attaches `migrations.server_id -> servers.id` foreign key on MySQL/MariaDB only once
     * the `servers` table exists AND contains matching parent rows for all recorded migrations
     * (including the default server `id = 1` seeded by `at0011_insert_servers`).
     */
    private function ensureServerForeignKeyIfReady(): void
    {
        if ($this->isSqlite()) {
            return;
        }

        $table = $this->migrationsTableName();
        $serversTable = $this->safePrefix() . 'servers';

        $serversTableCheck = $this->database->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :servers_table
        ');
        $serversTableCheck->execute(['servers_table' => $serversTable]);
        try {
            $hasServersTable = (int) $serversTableCheck->fetchColumn() > 0;
        } finally {
            $serversTableCheck->closeCursor();
        }

        if (!$hasServersTable) {
            return;
        }

        $constraintCheck = $this->database->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND COLUMN_NAME = :column
              AND REFERENCED_TABLE_NAME IS NOT NULL
        ');
        $constraintCheck->execute([
            'table' => $table,
            'column' => 'server_id',
        ]);
        try {
            $hasConstraint = (int) $constraintCheck->fetchColumn() > 0;
        } finally {
            $constraintCheck->closeCursor();
        }

        if ($hasConstraint) {
            return;
        }

        $defaultServerCheck = $this->database->pdo->prepare("SELECT COUNT(*) FROM `{$serversTable}` WHERE `id` = 1");
        $defaultServerCheck->execute();
        try {
            $hasDefaultServer = (int) $defaultServerCheck->fetchColumn() > 0;
        } finally {
            $defaultServerCheck->closeCursor();
        }

        if (!$hasDefaultServer) {
            return;
        }

        $orphanCheck = $this->database->pdo->prepare("
            SELECT COUNT(*)
            FROM `{$table}` AS `m`
            LEFT JOIN `{$serversTable}` AS `s` ON `s`.`id` = `m`.`server_id`
            WHERE `s`.`id` IS NULL
        ");
        $orphanCheck->execute();
        try {
            $orphanCount = (int) $orphanCheck->fetchColumn();
        } finally {
            $orphanCheck->closeCursor();
        }

        if ($orphanCount > 0) {
            return;
        }

        $constraintName = $this->safePrefix() . 'migrations_ibfk_1';
        $this->database->pdo->exec(
            "ALTER TABLE `{$table}` ADD CONSTRAINT `{$constraintName}` FOREIGN KEY (`server_id`) REFERENCES `{$serversTable}` (`id`);"
        );
    }

    private function dropServerForeignKeyIfExists(): void
    {
        if ($this->isSqlite()) {
            return;
        }

        $table = $this->migrationsTableName();
        $fkQuery = $this->database->pdo->prepare('
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND COLUMN_NAME = :column
              AND REFERENCED_TABLE_NAME IS NOT NULL
        ');
        $fkQuery->execute([
            'table' => $table,
            'column' => 'server_id',
        ]);

        $constraintNames = [];
        try {
            while (($fkName = $fkQuery->fetchColumn()) !== false) {
                $safeFk = \preg_replace('/[^a-zA-Z0-9_]/', '', (string) $fkName) ?? '';
                if ($safeFk !== '') {
                    $constraintNames[] = $safeFk;
                }
            }
        } finally {
            $fkQuery->closeCursor();
        }

        foreach ($constraintNames as $safeFk) {
            $this->database->pdo->exec("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$safeFk}`;");
        }
    }

    /**
     * @param array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string} $spec
     */
    private function downTouchesServersTable(string $name, array $spec): bool
    {
        if ($spec['phpFile'] !== null) {
            return true;
        }

        $downSql = $spec['downSql'] ?? '';
        $serversTable = $this->safePrefix() . 'servers';

        return \str_contains($downSql, '{{prefix}}servers')
            || \str_contains($downSql, $serversTable)
            || \str_contains($name, 'servers');
    }

    private function deleteMigrationRecord(string $migrationName): void
    {
        $table = $this->migrationsTableName();
        $sql = $this->isSqlite()
            ? "DELETE FROM \"{$table}\" WHERE \"migration\" = :name"
            : "DELETE FROM `{$table}` WHERE `migration` = :name";

        $stmt = $this->database->pdo->prepare($sql);
        $stmt->execute(['name' => $migrationName]);
    }

    public function prepare(string $sql): PDOStatement
    {
        return $this->database->pdo->prepare($sql);
    }

    public function adaptMigration(string $sql): string
    {
        $rawIp = \trim((string) ($this->config['server_addr'] ?? '127.0.0.1'));
        $safeIp = \filter_var($rawIp, \FILTER_VALIDATE_IP) !== false ? $rawIp : '127.0.0.1';

        return \str_replace(
            [
                '{{prefix}}',
                '{{hostname}}',
                '{{osname}}',
                '{{osversion}}',
                '{{osip}}',
                '{{datetimeutcsql}}',
                '{{domain}}',
            ],
            [
                $this->safePrefix(),
                (string) (\gethostname() ?: 'localhost'),
                \php_uname('s'),
                \php_uname('r'),
                $safeIp,
                $this->datetime->utc()->now()->format('Y-m-d H:i:s.u'),
                (string) ($this->config['uri'] ?? 'http://localhost'),
            ],
            $sql,
        );
    }

    private function assertDatabaseAllowed(): void
    {
        if (isset(Atom::$app) && Atom::$app->isNoDbMode()) {
            throw new RuntimeException('Database SQL migrations cannot run while Atom is in noDB or microservice mode.');
        }
    }

    private function isSqlite(): bool
    {
        return \strtolower((string) $this->database->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }

    private function readFileStrict(string $path): string
    {
        $contents = \file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Failed to read migration file: {$path}");
        }

        return $contents;
    }

    private function safePrefix(): string
    {
        $configured = (string) ($this->config['prefix'] ?? '');

        return Database::sanitizePrefix($configured !== '' ? $configured : $this->database->getTablePrefix());
    }

    private function migrationsTableName(): string
    {
        return $this->safePrefix() . 'migrations';
    }

    private function log(string $message): void
    {
        if (\PHP_SAPI === 'cli' && !\defined('PHPUNIT_COMPOSER_INSTALL')) {
            \fwrite(\STDOUT, '[' . \date('Y-m-d H:i:s') . '] - ' . $message . \PHP_EOL);
        }
    }
}
