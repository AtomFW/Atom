<?php

declare(strict_types=1);

namespace Tests\Atom\Config;

use Atom\Config\EnvironmentVariables;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The drivers offered in `config/database.php` are ready to use.
 */
final class DatabaseConfigTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $this->previousEnv = $_ENV;
        $_ENV = [];
    }

    protected function tearDown(): void
    {
        $_ENV = $this->previousEnv;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function addresses(): array
    {
        return [
            'MySQL' => ['mysql', 'mysql:host=db.test;port=1;dbname=shop;charset=utf8mb4'],
            'PostgreSQL' => ['pgsql', "pgsql:host=db.test;port=1;dbname=shop;client_encoding=UTF8;options='-c TimeZone=UTC'"],
            'SQL Server' => ['sqlsrv', 'sqlsrv:Server=db.test,1;Database=shop;LoginTimeout=5'],
        ];
    }

    #[DataProvider('addresses')]
    public function testServerAddressComesFromTheEnvironment(string $driver, string $dsn): void
    {
        $_ENV = ['DB_HOST' => 'db.test', 'DB_PORT' => '1', 'DB_DATABASE' => 'shop', 'DB_USERNAME' => 'anna', 'DB_PASSWORD' => 'x'];
        $config = self::drivers()[$driver];

        self::assertSame($dsn, $config['dsn']);
        self::assertSame(['anna', 'x'], [$config['user'], $config['password']]);
    }

    public function testMySqlSessionWorksInUtc(): void
    {
        $options = self::drivers()['mysql']['options'];

        self::assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE]);
        self::assertFalse($options[PDO::ATTR_EMULATE_PREPARES]);
        self::assertSame("SET NAMES utf8mb4, time_zone = '+00:00'", $options[\Pdo\Mysql::ATTR_INIT_COMMAND]);
    }

    public function testOptionsOfEveryDriverHaveValuesOfTheRightType(): void
    {
        foreach (self::drivers() as $name => $driver) {
            foreach ($driver['options'] ?? [] as $attribute => $value) {
                self::assertIsInt($attribute, $name);
                if ($attribute !== \Pdo\Mysql::ATTR_INIT_COMMAND) {
                    self::assertTrue(\is_int($value) || \is_bool($value), "Option {$attribute} of {$name}");
                }
            }
        }
    }

    public function testSqliteNeedsOnlyThePathOfTheFile(): void
    {
        $_ENV = ['DB_PATH' => ':memory:'];
        $config = self::drivers()['sqlite'];
        self::assertSame('sqlite::memory:', $config['dsn']);

        DateTime::setMacro();
        self::assertSame('sqlite', new Database(new DateTime(), $config)->driverName());

        $_ENV = [];
        self::assertStringEndsWith('/storage/private/database.sqlite', self::drivers()['sqlite']['dsn']);
    }

    /**
     * @return array<string, array{bool, array<string, string>}>
     */
    public static function environments(): array
    {
        return [
            'default driver' => [true, []],
            'MySQL' => [true, ['DB_DRIVER' => 'mysql']],
            'SQLite' => [false, ['DB_DRIVER' => 'SQLite ']],
            'no database' => [false, ['DB_DRIVER' => 'mysql', 'APP_NO_DB' => 'true']],
            'microservice' => [false, ['APP_MICROSERVICE' => '(true)']],
            'flag switched off' => [true, ['DB_NO_DB' => 'false']],
        ];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('environments')]
    public function testAddressOfAServerIsRequiredOnlyForServers(bool $isRequired, array $values): void
    {
        self::assertSame($isRequired, EnvironmentVariables::needsDatabaseServer(static fn(string $key): ?string => $values[$key] ?? null));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function drivers(): array
    {
        return (static fn(): array => require \dirname(__DIR__, 3) . '/config/database.php')()['choices'];
    }
}
