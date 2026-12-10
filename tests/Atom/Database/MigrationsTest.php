<?php

declare(strict_types=1);

namespace Tests\Atom\DataBase;

use Atom\Atom;
use Atom\DataBase\Database;
use Atom\DataBase\Migrations;
use Atom\DataBase\SqlMigrationExecutor;
use Atom\DateTime\DateTime;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;

/**
 * Lightweight PDOstatement double for deterministic MySQL `information_schema` & `GET_LOCK` pre-flight testing.
 */
final class MysqlPreFlightStubStatement extends PDOStatement
{
    /** @var list<mixed> */
    private array $results = [];
    private int $cursor = 0;

    /** @var (callable(array<int|string, mixed>): list<mixed>)|null */
    private mixed $resolver = null;

    /**
     * @param (callable(array<int|string, mixed>): list<mixed>) $resolver
     */
    public static function withResolver(callable $resolver): self
    {
        /** @var self $instance */
        $instance = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $instance->resolver = $resolver;
        return $instance;
    }

    /**
     * @param array<int|string, mixed>|null $params
     */
    #[\Override]
    public function execute(?array $params = null): bool
    {
        $this->cursor = 0;
        $resolver = $this->resolver;
        $this->results = $resolver !== null ? $resolver($params ?? []) : [];
        return true;
    }

    #[\Override]
    public function fetchColumn(int $column = 0): mixed
    {
        if (!\array_key_exists($this->cursor, $this->results)) {
            return false;
        }

        $val = $this->results[$this->cursor];
        $this->cursor++;
        return $val;
    }

    #[\Override]
    public function closeCursor(): bool
    {
        $this->cursor = 0;
        return true;
    }
}

/**
 * Lightweight MySQL-driver PDO double recording executed DDL/DML and answering `information_schema` checks.
 */
final class MysqlRecordingFakePdo extends PDO
{
    /** @var list<string> */
    public array $executedSql = [];

    /** @var list<string> */
    public array $lockCalls = [];

    /**
     * @param array<string, true> $existingTables
     * @param array<string, array<string, true>> $existingColumns
     * @param array<string, array<string, true>> $existingIndexes
     * @param array<string, array<string, true>> $existingForeignKeys
     * @param array<string, true> $existingFkRelations
     * @param array<string, true> $tablesWithOrphans
     */
    public function __construct(
        private readonly array $existingTables = [],
        private readonly array $existingColumns = [],
        private readonly array $existingIndexes = [],
        private readonly array $existingForeignKeys = [],
        private readonly array $existingFkRelations = [],
        private readonly array $tablesWithOrphans = [],
    ) {}

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return 'mysql';
        }

        return null;
    }

    #[\Override]
    public function exec(string $statement): int|false
    {
        $this->executedSql[] = $statement;
        return 0;
    }

    /**
     * @param array<int, mixed> $options
     */
    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (\str_contains($query, 'GET_LOCK')) {
            return MysqlPreFlightStubStatement::withResolver(function (array $params): array {
                $this->lockCalls[] = 'GET_LOCK:' . (string) ($params['lock_name'] ?? '');
                return [1];
            });
        }

        if (\str_contains($query, 'RELEASE_LOCK')) {
            return MysqlPreFlightStubStatement::withResolver(function (array $params): array {
                $this->lockCalls[] = 'RELEASE_LOCK:' . (string) ($params['lock_name'] ?? '');
                return [1];
            });
        }

        if (\str_contains($query, 'information_schema.TABLES')) {
            return MysqlPreFlightStubStatement::withResolver(function (array $params): array {
                $tbl = (string) ($params['table'] ?? '');
                return [isset($this->existingTables[$tbl]) ? 1 : 0];
            });
        }

        if (\str_contains($query, 'information_schema.COLUMNS')) {
            return MysqlPreFlightStubStatement::withResolver(function (array $params): array {
                $tbl = (string) ($params['table'] ?? '');
                $col = (string) ($params['column'] ?? '');
                return [isset($this->existingColumns[$tbl][$col]) ? 1 : 0];
            });
        }

        if (\str_contains($query, 'information_schema.STATISTICS')) {
            return MysqlPreFlightStubStatement::withResolver(function (array $params): array {
                $tbl = (string) ($params['table'] ?? '');
                $idx = (string) ($params['idx'] ?? '');
                return [isset($this->existingIndexes[$tbl][$idx]) ? 1 : 0];
            });
        }

        if (\str_contains($query, 'information_schema.KEY_COLUMN_USAGE')) {
            if (\str_contains($query, 'CONSTRAINT_NAME = :constraint_name')) {
                return MysqlPreFlightStubStatement::withResolver(function (array $params): array {
                    $tbl = (string) ($params['table'] ?? '');
                    $fk = (string) ($params['constraint_name'] ?? '');
                    return [isset($this->existingForeignKeys[$tbl][$fk]) ? 1 : 0];
                });
            }

            return MysqlPreFlightStubStatement::withResolver(function (array $params): array {
                $relKey = \sprintf(
                    '%s.%s->%s.%s',
                    (string) ($params['table'] ?? ''),
                    (string) ($params['column'] ?? ''),
                    (string) ($params['ref_table'] ?? ''),
                    (string) ($params['ref_column'] ?? ''),
                );
                return [isset($this->existingFkRelations[$relKey]) ? 1 : 0];
            });
        }

        if (\str_contains($query, 'LEFT JOIN')) {
            return MysqlPreFlightStubStatement::withResolver(function () use ($query): array {
                foreach (\array_keys($this->tablesWithOrphans) as $orphanTable) {
                    if (\str_contains($query, "`{$orphanTable}`")) {
                        return [1];
                    }
                }
                return [];
            });
        }

        return MysqlPreFlightStubStatement::withResolver(static fn(): array => []);
    }
}

final class MigrationsTest extends TestCase
{
    private string $tempDir;
    private PDO $pdo;
    private Database $db;
    private DateTime $datetime;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        $this->tempDir = \dirname(__DIR__, 3) . '/runtime/temp/core_migrations_test_' . \uniqid();
        \mkdir($this->tempDir . '/core', 0777, true);
        \mkdir($this->tempDir . '/app', 0777, true);

        if (isset(Atom::$app)) {
            $this->previousApp = Atom::$app;
        }

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db = Database::fromExistingPdo($this->pdo);
        $this->db->pdo = $this->pdo;
        $this->datetime = new DateTime();
        $this->datetime::setMacro();
    }

    protected function tearDown(): void
    {
        if ($this->previousApp instanceof Atom) {
            Atom::$app = $this->previousApp;
        } else {
            $appRef = new ReflectionClass(Atom::class);
            if ($appRef->getProperty('app')->isInitialized()) {
                /** @var Atom $dummy */
                $dummy = $appRef->newInstanceWithoutConstructor();
                Atom::$app = $dummy;
            }
        }
        \gc_collect_cycles();

        if (\is_dir($this->tempDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->tempDir);
        }
    }

    public function testDiscoversAtomCoreSqlFilesInsideAtomDataBaseMigrations(): void
    {
        $migrations = new Migrations($this->db, $this->datetime);
        $coreDir = $migrations->coreMigrationsDir();

        self::assertDirectoryExists($coreDir);
        $discovered = $migrations->discoverMigrationsInDirectory($coreDir);

        self::assertCount(16, $discovered);
        self::assertArrayHasKey('at0001_create_servers', $discovered);
        self::assertArrayHasKey('at0002_create_allowed_values', $discovered);
        self::assertArrayHasKey('at0003_create_connections', $discovered);
        self::assertArrayHasKey('at0005_create_system_events', $discovered);
        self::assertArrayHasKey('at0015_constraint_system_events', $discovered);
        self::assertArrayHasKey('at0016_create_cron_tasks', $discovered);
        self::assertArrayNotHasKey('ua0001_create_users', $discovered);
    }

    public function testAppliesAndRollsBackSqlMigrationsInCoreAndAppDirectories(): void
    {
        \file_put_contents(
            $this->tempDir . '/core/at0001_nodes.up.sql',
            'CREATE TABLE {{prefix}}nodes (id INTEGER PRIMARY KEY, name TEXT NOT NULL);'
        );
        \file_put_contents(
            $this->tempDir . '/core/at0001_nodes.down.sql',
            'DROP TABLE {{prefix}}nodes;'
        );
        \file_put_contents(
            $this->tempDir . '/app/app0001_items.up.sql',
            "CREATE TABLE {{prefix}}items (id INTEGER PRIMARY KEY, title TEXT NOT NULL);\nINSERT INTO {{prefix}}items (id, title) VALUES (1, 'First');"
        );
        \file_put_contents(
            $this->tempDir . '/app/app0001_items.down.sql',
            'DROP TABLE {{prefix}}items;'
        );

        /** @var Atom $normalApp */
        $normalApp = (new ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
        Atom::$app = $normalApp;

        $migrations = new Migrations($this->db, $this->datetime);
        $applied = $migrations->applyMigrations(
            includeCore: true,
            includeApp: true,
            coreDir: $this->tempDir . '/core',
            appDir: $this->tempDir . '/app',
        );

        self::assertSame(['at0001_nodes', 'app0001_items'], $applied);
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
        self::assertSame(1, $count);

        // Idempotent second run applies nothing
        self::assertSame([], $migrations->applyMigrations(
            includeCore: true,
            includeApp: true,
            coreDir: $this->tempDir . '/core',
            appDir: $this->tempDir . '/app',
        ));

        $rolledBack = $migrations->rollbackMigrations(
            steps: 2,
            coreDir: $this->tempDir . '/core',
            appDir: $this->tempDir . '/app',
        );
        self::assertSame(['app0001_items', 'at0001_nodes'], $rolledBack);
    }

    public function testAllOfficialAtomCoreMigrationsApplyAndRollbackCleanly(): void
    {
        /** @var Atom $normalApp */
        $normalApp = (new ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
        Atom::$app = $normalApp;

        $migrations = new Migrations($this->db, $this->datetime);
        $migrations->config['prefix'] = 'storage_';

        $applied = $migrations->applyCoreMigrations();
        self::assertCount(16, $applied);
        self::assertContains('at0011_insert_servers', $applied);
        self::assertContains('at0012_insert_allowed_values', $applied);

        $serversCount = (int) $this->pdo->query('SELECT COUNT(*) FROM "storage_servers" WHERE "id" = 1')->fetchColumn();
        self::assertSame(1, $serversCount);

        $allowedCount = (int) $this->pdo->query('SELECT COUNT(*) FROM "storage_allowed_values"')->fetchColumn();
        self::assertSame(123, $allowedCount);

        // Second execution is a no-op
        self::assertSame([], $migrations->applyCoreMigrations());

        $rolledBack = $migrations->rollbackMigrations(steps: 16);
        self::assertCount(16, $rolledBack);
    }

    public function testCollisionFreeMigrationOnPrePopulatedProductionSchemaPreservesExistingRowsAndRetiresLegacyAliases(): void
    {
        /** @var Atom $normalApp */
        $normalApp = (new ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
        Atom::$app = $normalApp;

        // 1. Pre-create baseline tables (simulating storage.timonix.pl where at0001..at0010 ran,
        //    and storage_servers already had id = 1 + storage_allowed_values already had custom rows).
        $migrations = new Migrations($this->db, $this->datetime);
        $migrations->config['prefix'] = 'storage_';

        $coreCatalog = $migrations->discoverMigrationsInDirectory($migrations->coreMigrationsDir());
        $executor = new SqlMigrationExecutor($this->pdo);

        foreach (['at0001_create_servers', 'at0002_create_allowed_values', 'at0003_create_connections', 'at0004_create_connections_banned', 'at0005_create_system_events', 'at0006_keys_servers'] as $preMigration) {
            $sql = $migrations->adaptMigration((string) $coreCatalog[$preMigration]['upSql']);
            $executor->executeBatch($sql);
        }

        // Pre-seed production server id = 1 with custom hostname & metadata that MUST NOT be overwritten
        $this->pdo->exec("
            INSERT INTO \"storage_servers\" (
                \"id\", \"server_uuid\", \"hostname\", \"os_name\", \"os_version\", \"ip_address\",
                \"location_id\", \"provider_id\", \"is_active\", \"environment_id\", \"main_service_type_id\",
                \"server_role_id\", \"type_id\", \"user_id\", \"last_online_at\", \"updated_at\", \"added_at\", \"metadata\"
            ) VALUES (
                1, X'0102030405060708090a0b0c0d0e0f10', 'storage.timonix.pl', 'Linux', '6.8.0', X'7f000001',
                13, 97, 1, 14, 114, 23, 95, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '{\"node\":\"prod-storage-1\"}'
            )
        ");

        // Pre-seed one existing allowed_value (id = 1) with custom label
        $this->pdo->exec("
            INSERT INTO \"storage_allowed_values\" (
                \"id\", \"table_name\", \"column_name\", \"value_key\", \"value_label\",
                \"sort_order\", \"is_active\", \"is_system\", \"description\", \"added_by\", \"added_at\", \"updated_at\"
            ) VALUES (
                1, 'connections_banned', 'entity_type_id', 'ip', 'Custom Production IP Label',
                1, 1, 1, 'ip', 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00'
            )
        ");

        // Seed legacy migration records (`a0001_create_servers`, `0011_insert_servers`) in storage_migrations
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS "storage_migrations" (
                "id" INTEGER PRIMARY KEY AUTOINCREMENT,
                "migration" TEXT NOT NULL UNIQUE,
                "migration_hash_file" TEXT NOT NULL,
                "withdrawn" INTEGER NOT NULL DEFAULT 0,
                "server_id" INTEGER NOT NULL DEFAULT 1,
                "updated_at" TEXT NOT NULL,
                "created_at" TEXT NOT NULL
            )
        ');
        $this->pdo->exec("
            INSERT INTO \"storage_migrations\" (\"migration\", \"migration_hash_file\", \"withdrawn\", \"server_id\", \"updated_at\", \"created_at\")
            VALUES
                ('a0001_create_servers', 'legacy_hash_1', 0, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
                ('0011_insert_servers', 'legacy_hash_11', 0, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')
        ");

        // 2. Execute full core migrations against the pre-populated production database: MUST NOT throw 1062 Duplicate entry!
        $applied = $migrations->applyCoreMigrations();
        self::assertCount(16, $applied);

        // 3. Verify existing production server row id = 1 was preserved intact without overwrite or duplication
        $serverRow = $this->pdo->query('SELECT "hostname", "provider_id", "metadata" FROM "storage_servers" WHERE "id" = 1')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($serverRow);
        self::assertSame('storage.timonix.pl', $serverRow['hostname']);
        self::assertSame(97, (int) $serverRow['provider_id']);
        self::assertSame('{"node":"prod-storage-1"}', $serverRow['metadata']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM "storage_servers"')->fetchColumn());

        // 4. Verify existing allowed_values row id = 1 was preserved while missing rows 2..123 were added
        $firstAllowedLabel = (string) $this->pdo->query('SELECT "value_label" FROM "storage_allowed_values" WHERE "id" = 1')->fetchColumn();
        self::assertSame('Custom Production IP Label', $firstAllowedLabel);
        self::assertSame(123, (int) $this->pdo->query('SELECT COUNT(*) FROM "storage_allowed_values"')->fetchColumn());

        // 5. Verify legacy alias records were automatically retired (`withdrawn = 1`) and active list is clean
        $legacyWithdrawnCount = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM \"storage_migrations\" WHERE \"migration\" IN ('a0001_create_servers', '0011_insert_servers') AND \"withdrawn\" = 1"
        )->fetchColumn();
        self::assertSame(2, $legacyWithdrawnCount);

        $activeApplied = $migrations->listAppliedMigrations();
        self::assertCount(16, $activeApplied);
        self::assertNotContains('a0001_create_servers', $activeApplied);
        self::assertNotContains('0011_insert_servers', $activeApplied);
    }

    public function testSqlMigrationExecutorMysqlPreFlightChecksSkipExistingSchemaObjectsAndProtectAgainstCollisions(): void
    {
        $fakeMysqlPdo = new MysqlRecordingFakePdo(
            existingTables: [
                'storage_servers' => true,
                'storage_connections' => true,
                'storage_system_events' => true,
            ],
            existingColumns: [
                'storage_servers' => ['hostname' => true],
            ],
            existingIndexes: [
                'storage_servers' => ['storage_ux_server_uuid' => true],
            ],
            existingForeignKeys: [
                'storage_connections' => ['storage_connections_ibfk_1' => true],
            ],
            existingFkRelations: [],
            tablesWithOrphans: [
                'storage_system_events' => true,
            ],
        );

        $executor = new SqlMigrationExecutor($fakeMysqlPdo);

        $result = $executor->withMigrationLock('storage_migrations', static function () use ($executor): string {
            $executor->executeBatch("
                CREATE TABLE `storage_servers` (`id` INT PRIMARY KEY);
                CREATE TABLE `storage_new_audit` (`id` INT PRIMARY KEY);
                ALTER TABLE `storage_servers`
                    ADD UNIQUE KEY `storage_ux_server_uuid` (`server_uuid`),
                    ADD KEY `storage_ix_new_load` (`cpu_load`);
                ALTER TABLE `storage_servers`
                    ADD COLUMN `hostname` VARCHAR(255) NOT NULL,
                    ADD COLUMN IF NOT EXISTS `cluster_tag` VARCHAR(64) DEFAULT NULL;
                ALTER TABLE `storage_connections`
                    ADD CONSTRAINT `storage_connections_ibfk_1` FOREIGN KEY (`server_id`) REFERENCES `storage_servers` (`id`);
                ALTER TABLE `storage_system_events`
                    ADD CONSTRAINT `storage_system_events_ibfk_1` FOREIGN KEY (`server_id`) REFERENCES `storage_servers` (`id`);
                INSERT INTO `storage_servers` (`id`, `hostname`) VALUES (1, 'storage.timonix.pl');
            ");
            return 'locked-ok';
        });

        self::assertSame('locked-ok', $result);
        self::assertCount(2, $fakeMysqlPdo->lockCalls);
        self::assertStringStartsWith('GET_LOCK:atom_mig_', $fakeMysqlPdo->lockCalls[0]);
        self::assertStringStartsWith('RELEASE_LOCK:atom_mig_', $fakeMysqlPdo->lockCalls[1]);

        // Verify exact filtered SQL executed against MySQL:
        // - `CREATE TABLE storage_servers` was skipped (already exists)
        // - `CREATE TABLE storage_new_audit` was upgraded to `CREATE TABLE IF NOT EXISTS`
        // - `ADD UNIQUE KEY storage_ux_server_uuid` was stripped while `ADD KEY storage_ix_new_load` was kept
        // - `ADD COLUMN hostname` was stripped while `ADD COLUMN cluster_tag` (without non-MySQL IF NOT EXISTS) was kept
        // - `storage_connections_ibfk_1` (already exists) and `storage_system_events_ibfk_1` (has orphans) were skipped
        // - `INSERT INTO` was upgraded to `INSERT IGNORE INTO`
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS `storage_new_audit` (`id` INT PRIMARY KEY)',
            'ALTER TABLE `storage_servers` ADD KEY `storage_ix_new_load` (`cpu_load`)',
            'ALTER TABLE `storage_servers` ADD COLUMN `cluster_tag` VARCHAR(64) DEFAULT NULL',
            "INSERT IGNORE INTO `storage_servers` (`id`, `hostname`) VALUES (1, 'storage.timonix.pl')",
        ], $fakeMysqlPdo->executedSql);
    }

    public function testAutomaticKernelStartupMigrationsRunCollisionFreeOnPrePopulatedDatabase(): void
    {
        $sandboxRoot = $this->tempDir . '/auto_kernel';
        \mkdir($sandboxRoot . '/config', 0777, true);
        \mkdir($sandboxRoot . '/migrations', 0777, true);
        \mkdir($sandboxRoot . '/runtime/log', 0777, true);
        \mkdir($sandboxRoot . '/runtime/cache', 0777, true);
        \mkdir($sandboxRoot . '/runtime/temp', 0777, true);

        $sqlitePath = $sandboxRoot . '/runtime/temp/storage_prod.sqlite';
        $seedPdo = new PDO('sqlite:' . $sqlitePath);
        $seedPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Pre-populate storage_servers with id = 1 (127.0.0.1) BEFORE Atom kernel boots with autoMigrate = true
        $seedExecutor = new SqlMigrationExecutor($seedPdo);
        $seedDb = Database::fromExistingPdo($seedPdo);
        $seedDb->pdo = $seedPdo;
        $seedMigrations = new Migrations($seedDb, $this->datetime);
        $seedMigrations->config['prefix'] = 'storage_';
        $coreCatalog = $seedMigrations->discoverMigrationsInDirectory($seedMigrations->coreMigrationsDir());
        $seedExecutor->executeBatch($seedMigrations->adaptMigration((string) $coreCatalog['at0001_create_servers']['upSql']));

        $seedPdo->exec("
            INSERT INTO \"storage_servers\" (
                \"id\", \"server_uuid\", \"hostname\", \"os_name\", \"os_version\", \"ip_address\",
                \"location_id\", \"provider_id\", \"is_active\", \"environment_id\", \"main_service_type_id\",
                \"server_role_id\", \"type_id\", \"user_id\", \"last_online_at\", \"updated_at\", \"added_at\"
            ) VALUES (
                1, X'aabbccddeeff00112233445566778899', 'storage.timonix.pl', 'Linux', '6.8.0', X'7f000001',
                13, 120, 1, 14, 114, 23, 95, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:00:00'
            )
        ");
        unset($seedPdo);

        \file_put_contents(
            $sandboxRoot . '/migrations/st0001_create_storage_buckets.up.sql',
            'CREATE TABLE {{prefix}}buckets (id INTEGER PRIMARY KEY, slug TEXT NOT NULL, owner_id INTEGER NOT NULL);'
        );
        \file_put_contents(
            $sandboxRoot . '/migrations/st0001_create_storage_buckets.down.sql',
            'DROP TABLE {{prefix}}buckets;'
        );

        $configs = [
            'app' => [
                'name' => 'StorageTimonix',
                'env' => 'test',
                'debug' => true,
                'uri' => 'https://storage.timonix.pl',
                'timezone' => 'UTC',
                'toTimezone' => 'UTC',
                'datetimeFormat' => 'Y-m-d H:i',
                'dateFormat' => 'Y-m-d',
                'timeFormat' => 'H:i',
                'locale' => 'pl',
                'fallbackLocale' => 'en',
                'atomRole' => 'atpi',
                'noDB' => false,
                'browserDetector' => false,
                'connectionInformation' => ['on' => false, 'extension' => false],
                'botDetection' => ['on' => false, 'extension' => false],
                'dom' => ['on' => false],
                'shrink' => ['on' => false, 'autoMinify' => false],
                'head' => ['on' => false, 'description' => 'Storage'],
                'scheme' => ['on' => false, 'automaticallyFreeMemory' => true],
                'webManifest' => ['on' => false, 'autoSave' => false, 'colorTheme' => '#000', 'backgroundColor' => '#000'],
                'connectionSaving' => ['on' => false],
                'actionEventSaving' => ['on' => false],
                'autoMigrate' => ['on' => true, 'core' => true, 'modules' => true, 'app' => true],
                'stateless' => ['on' => true, 'microservice' => ['on' => false]],
            ],
            'database' => [
                'noDB' => false,
                'default' => 'sqlite',
                'choices' => [
                    'sqlite' => [
                        'driver' => 'sqlite',
                        'dsn' => 'sqlite:' . $sqlitePath,
                        'prefix' => 'storage_',
                    ],
                ],
                'migrations' => ['autoMigrate' => true, 'table' => 'migrations'],
            ],
            'cache' => [
                'prefix' => 'st_',
                'default' => 'file',
                'choices' => ['file' => ['driver' => 'file', 'path' => $sandboxRoot . '/runtime/cache']],
            ],
            'session' => [
                'default' => 'file',
                'newSessionWhenLogin' => true,
                'choices' => ['file' => ['driver' => 'file', 'sessionName' => 'ATOM_ST', 'lifetime' => 3600]],
            ],
            'mail' => ['default' => 'smtp', 'choices' => ['smtp' => ['driver' => 'smtp']]],
            'auth' => [
                'default' => ['provider' => 'user'],
                'provider' => ['user' => ['driver' => 'native', 'model' => 'App\\Models\\User']],
            ],
            'filesystem' => ['default' => 'local', 'choices' => ['local' => ['driver' => 'local']]],
            'modul' => [
                'enabled' => [
                    'String' => ['on' => true],
                    'UserAuth' => ['on' => true],
                ],
                'required' => ['String'],
            ],
            'logger' => [
                'default' => 'log',
                'choices' => ['log' => ['driver' => 'log', 'path' => $sandboxRoot . '/runtime/log/']],
                'globalErrors' => ['on' => false],
            ],
            'cluster' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'oauth' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'exchange' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'mcp' => ['on' => false, 'default' => 'http', 'choices' => ['http' => ['driver' => 'http']]],
            'profiler' => ['on' => false, 'default' => 'visual', 'choices' => ['visual' => ['driver' => 'visual']]],
            'inspector' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'async' => ['on' => true, 'default' => 'auto', 'choices' => ['auto' => ['driver' => 'auto']]],
            'uid' => ['on' => true, 'default' => 'uuid7', 'choices' => ['uuid7' => ['driver' => 'uuid7']]],
            'cron' => ['on' => true, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'atpi' => ['on' => true, 'prefix' => '/atpi', 'version' => 'v1', 'strictFormat' => true],
            'updater' => ['on' => true, 'default' => 'local', 'choices' => ['local' => ['driver' => 'local']], 'endpoint' => ['on' => false]],
        ];

        foreach ($configs as $name => $data) {
            \file_put_contents($sandboxRoot . "/config/{$name}.php", "<?php\ndeclare(strict_types=1);\nreturn " . \var_export($data, true) . ";\n");
        }
        \file_put_contents(
            $sandboxRoot . '/.env',
            "APP_ENV=test\nAPP_AUTO_MIGRATE=true\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=test\nDB_USERNAME=root\nDB_PASSWORD=\n",
        );

        $cfgRef = new ReflectionClass(\Atom\Config\Config::class);
        $cfgRef->getProperty('from')->setValue(null, []);

        try {
            $app = new Atom($sandboxRoot);
            self::assertNotNull($app->db);
            self::assertSame('storage.timonix.pl', $app->currentServerData['hostname']);

            $appliedCoreAndApp = $app->db->getMigrations()->listAppliedMigrations();
            self::assertContains('at0011_insert_servers', $appliedCoreAndApp);
            self::assertContains('st0001_create_storage_buckets', $appliedCoreAndApp);

            $usersCount = (int) $app->db->pdo->query('SELECT COUNT(*) FROM "storage_users" WHERE "id" = 1')->fetchColumn();
            self::assertSame(1, $usersCount);
        } finally {
            if (isset($app)) {
                $app->db = null;
                $app->serverDataVariable = null;
                $app->safetyDataStructureVariable = null;
                /** @var Atom $dummy */
                $dummy = (new ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
                Atom::$app = $dummy;
                $app = null;
            }
            unset($_ENV['APP_ENV'], $_ENV['APP_AUTO_MIGRATE'], $_ENV['DB_HOST'], $_ENV['DB_PORT'], $_ENV['DB_DATABASE'], $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD']);
            $cfgRef->getProperty('from')->setValue(null, []);
            \gc_collect_cycles();
        }
    }

    public function testRefusesMigrationsInNoDbMode(): void
    {
        /** @var Atom $noDbApp */
        $noDbApp = (new ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
        $prop = (new ReflectionClass(Atom::class))->getProperty('isNoDb');
        $prop->setValue($noDbApp, true);
        Atom::$app = $noDbApp;

        $migrations = new Migrations($this->db, $this->datetime);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('noDB or microservice mode');
        $migrations->applyMigrations();
    }
}
