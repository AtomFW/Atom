<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use Atom\Atom;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\Log\LogTraceEvent;
use Atom\Log\T4LOG;
use Atom\Security\ServerDataVariable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Tests\Atom\Database\TestDatabases;
use Throwable;

/**
 * What Atom does at startup when its server is, or is not, in the table `servers`.
 */
final class CurrentServerTest extends TestCase
{
    use TestDatabases;

    private const string ADDRESS = '10.20.30.40';
    private const array KEYS = [
        'encryption' => ['sharedKey' => 'klucz-wspolny-serwerow-1234'],
        'supervisor' => ['secretKey' => 'klucz-nadzorcy-serwerow-1234'],
    ];

    private Atom $app;
    private Database $database;

    /** @var list<LogTraceEvent> */
    private array $events = [];

    /** @var array<string, mixed> */
    private array $previousConfig;

    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        // Another test may have left an application without a database, which refuses migrations.
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;
        Atom::$app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();

        // The database is shared by tests, so everything done here (also a removed table) is taken back.
        $this->database = self::migratedDatabase('sqlite');
        $this->database->pdo->beginTransaction();
        $configClass = new ReflectionClass(Config::class);
        $this->previousConfig = $configClass->getStaticPropertyValue('from') ?? [];
        $this->setCluster(['on' => false]);

        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = new T4LOG(['driver' => 'null']);
        $app->log->onLogTrace('test', function (LogTraceEvent $event): void {
            $this->events[] = $event;
        });
        $app->config = $configClass->newInstanceWithoutConstructor();
        $this->app = $app;
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
        $this->database->pdo->rollBack();
        new ReflectionClass(Config::class)->setStaticPropertyValue('from', $this->previousConfig);
    }

    public function testServerFromTheTableIsUsedWithoutAnEntryInTheLog(): void
    {
        $this->servers()->register(self::ADDRESS, 'wpisany');

        self::assertSame(self::ADDRESS, $this->find()['ip']);
        self::assertSame([], $this->events);
    }

    public function testMissingServerStopsWithACriticalEntry(): void
    {
        self::assertSame('No data about the server.', $this->stopMessage());

        self::assertCount(1, $this->events);
        self::assertSame('CRIT', $this->events[0]->level);
        self::assertStringContainsString(self::ADDRESS, $this->events[0]->message);
        self::assertFalse($this->servers()->exists(self::ADDRESS));
    }

    public function testMissingServerAddsItselfWhenItIsAllowed(): void
    {
        $server = $this->find(['autoRegister' => true]);

        self::assertGreaterThan(1, (int) $server['id']);
        self::assertSame(self::ADDRESS, $server['ip']);
        self::assertSame(['NOTICE'], \array_column($this->events, 'level'));
        self::assertSame($server['id'], $this->find()['id'], 'the next start finds the row');
    }

    public function testMissingServerOfAClusterAddsItself(): void
    {
        $this->setCluster(['on' => true, 'clusterId' => 'klaster', 'node' => ['id' => 'wezel-2'], ...self::KEYS]);

        self::assertGreaterThan(1, (int) $this->find()['id']);
    }

    public function testServerThatDoesNotKnowTheKeysOfTheClusterIsRefused(): void
    {
        $this->setCluster(['on' => true, 'clusterId' => 'klaster', 'node' => ['id' => 'obcy']]);

        self::assertStringContainsString('CLUSTER_ENCRYPTION_KEY', $this->stopMessage(['autoRegister' => true]));
        self::assertSame(['CRIT'], \array_column($this->events, 'level'));
        self::assertFalse($this->servers()->exists(self::ADDRESS));
    }

    public function testDatabaseWithoutTablesIsACriticalError(): void
    {
        $this->removeTable();

        self::assertStringContainsString('php atom.php migrate', $this->stopMessage());
        self::assertSame(['CRIT'], \array_column($this->events, 'level'));
    }

    public function testTurnedOffTableIsNeverAsked(): void
    {
        $this->removeTable();

        $server = $this->find(['table' => false], $this->servers(self::ADDRESS));

        self::assertSame([1, self::ADDRESS], [$server['id'], $server['ip']]);
        self::assertSame([], $this->events);
    }

    public function testDataMadeWithoutTheTableHasTheSameKeysAsARow(): void
    {
        $row = $this->servers()->register(self::ADDRESS, 'ten sam');
        $local = $this->servers(self::ADDRESS)->get(self::ADDRESS);
        \ksort($row);
        \ksort($local);

        self::assertSame(\array_keys($row), \array_keys($local));
        self::assertEquals($row['provider_id'], $local['provider_id']);
        self::assertEquals($row['type_id'], $local['type_id']);
        self::assertSame(\get_debug_type($row['server_uuid']), \get_debug_type($local['server_uuid']));
    }

    public function testDataMadeWithoutTheTableStaysInTheCache(): void
    {
        $this->removeTable();
        $servers = $this->servers(self::ADDRESS);
        $servers->set(self::ADDRESS, ['cpu_cores' => 8]);

        self::assertTrue($servers->touchLastActiveAt(self::ADDRESS));
        self::assertTrue($servers->touchLastUpdateAt(self::ADDRESS));
        self::assertSame(8, $servers->get(self::ADDRESS)['cpu_cores']);
        self::assertTrue($servers->exists(self::ADDRESS));
        self::assertSame([], $servers->get('10.20.30.41'), 'nothing is known about another server');
        self::assertFalse($servers->exists('10.20.30.41'));
    }

    #[DataProvider('databases')]
    public function testServerAddedByTwoProcessesAtOnceHasOneRow(string $driver): void
    {
        $database = self::migratedDatabase($driver);
        $first = $this->servers(database: $database)->register(self::ADDRESS, 'wezel');
        $second = $this->servers(database: $database)->register(self::ADDRESS, 'wezel');

        self::assertGreaterThan(1, (int) $first['id']);
        self::assertSame($first['id'], $second['id']);
    }

    private function removeTable(): void
    {
        $table = $this->database->tablePrefix . 'servers';
        $this->database->pdo->exec("ALTER TABLE {$table} RENAME TO {$table}_removed");
    }

    /**
     * @param array<string, mixed> $serversConfig
     * @return array<string, mixed>
     */
    private function find(array $serversConfig = [], ?ServerDataVariable $servers = null): array
    {
        return new ReflectionClass(Atom::class)->getMethod('findCurrentServer')
            ->invoke($this->app, $servers ?? $this->servers(), self::ADDRESS, $serversConfig);
    }

    /**
     * @param array<string, mixed> $serversConfig
     * @return string Message of the exception that stops the application, empty when it works on
     */
    private function stopMessage(array $serversConfig = []): string
    {
        try {
            $this->find($serversConfig);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return '';
    }

    private function servers(?string $localAddress = null, ?Database $database = null): ServerDataVariable
    {
        $datetime = new DateTime();
        $datetime::setMacro();

        return new ServerDataVariable(
            $database ?? $this->database,
            new Psr16Cache(new ArrayAdapter()),
            $datetime,
            localAddress: $localAddress,
        );
    }

    /**
     * @param array<string, mixed> $cluster
     */
    private function setCluster(array $cluster): void
    {
        new ReflectionClass(Config::class)->setStaticPropertyValue('from', [...$this->previousConfig, 'cluster' => $cluster]);
    }
}
