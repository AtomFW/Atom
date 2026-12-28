<?php

declare(strict_types=1);

namespace Tests\Atom\Session;

use Atom\DataBase\Database;
use Atom\Session\Store\DatabaseSessionStore;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseSessionStoreTest extends TestCase
{
    private Database $database;
    private DatabaseSessionStore $store;

    protected function setUp(): void
    {
        $this->database = Database::fromExistingPdo(new PDO('sqlite::memory:'))->withPrefix('a_');
        $this->store = new DatabaseSessionStore($this->database, cleanupDivisor: \PHP_INT_MAX);
        $this->store->prepare();
    }

    public function testKeepsOnlyChangesOfEachRequest(): void
    {
        self::assertNull($this->store->read('one'));
        self::assertTrue($this->store->write('one', ['cart' => [1, 2], 'raw' => "\xff\0zażółć"], [], 60));
        self::assertTrue($this->store->write('one', ['name' => 'Ala'], ['cart'], 60));

        self::assertSame(['raw' => "\xff\0zażółć", 'name' => 'Ala'], $this->store->read('one')?->values);
        self::assertSame(1, $this->database->countRows('sessions'));

        $this->store->delete('one');
        self::assertNull($this->store->read('one'));
    }

    public function testExpiredSessionIsNotReadAndIsRemoved(): void
    {
        $this->store->write('old', ['a' => 1], [], 60);
        $this->store->write('new', ['a' => 1], [], 60);
        $this->database->updateRows('sessions', ['expires_at' => \time() - 1], ['session_key' => 'old']);

        self::assertNull($this->store->read('old'));
        self::assertSame(1, $this->store->removeExpired());
        self::assertNotNull($this->store->read('new'));
    }

    public function testPreparingAgainKeepsSessions(): void
    {
        $this->store->write('one', ['a' => 1], [], 60);
        $this->store->prepare();

        self::assertSame(['a' => 1], $this->store->read('one')?->values);
    }

    /**
     * PostgreSQL then reports a repeated value in its own list of tables, and not that the table exists.
     */
    public function testTableMadeByAnotherProcessAtTheSameMomentIsUsed(): void
    {
        $store = new DatabaseSessionStore(self::databaseLosingTheRace(isTableMade: true), cleanupDivisor: \PHP_INT_MAX);
        $store->prepare();

        self::assertTrue($store->write('one', ['a' => 1], [], 60));
        self::assertSame(['a' => 1], $store->read('one')?->values);
    }

    public function testTheSameErrorWithoutTheTableIsNotHidden(): void
    {
        $this->expectException(UniqueConstraintViolationException::class);
        new DatabaseSessionStore(self::databaseLosingTheRace(isTableMade: false))->prepare();
    }

    private static function databaseLosingTheRace(bool $isTableMade): Database
    {
        return Database::fromExistingPdo(new class ('sqlite::memory:', $isTableMade) extends PDO {
            public function __construct(string $dsn, private readonly bool $isTableMade)
            {
                parent::__construct($dsn);
            }

            public function exec(string $statement): int|false
            {
                if (!\str_starts_with($statement, 'CREATE TABLE')) {
                    return parent::exec($statement);
                }
                if ($this->isTableMade) {
                    parent::exec($statement);
                }

                throw new PDOException('UNIQUE constraint failed: pg_type.typname');
            }
        });
    }

    public function testTableOfTheApplicationWithTheSameNameIsNotUsed(): void
    {
        $this->database->rawExecute('CREATE TABLE a_trainings (id INTEGER PRIMARY KEY, title TEXT)');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SESSION_DB_TABLE');
        new DatabaseSessionStore($this->database, 'trainings')->prepare();
    }
}
