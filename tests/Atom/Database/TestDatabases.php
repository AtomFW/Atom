<?php

declare(strict_types=1);

namespace Tests\Atom\Database;

use Atom\DataBase\Database;
use Atom\DataBase\Schema\SchemaInspector;
use Atom\DateTime\DateTime;
use Atom\Modules\ModuleMigrationRunner;
use PDO;
use PHPUnit\Framework\Attributes\AfterClass;

/**
 * Databases for integration tests. SQLite works in memory and is always available.
 *
 * MySQL (or MariaDB) and PostgreSQL are used when their address is in the environment, otherwise their tests are skipped:
 *
 *     ATOM_TEST_MYSQL_DSN="mysql:host=127.0.0.1;port=3306;dbname=atom_test;charset=utf8mb4"
 *     ATOM_TEST_PGSQL_DSN="pgsql:host=127.0.0.1;port=5432;dbname=atom_test"
 *
 * plus `ATOM_TEST_MYSQL_USER`, `ATOM_TEST_MYSQL_PASSWORD`, `ATOM_TEST_PGSQL_USER` and `ATOM_TEST_PGSQL_PASSWORD`.
 * Every test class works on tables with its own random prefix and removes only these tables at the end.
 */
trait TestDatabases
{
    /** @var array<string, Database> */
    private static array $opened = [];

    /** @var array<string, true> */
    private static array $migrated = [];

    /**
     * @return array<string, array{string}>
     */
    public static function databases(): array
    {
        return ['SQLite' => ['sqlite'], 'MySQL' => ['mysql'], 'PostgreSQL' => ['pgsql']];
    }

    /**
     * Connection shared by the tests of the class.
     */
    private static function openDatabase(string $driver): Database
    {
        return self::$opened[$driver] ??= self::connect($driver, 'it' . \bin2hex(\random_bytes(4)) . '_');
    }

    /**
     * The same connection after all core and module migrations.
     */
    private static function migratedDatabase(string $driver): Database
    {
        $database = self::openDatabase($driver);
        if (!isset(self::$migrated[$driver])) {
            $database->getMigrations()->applyCoreMigrations();
            new ModuleMigrationRunner($database, $database->tablePrefix)->migrateUp();
            self::$migrated[$driver] = true;
        }

        return $database;
    }

    private static function connect(string $driver, string $prefix): Database
    {
        $variable = 'ATOM_TEST_' . \strtoupper($driver);
        $dsn = $driver === 'sqlite' ? 'sqlite::memory:' : (string) \getenv("{$variable}_DSN");
        if ($dsn === '') {
            self::markTestSkipped("Set {$variable}_DSN to run this test on {$driver}.");
        }

        $options = [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
        if ($driver === 'mysql') {
            $options[\Pdo\Mysql::ATTR_INIT_COMMAND] = "SET NAMES utf8mb4, time_zone = '+00:00'";
        }

        DateTime::setMacro();

        return new Database(new DateTime(), [
            'dsn' => $dsn,
            'user' => (string) \getenv("{$variable}_USER"),
            'password' => (string) \getenv("{$variable}_PASSWORD"),
            'prefix' => $prefix,
            'options' => $options,
        ]);
    }

    /**
     * @return list<string> names of the tables with the prefix of this connection
     */
    private static function ownTables(Database $database): array
    {
        return \array_values(\array_filter(
            new SchemaInspector($database)->tableNames(),
            static fn(string $table): bool => \str_starts_with($table, $database->tablePrefix),
        ));
    }

    private static function dropOwnTables(Database $database): void
    {
        $isMySql = $database->driverName() === 'mysql';
        if ($isMySql) {
            $database->rawExecute('SET FOREIGN_KEY_CHECKS = 0');
        }

        $suffix = $database->driverName() === 'pgsql' ? ' CASCADE' : '';
        foreach (self::ownTables($database) as $table) {
            $database->rawExecute('DROP TABLE ' . $database->quoteIdentifier($table) . $suffix);
        }

        if ($isMySql) {
            $database->rawExecute('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    #[AfterClass]
    public static function removeTestTables(): void
    {
        foreach (self::$opened as $database) {
            self::dropOwnTables($database);
        }

        self::$opened = [];
        self::$migrated = [];
    }
}
