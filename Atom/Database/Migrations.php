<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\MigrationContext;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigrationLoader;
use Atom\DataBase\Schema\ServerColumn;
use Atom\DataBase\Schema\TableDefinition;
use Atom\DateTime\DateTime;
use PDOStatement;
use RuntimeException;

use function array_keys;
use function array_slice;
use function clamp;
use function count;
use function date;
use function file_get_contents;
use function hash;
use function hash_file;
use function is_array;
use function is_dir;
use function is_file;
use function ksort;
use function pathinfo;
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
 * Database schema migration runner for Atom's internal `Atom/DataBase/migrations` directory
 * and the application's `/migrations` directory, with SHA-512/256 integrity hashing.
 *
 * Supported files:
 * - `<name>.schema.php`: described in PHP, works on every database (used by Atom itself)
 * - `<name>.up.sql` / `<name>.down.sql` / `<name>.sql`: plain SQL
 * - `<name>.php`: class with `up()` / `down()` methods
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

    /**
     * Migrations of the core that belong now to modules: `servers` to AtomCluster, `connections` and `system_events` to
     * VisitorStats, `connections_banned` to AccessGuard and `cron_tasks` to Cron. The modules find the existing tables and
     * only bring them up to date.
     *
     * @var array<string, true>
     */
    private const array MOVED_TO_MODULES = [
        'create_servers' => true,
        'create_connections' => true,
        'create_connections_banned' => true,
        'create_system_events' => true,
        'keys_servers' => true,
        'keys_connections' => true,
        'keys_connections_banned' => true,
        'keys_system_events' => true,
        'insert_servers' => true,
        'constraint_connections' => true,
        'constraint_connections_banned' => true,
        'constraint_system_events' => true,
        'create_cron_tasks' => true,
        'servers_and_bans_of_one_user' => true,
    ];

    /** @var array<string, mixed> */
    public array $config;

    private readonly SqlMigrationExecutor $sqlExecutor;

    public function __construct(
        public readonly Database $database,
        public readonly DateTime $datetime,
    ) {
        $this->config = $this->database->getConfig();
        $this->sqlExecutor = new SqlMigrationExecutor($this->database);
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
     * Applies pending Atom core migrations (`Atom/DataBase/migrations`) and/or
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
     * Applies only Atom's internal migrations located in `Atom/DataBase/migrations`.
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

                    $this->executeDown($name, $catalog[$name]);
                    $this->deleteMigrationRecord($name);
                    $rolledBack[] = $name;
                }

                return $rolledBack;
            },
        );
    }

    /**
     * Rolls back an explicit ordered list of migration identifiers (used by `Atom\Modules\Updater\UpdateManager`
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

                    $this->executeDown($name, $catalog[$name]);
                    $this->deleteMigrationRecord($name);
                    unset($appliedSet[$name]);
                    $rolledBack[] = $name;
                }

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

        return $this->compare($this->getAppliedMigrations(), $includeCore, $includeApp, $coreDir, $appDir);
    }

    /**
     * Migrations that were not applied yet. Unlike `status()` it only reads, also in a database never migrated before.
     *
     * @return list<array{scope: string, migration: string}>
     */
    public function pending(?string $appDir = null): array
    {
        $this->assertDatabaseAllowed();
        $schema = $this->schema();
        $applied = [];
        if ($schema->hasTable('migrations')) {
            // Older versions of Atom did not have the column `withdrawn`.
            $criteria = $schema->hasColumn('migrations', 'withdrawn') ? ['withdrawn' => 0] : [];
            $applied = \array_values(\array_map(Row::toString(...), $this->store()->pluck('migrations', 'migration', $criteria, limit: 0)));
        }
        $pending = [];
        foreach ($this->compare($applied, true, true, null, $appDir) as $row) {
            if (!$row['applied']) {
                $pending[] = ['scope' => $row['scope'], 'migration' => $row['migration']];
            }
        }

        return $pending;
    }

    /**
     * @param list<string> $applied
     * @return list<array{scope: string, migration: string, applied: bool, hash: string}>
     */
    private function compare(array $applied, bool $includeCore, bool $includeApp, ?string $coreDir, ?string $appDir): array
    {
        $appliedSet = \array_fill_keys($applied, true);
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
     * Discovers migrations inside a directory sorted naturally by base identifier.
     *
     * A `.schema.php` file wins over SQL files of the same name, which may remain after an update of Atom.
     *
     * @return array<string, array{upSql: ?string, downSql: ?string, phpFile: ?string, schemaFile: ?string, hash: string}>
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

        /** @var array<string, array{upSql: ?string, downSql: ?string, phpFile: ?string, schemaFile: ?string, hash: string}> $discovered */
        $discovered = [];
        $schemaMigrations = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.gitkeep') {
                continue;
            }

            $fullPath = $directory . \DIRECTORY_SEPARATOR . $entry;
            if (!\is_file($fullPath)) {
                continue;
            }

            $schemaName = SchemaMigrationLoader::nameOf($entry);
            if ($schemaName !== null) {
                $schemaMigrations[$schemaName] = [
                    'upSql' => null,
                    'downSql' => null,
                    'phpFile' => null,
                    'schemaFile' => $fullPath,
                    'hash' => \hash('sha512/256', $this->readFileStrict($fullPath)),
                ];
                continue;
            }

            if (\str_ends_with($entry, '.up.sql')) {
                $baseName = \substr($entry, 0, -7);
                $sql = $this->readFileStrict($fullPath);
                $existing = $discovered[$baseName] ?? ['upSql' => null, 'downSql' => null, 'phpFile' => null, 'schemaFile' => null, 'hash' => ''];
                $existing['upSql'] = $sql;
                $existing['hash'] = \hash('sha512/256', $sql . '|' . ($existing['downSql'] ?? ''));
                $discovered[$baseName] = $existing;
                continue;
            }

            if (\str_ends_with($entry, '.down.sql')) {
                $baseName = \substr($entry, 0, -9);
                $sql = $this->readFileStrict($fullPath);
                $existing = $discovered[$baseName] ?? ['upSql' => null, 'downSql' => null, 'phpFile' => null, 'schemaFile' => null, 'hash' => ''];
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
                    'schemaFile' => null,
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
                    'schemaFile' => null,
                    'hash' => $fileHash !== false ? $fileHash : '',
                ];
            }
        }

        $discovered = $schemaMigrations + $discovered;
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
     * @param array{upSql: ?string, downSql: ?string, phpFile: ?string, schemaFile: ?string, hash: string} $spec
     */
    private function executeUp(string $name, array $spec): void
    {
        if ($spec['schemaFile'] !== null) {
            SchemaMigrationLoader::load($spec['schemaFile'])->up($this->schema());
            return;
        }

        if ($spec['phpFile'] !== null) {
            $this->runPhpMigration($name, $spec['phpFile'], 'up');
            return;
        }

        if ($spec['upSql'] === null || \trim($spec['upSql']) === '') {
            throw new RuntimeException("Migration '{$name}' does not define UP SQL statements.");
        }

        $this->executeSqlBatch($this->adaptMigration($spec['upSql']));
    }

    /**
     * @param array{upSql: ?string, downSql: ?string, phpFile: ?string, schemaFile: ?string, hash: string} $spec
     */
    private function executeDown(string $name, array $spec): void
    {
        if ($spec['schemaFile'] !== null) {
            SchemaMigrationLoader::load($spec['schemaFile'])->down($this->schema());
            return;
        }

        if ($spec['phpFile'] !== null) {
            $this->runPhpMigration($name, $spec['phpFile'], 'down');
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
        $schema = $this->schema();
        $schema->createTable('migrations', static function (TableDefinition $table): void {
            $table->comment('control of all migrations in the instance');
            $table->integer('id')->autoIncrement();
            $table->string('migration')->collation(Collation::Ascii)->comment('migration name file');
            $table->string('migration_hash_file', 128)->collation(Collation::Ascii)->comment('to verify existing migrations');
            $table->flag('withdrawn')->default(0)->comment('0 = used, 1 = withdrawn');
            ServerColumn::add($table);
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('time when the data was updated');
            $table->dateTime('created_at')->useCurrent()->comment('time when migration was added');
        });
        ServerColumn::replaceServerId($schema, 'migrations', '{{prefix}}idx_migrations_server_id');
        $this->withdrawMovedMigrations();
    }

    /**
     * A migration that moved to a module is no longer in the history of the core, so it cannot be rolled back from here.
     */
    private function withdrawMovedMigrations(): void
    {
        $applied = \array_fill_keys($this->getAppliedMigrations(), true);
        foreach (\array_keys($applied) as $name) {
            if (
                \preg_match('/^(?:at|a|m)?\d{4}_([a-z0-9_]+)(?:\.php)?$/i', $name, $match) === 1
                && isset(self::MOVED_TO_MODULES[\strtolower($match[1])])
            ) {
                $this->withdrawMigrationRecord($name, $applied);
            }
        }
    }

    /**
     * @return list<string>
     */
    protected function getAppliedMigrations(): array
    {
        return $this->appliedNames(\SortDirection::Ascending);
    }

    /**
     * @return list<string>
     */
    private function fetchAppliedDesc(): array
    {
        return $this->appliedNames(\SortDirection::Descending);
    }

    /**
     * Runs a migration written as a class named like its file. The class gets this object in its property `db`.
     */
    private function runPhpMigration(string $name, string $file, string $method): void
    {
        require_once $file;
        $className = \pathinfo($file, \PATHINFO_FILENAME);
        if (!\class_exists($className, false)) {
            throw new RuntimeException("PHP migration '{$name}' does not define the class {$className}.");
        }
        $instance = new $className();
        self::give($instance, 'db', $this);
        $run = [$instance, $method];
        if (!\is_callable($run)) {
            throw new RuntimeException("PHP migration '{$name}' does not define a {$method}() method.");
        }
        $run();
    }

    private static function give(object $target, string $property, mixed $value): void
    {
        $target->{$property} = $value;
    }

    /**
     * @return list<string>
     */
    private function appliedNames(\SortDirection $direction): array
    {
        $names = $this->store()->pluck('migrations', 'migration', ['withdrawn' => 0], orderBy: 'id', direction: $direction, limit: 0);

        return \array_values(\array_map(Row::toString(...), $names));
    }

    /**
     * @param list<array{name: string, hash: string}> $newMigrations
     */
    protected function saveMigrations(array $newMigrations): void
    {
        $store = $this->store();
        $now = $this->nowSql();

        foreach ($newMigrations as $migration) {
            $data = ['migration_hash_file' => $migration['hash'], 'withdrawn' => 0, 'updated_at' => $now];
            if ($store->exists('migrations', ['migration' => $migration['name']])) {
                $store->updateRows('migrations', $data, ['migration' => $migration['name']]);
                continue;
            }

            $store->insertRow('migrations', [
                'migration' => $migration['name'],
                ...$data,
                'server_uuid' => $this->context()->serverUuid(),
                'created_at' => $now,
            ], ['server_uuid' => 'binary']);
        }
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

        $this->store()->updateRows(
            'migrations',
            ['withdrawn' => 1, 'updated_at' => $this->nowSql()],
            ['migration' => $legacyName, 'withdrawn' => 0],
        );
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

    private function deleteMigrationRecord(string $migrationName): void
    {
        $this->store()->deleteRows('migrations', ['migration' => $migrationName]);
    }

    public function prepare(string $sql): PDOStatement
    {
        return $this->database->getPdo()->prepare($this->database->interpolatePrefix($sql));
    }

    public function adaptMigration(string $sql): string
    {
        $context = $this->context();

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
                $context->hostname,
                $context->osName,
                $context->osVersion,
                $context->serverAddress,
                $context->now,
                $context->domain,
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

    /**
     * Connection that adds the table prefix of the migrations.
     */
    private function store(): Database
    {
        return $this->database->withPrefix($this->safePrefix());
    }

    private function schema(): SchemaBuilder
    {
        return SchemaBuilder::forDatabase($this->store(), $this->context());
    }

    private function context(): MigrationContext
    {
        return MigrationContext::forThisServer(
            Settings::of($this->config)->string('uri', 'http://localhost'),
            Settings::of($this->config)->string('server_addr', '127.0.0.1'),
            $this->datetime->utc()->now(),
        );
    }

    private function nowSql(): string
    {
        return $this->context()->now;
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
        $configured = Settings::of($this->config)->string('prefix');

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
