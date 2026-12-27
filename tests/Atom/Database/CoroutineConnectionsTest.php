<?php

declare(strict_types=1);

namespace Tests\Atom\Database;

use ArrayObject;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Fiber;
use PDO;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Coroutines of Swoole are imitated with fibers of PHP, so these tests also run without the extension.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CoroutineConnectionsTest extends TestCase
{
    private string $file;
    private Database $database;

    protected function setUp(): void
    {
        self::defineCoroutines();
        DateTime::setMacro();
        $this->file = \sys_get_temp_dir() . '/atom-pool-' . \bin2hex(\random_bytes(6)) . '.sqlite';
        $this->database = new Database(new DateTime(), [
            'dsn' => 'sqlite:' . $this->file,
            'prefix' => 'a_',
            'options' => [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 0],
            'pool' => ['maxConnections' => 2, 'waitTimeoutMs' => 10],
        ]);
        $this->database->rawExecute('CREATE TABLE a_items (id INTEGER PRIMARY KEY, name TEXT)');
    }

    protected function tearDown(): void
    {
        $this->database->close();
        unset($this->database);
        \gc_collect_cycles();
        @\unlink($this->file);
    }

    public function testEveryCoroutineHasItsOwnConnectionAndTransaction(): void
    {
        $database = $this->database;
        $first = self::start(static function () use ($database): void {
            $database->beginTransaction();
            $database->insertRow('items', ['name' => 'first']);
            Fiber::suspend([$database->pdo, $database->getTransactionNestingLevel()]);
            $database->commit();
        });
        $second = self::start(static function () use ($database): void {
            Fiber::suspend([$database->pdo, $database->isTransactionActive(), $database->countRows('items')]);
        });

        [$firstPdo, $level] = $first->result;
        [$secondPdo, $isActive, $visibleRows] = $second->result;
        self::assertNotSame($firstPdo, $secondPdo);
        self::assertNotSame($firstPdo, $database->pdo);
        self::assertSame(1, $level);
        self::assertFalse($isActive);
        self::assertSame(0, $visibleRows);
        self::assertFalse($database->isTransactionActive());

        $first->resume();
        $second->resume();
        self::assertSame(1, $database->countRows('items'));
        self::assertSame(['open' => 2, 'free' => 2, 'waiting' => 0, 'max' => 2], $database->poolState());
    }

    public function testViewWithAnotherPrefixWorksInTheSameTransaction(): void
    {
        $database = $this->database;
        self::start(static function () use ($database): void {
            $view = $database->withPrefix('b_');
            self::assertSame('b_', $view->tablePrefix);
            self::assertSame($database->pdo, $view->pdo);

            $database->beginTransaction();
            $view->beginTransaction();
            self::assertSame(2, $database->getTransactionNestingLevel());
            $view->rawExecute("INSERT INTO a_items (name) VALUES ('nested')");
            $view->rollBack();
            $database->insertRow('items', ['name' => 'kept']);
            $database->commit();
        });

        self::assertSame(['kept'], $database->pluck('items', 'name'));
    }

    public function testTransactionLeftOpenIsRolledBackBeforeTheNextVisitor(): void
    {
        $database = $this->database;
        self::start(static function () use ($database): void {
            $database->beginTransaction();
            $database->insertRow('items', ['name' => 'abandoned']);
        });

        self::start(static function () use ($database): void {
            self::assertFalse($database->pdo->inTransaction());
            self::assertSame(0, $database->countRows('items'));
        });
    }

    public function testConnectionIsGivenBackBeforeALongWaitButNotDuringATransaction(): void
    {
        $database = $this->database;
        self::start(static function () use ($database): void {
            $database->countRows('items');
            $database->releaseConnection();
            self::assertSame(1, $database->poolState()['free'] ?? null);

            $database->beginTransaction();
            $database->insertRow('items', ['name' => 'x']);
            $database->releaseConnection();
            self::assertTrue($database->isTransactionActive());
            self::assertSame(0, $database->poolState()['free'] ?? null);

            $database->releaseConnection(isAbandoned: true);
            self::assertFalse($database->isTransactionActive());
            self::assertSame(1, $database->poolState()['free'] ?? null);
            self::assertSame(0, $database->countRows('items'));
        });
    }

    public function testRowsReadOneByOneKeepTheConnection(): void
    {
        $database = $this->database;
        $database->insertBatch('items', [['name' => 'a'], ['name' => 'b']]);
        self::start(static function () use ($database): void {
            $names = [];
            foreach ($database->stream('SELECT name FROM {{prefix}}items ORDER BY id') as $row) {
                $database->releaseConnection();
                self::assertSame(0, $database->poolState()['free'] ?? null);
                $names[] = $row['name'];
            }
            self::assertSame(['a', 'b'], $names);

            $database->releaseConnection();
            self::assertSame(1, $database->poolState()['free'] ?? null);
        });
    }

    public function testClosedConnectionIsReplaced(): void
    {
        $database = $this->database;
        self::start(static function () use ($database): void {
            $lost = $database->pdo;
            $database->close();
            self::assertNotSame($lost, $database->pdo);
            self::assertSame(1, $database->poolState()['open'] ?? null);
        });

        $boot = $database->pdo;
        $database->close();
        self::assertNotSame($boot, $database->pdo);
        self::assertSame(0, $database->countRows('items'));
    }

    public function testNoFreeConnectionIsReportedClearly(): void
    {
        $database = $this->database;
        $busy = [];
        foreach ([1, 2] as $ignored) {
            $busy[] = self::start(static fn(): mixed => Fiber::suspend($database->pdo));
        }

        $message = '';
        self::start(static function () use ($database, &$message): void {
            try {
                $database->countRows('items');
            } catch (RuntimeException $e) {
                $message = $e->getMessage();
            }
        });
        self::assertStringContainsString('All 2 database connections', $message);
        foreach ($busy as $coroutine) {
            $coroutine->resume();
        }
        self::assertSame(2, $database->poolState()['free'] ?? null);
    }

    public function testDatabaseInMemoryIsSharedBecauseItCannotBeOpenedAgain(): void
    {
        $database = new Database(new DateTime(), ['dsn' => 'sqlite::memory:']);
        $boot = $database->pdo;
        self::start(static fn() => self::assertSame($boot, $database->pdo));
        $database->close();
        self::assertSame($boot, $database->pdo);
    }

    /**
     * Runs the work as a coroutine up to its first `Fiber::suspend()`; `resume()` goes on.
     */
    private static function start(\Closure $work): object
    {
        $coroutine = new class ($work) {
            public mixed $result = null;

            /** @var Fiber<mixed, mixed, mixed, mixed> */
            private Fiber $fiber;

            public function __construct(\Closure $work)
            {
                $this->fiber = new Fiber(static function () use ($work): void {
                    try {
                        $work();
                    } finally {
                        \Swoole\Coroutine::runDeferred();
                    }
                });
                $this->result = $this->fiber->start();
            }

            public function resume(): void
            {
                $this->result = $this->fiber->resume();
            }
        };

        return $coroutine;
    }

    private static function defineCoroutines(): void
    {
        $double = new class () {
            /** @var array<int, list<callable(): void>> */
            private static array $deferred = [];

            /** @var array<int, ArrayObject<string, mixed>> */
            private static array $contexts = [];

            public static function getCid(): int
            {
                $fiber = Fiber::getCurrent();

                return $fiber !== null ? \spl_object_id($fiber) : -1;
            }

            public static function getPcid(int $id = 0): int
            {
                return -1;
            }

            /**
             * @return ArrayObject<string, mixed>
             */
            public static function getContext(int $id = 0): ArrayObject
            {
                return self::$contexts[$id !== 0 ? $id : self::getCid()] ??= new ArrayObject();
            }

            public static function defer(callable $callback): void
            {
                self::$deferred[self::getCid()][] = $callback;
            }

            public static function runDeferred(): void
            {
                $callbacks = self::$deferred[self::getCid()] ?? [];
                unset(self::$deferred[self::getCid()]);
                foreach (\array_reverse($callbacks) as $callback) {
                    $callback();
                }
            }
        };
        \class_alias($double::class, 'Swoole\Coroutine');
    }
}
