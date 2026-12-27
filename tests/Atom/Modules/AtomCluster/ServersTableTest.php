<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\AtomCluster;

use Atom\Async\RuntimeDetector;
use Atom\Atom;
use Atom\Component\Cache\CacheWrapper;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\HttpFoundation\Request;
use Atom\Log\LogTraceEvent;
use Atom\Modules\AtomCluster\AtomCluster;
use Atom\Modules\AtomCluster\ServerRegistry;
use Atom\Server\ServerIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;
use Throwable;

/**
 * What the module does at startup when this server is, or is not, in the table `servers`.
 */
final class ServersTableTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    private const string UUID = '01a0b0c0-d0e0-7f00-8a10-203040506070';
    private const string ADDRESS = '10.20.30.40';
    private const array KEYS = [
        'encryption' => ['sharedKey' => 'klucz-wspolny-serwerow-1234'],
        'supervisor' => ['secretKey' => 'klucz-nadzorcy-serwerow-1234'],
    ];

    private Database $database;

    /** @var list<LogTraceEvent> */
    private array $events = [];

    protected function setUp(): void
    {
        // The database is shared by tests, so everything done here (also a removed table) is taken back.
        $this->database = self::migratedDatabase('sqlite');
        $this->database->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->database->pdo->rollBack();
    }

    public function testMissingServerAddsItselfAndTheNextStartFindsTheRow(): void
    {
        $row = $this->start(['servers' => ['on' => true]])->servers()?->ofServer(self::UUID);

        self::assertSame(self::ADDRESS, $row['ip'] ?? null);
        self::assertSame(\gethostname(), $row['hostname']);
        self::assertSame(['NOTICE'], $this->levels());

        $this->events = [];
        self::assertSame($row['id'], $this->start(['servers' => ['on' => true]])->servers()?->ofServer(self::UUID)['id']);
        self::assertSame([], $this->levels());
        self::assertSame(1, $this->database->countRows('servers'));
    }

    public function testMissingServerStopsWithACriticalEntryWhenItMayNotAddItself(): void
    {
        self::assertSame('No data about the server.', $this->stopMessage(['servers' => ['on' => true, 'autoRegister' => false]]));

        self::assertSame(['CRIT'], $this->levels());
        self::assertSame(0, $this->database->countRows('servers'));
    }

    public function testClusterUsesTheTableWithoutAnotherSetting(): void
    {
        $cluster = $this->start(['on' => true, 'clusterId' => 'klaster', 'node' => ['id' => 'wezel-2'], ...self::KEYS]);

        self::assertNotSame([], $cluster->servers()?->ofServer(self::UUID));
    }

    public function testServerThatDoesNotKnowTheKeysOfTheClusterIsRefused(): void
    {
        $message = $this->stopMessage(['on' => true, 'clusterId' => 'klaster', 'node' => ['id' => 'obcy'], 'servers' => ['on' => true]]);

        self::assertStringContainsString('CLUSTER_ENCRYPTION_KEY', $message);
        self::assertSame(['CRIT'], $this->levels());
        self::assertSame(0, $this->database->countRows('servers'));
    }

    public function testDatabaseWithoutTheTableIsACriticalError(): void
    {
        $this->removeTable();

        self::assertStringContainsString('php atom.php migrate', $this->stopMessage(['servers' => ['on' => true]]));
        self::assertSame(['CRIT'], $this->levels());
    }

    public function testTurnedOffTableIsNeverAsked(): void
    {
        $this->removeTable();

        self::assertNull($this->start(['on' => false])->servers());
        self::assertNull($this->start(['on' => true, 'servers' => ['on' => false], ...self::KEYS])->servers());
        self::assertSame([], $this->levels());
    }

    public function testRequestMarksTheServerAsActive(): void
    {
        $servers = $this->start(['servers' => ['on' => true]])->servers();
        $this->database->updateRows('servers', ['last_online_at' => '2020-01-01 00:00:00'], ['hostname' => (string) \gethostname()]);
        $servers?->ofServer(self::UUID, true);

        $this->send('GET', '/nothing');

        self::assertGreaterThan('2020-01-02', (string) $this->database->fetchValue('servers', 'last_online_at', ['hostname' => (string) \gethostname()]));
    }

    #[DataProvider('databases')]
    public function testChangedAddressAndNameStayInOneRow(string $driver): void
    {
        $database = self::migratedDatabase($driver);
        $servers = self::registry($database);
        $server = self::server();
        $id = $servers->register($server, self::ADDRESS)['id'];
        $database->updateRows('servers', ['hostname' => 'old-name'], ['id' => $id]);
        $servers->ofServer(self::UUID, true);

        $row = $servers->checkIn($server, '10.20.30.41');
        self::assertSame([$id, '10.20.30.41', \gethostname()], [$row['id'], $row['ip'], $row['hostname']]);
        self::assertSame('10.20.30.41', $servers->checkIn($server, '127.0.0.1')['ip'], 'a command does not know the address of the server');
        self::assertSame(1, $database->countRows('servers', ['id' => $id]));
    }

    public function testActivityIsNotSavedAtEveryRequest(): void
    {
        $servers = self::registry($this->database);
        $id = $servers->register(self::server(), self::ADDRESS)['id'];
        // Changed without the knowledge of the registry, so a write at the next check-in would be visible.
        $this->database->updateRows('servers', ['last_online_at' => '2020-01-01 00:00:00'], ['id' => $id]);

        $servers->checkIn(self::server(), self::ADDRESS);
        self::assertStringStartsWith('2020-01-01', (string) $this->database->fetchValue('servers', 'last_online_at', ['id' => $id]));

        $servers->ofServer(self::UUID, true);
        $servers->checkIn(self::server(), self::ADDRESS);
        self::assertStringStartsNotWith('2020-01-01', (string) $this->database->fetchValue('servers', 'last_online_at', ['id' => $id]));
    }

    #[DataProvider('databases')]
    public function testServerAddedByTwoProcessesAtOnceHasOneRow(string $driver): void
    {
        $database = self::migratedDatabase($driver);
        $first = self::registry($database)->register(self::server(), self::ADDRESS);
        $second = self::registry($database)->register(self::server(), self::ADDRESS);

        self::assertGreaterThan(0, (int) $first['id']);
        self::assertSame($first['id'], $second['id']);
    }

    /**
     * @param array<string, mixed> $cluster Settings from `config/cluster.php`
     */
    private function start(array $cluster): AtomCluster
    {
        $app = $this->startApplication($this->database, ['cluster' => $cluster]);
        $app->server = self::server();
        $app->runtime = RuntimeDetector::detect([], []);
        $app->request = Request::fromRequest('GET', '/', serverParams: ['SERVER_ADDR' => self::ADDRESS]);
        new ReflectionProperty(Atom::class, 'cacheAtom')->setValue($app, new CacheWrapper(new ArrayAdapter()));
        $app->log->onLogTrace('test', function (LogTraceEvent $event): void {
            $this->events[] = $event;
        });
        $module = new AtomCluster();
        $module->boot($app);

        return $module;
    }

    /**
     * @param array<string, mixed> $cluster
     * @return string Message of the exception that stops the application, empty when it works on
     */
    private function stopMessage(array $cluster): string
    {
        try {
            $this->start($cluster);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return '';
    }

    /**
     * @return list<string> Levels of the important entries in the log
     */
    private function levels(): array
    {
        return \array_values(\array_diff(\array_column($this->events, 'level'), ['DEBUG', 'INFO']));
    }

    private function removeTable(): void
    {
        $table = $this->database->tablePrefix . 'servers';
        $this->database->pdo->exec("ALTER TABLE {$table} RENAME TO {$table}_removed");
    }

    private static function registry(Database $database): ServerRegistry
    {
        DateTime::setMacro();

        return new ServerRegistry($database, new Psr16Cache(new ArrayAdapter()), new DateTime());
    }

    private static function server(): ServerIdentity
    {
        return ServerIdentity::ofProject(\sys_get_temp_dir(), self::UUID);
    }
}
