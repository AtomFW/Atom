<?php

declare(strict_types=1);

namespace Tests\Atom\Database;

use App\Models\User;
use Atom\Atom;
use Atom\Cache\MemoryCacheManager;
use Atom\Component\Task\Driver\DoctrineDriver;
use Atom\Component\Task\QueueManager;
use Atom\Cron\CronTaskRecord;
use Atom\Cron\Store\DatabaseCronStore;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\HttpFoundation\Request;
use Atom\Log\LogEvent;
use Atom\Log\T4LOG;
use Atom\Modules\AccessGuard\AccessGuard;
use Atom\Security\ConnectionSaving;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Security\ServerDataVariable;
use Atom\Types\Point;
use Atom\Updater\UpdateCheckpoint;
use Atom\Updater\UpdateManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

/**
 * Every part of the core that stores data works on the migrated tables of each available database.
 */
final class CoreStorageTest extends TestCase
{
    use TestDatabases;

    private ?Atom $previousApp = null;

    /** @var array<string, mixed> */
    private array $previousServer = [];

    protected function setUp(): void
    {
        $this->previousApp = Atom::$app ?? null;
        $this->previousServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        Atom::$app = $this->previousApp ?? new \ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $_SERVER = $this->previousServer;
        Request::setTrustedProxies([]);
    }

    #[DataProvider('databases')]
    public function testCronStoreKeepsTasksAndGivesTheLockToOneWorker(string $driver): void
    {
        $db = self::openDatabase($driver);
        $store = new DatabaseCronStore($db, 'jobs', $db->tablePrefix . 'cron_');

        $store->upsertTask(new CronTaskRecord('report', 'App\\Report::run', 60, ['a' => 'zażółć'], lastStatus: 'pending'));
        $store->upsertTask(new CronTaskRecord('report', 'App\\Report::run', 90, ['a' => 'zażółć'], enabled: false));
        $store->setLastSchedulerTick(1_800_000_000);

        $tasks = \iterator_to_array($store->listTasks(), false);
        self::assertCount(1, $tasks);
        self::assertSame(['a' => 'zażółć'], $tasks[0]->payload);
        self::assertSame([90, false], [$tasks[0]->intervalSeconds, $tasks[0]->enabled]);
        self::assertSame(1_800_000_000, $store->getLastSchedulerTick());

        self::assertTrue($store->acquireLock('report', 'worker-1', 1000, 30));
        self::assertTrue($store->acquireLock('report', 'worker-1', 1000, 30), 'The owner may ask again');
        self::assertFalse($store->acquireLock('report', 'worker-2', 1010, 30));
        self::assertTrue($store->acquireLock('report', 'worker-2', 1030, 30), 'The lock expired');
        $store->releaseLock('report', 'worker-1');
        self::assertFalse($store->acquireLock('report', 'worker-3', 1031, 30), 'Only the owner releases the lock');
        $store->releaseLock('report', 'worker-2');
        self::assertTrue($store->acquireLock('report', 'worker-3', 1031, 30));

        $store->markExecuted('report', 2000, 2090, 15, false, \str_repeat('ż', 600));
        $store->markExecuted('report', 2090, 2180, 15, true);
        $task = $store->getTask('report');
        self::assertNotNull($task);
        self::assertSame([2, 'ok', null, 2180], [$task->runCount, $task->lastStatus, $task->lastError, $task->nextDueAt]);

        self::assertTrue($store->deleteTask('report'));
        self::assertFalse($store->deleteTask('report'));
        self::assertNull($store->getTask('report'));
    }

    #[DataProvider('databases')]
    public function testQueueCreatesItsTableAndKeepsMessages(string $driver): void
    {
        $db = self::openDatabase($driver);
        $queue = new DoctrineDriver($db, 'messages');
        self::assertTrue($queue->isOnline());
        self::assertSame([], $queue->listKeys());

        $second = $queue->saveMessage(['class' => 'App\\B', 'body' => ['text' => "ł'\\"], 'created_at' => 2]);
        $first = $queue->saveMessage(['id' => 'first', 'class' => 'App\\A', 'created_at' => 1, 'meta' => ['x' => 1]]);
        self::assertSame(['first', $second], $queue->listKeys());

        $queue->saveMessage(['id' => $first, 'class' => 'App\\A', 'body' => ['n' => 2], 'attempts' => 3, 'created_at' => 9]);
        $message = $queue->getMessage($first);
        self::assertNotNull($message);
        self::assertSame([['n' => 2], 3, 1, ['x' => 1]], [$message['body'], $message['attempts'], $message['created_at'], $message['meta']]);
        self::assertSame(['text' => "ł'\\"], $queue->getMessage($second)['body'] ?? null);

        $queue->remove($first);
        self::assertNull($queue->getMessage($first));
    }

    public function testQueueManagerTakesTheConnectionOfTheApplication(): void
    {
        $manager = new QueueManager(['drivers' => ['db' => [
            'dsn' => 'doctrine://default',
            'options' => ['pdo' => self::openDatabase('sqlite'), 'table' => 'from_manager'],
        ]]]);

        self::assertInstanceOf(DoctrineDriver::class, $manager->getDriver('db'));
        self::assertTrue($manager->getDriver('db')->isOnline());
    }

    #[DataProvider('databases')]
    public function testConnectionBehindATrustedProxyIsSavedWithTheAddressOfTheVisitor(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        Request::setTrustedProxies(['10.0.0.1']);
        $_SERVER = [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '2001:db8::7',
            'HTTP_USER_AGENT' => "Agent 'x'; --",
            'GEOIP_CITY' => 'Łódź',
            'GEOIP_COUNTRY_CODE' => 'PL',
            'GEOIP_LATITUDE' => '51.77',
            'GEOIP_LONGITUDE' => '19.46',
            'UNIQUE_ID' => 'visit-1',
        ];
        new ConnectionSaving($db, new DateTime(), 1);

        $id = ConnectionSaving::add(['name' => 'Firefox'], [], ['isBot' => false]);
        $row = $db->fetchRow('connections', ['id' => $id]);

        self::assertNotNull($row);
        self::assertSame(\inet_pton('2001:db8::7'), $row['ip']);
        self::assertSame(['Łódź', "Agent 'x'; --", 'visit-1'], [$row['city'], $row['user_agent'], $row['unique_id']]);
        self::assertEquals(new Point(51.77, 19.46), Point::fromDatabase($row['coordinates']));
        self::assertSame('Firefox', \json_decode((string) $row['raw_details'], true)['browser']['name']);
    }

    #[DataProvider('databases')]
    public function testEventIsSavedWithItsValues(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $connectionId = (int) $db->insertRow('connections', [
            'ip' => '127.0.0.1', 'isp' => '', 'lang' => 'pl', 'city' => '', 'country' => '', 'user_agent' => '',
            'coordinates' => new Point(0.0, 0.0), 'region' => 0, 'unique_id' => 'event', 'server_id' => 1,
        ], ['ip' => 'binary']);
        $log = new LogEvent($db, $this->createStub(T4LOG::class), new DateTime(), null, false, 7, $connectionId, 1);

        $id = $log->add('user', 28, 34, 40, 'Zmiana hasła', 'admin', 5, ['a' => 1], null, ['ip' => 'x']);
        $row = $db->fetchRow('system_events', ['id' => $id]);

        self::assertNotNull($row);
        self::assertSame(['user', 'Zmiana hasła', 'admin'], [$row['entity_type'], $row['description'], $row['actor_name']]);
        self::assertSame([5, 7, $connectionId], [(int) $row['entity_id'], (int) $row['actor_id'], (int) $row['ip_address_id']]);
        self::assertSame(['a' => 1], \json_decode((string) $row['new_values'], true));
        self::assertNull($row['old_values']);
    }

    #[DataProvider('databases')]
    public function testServerDataIsFoundByAddressAndUpdated(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $servers = new ServerDataVariable($db, $this->createStub(CacheInterface::class), new DateTime());

        self::assertFalse($servers->exists('192.0.2.9'));
        self::assertSame([], $servers->get('192.0.2.9'));

        $own = $db->fetchRow('servers', ['id' => 1]);
        self::assertNotNull($own);
        $address = $servers->binaryToIp((string) $own['ip_address']);
        self::assertTrue($servers->exists($address));

        $updated = $servers->set($address, ['hostname' => 'node-ż', 'cpu_load' => 1.25]);
        self::assertSame('node-ż', $updated['hostname']);
        self::assertSame($address, $updated['ip']);
        self::assertTrue($servers->touchLastActiveAt($address));
    }

    #[DataProvider('databases')]
    public function testDictionaryReadsAllActiveValues(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $dictionary = new SafetyDataStructureVariable($db);
        $dictionary->refresh();

        try {
            self::assertSame(
                $db->countRows('allowed_values', ['is_active' => 1, 'table_name' => 'connections_banned']),
                $dictionary->count('connections_banned'),
            );
            self::assertTrue($dictionary->exists('connections_banned', ['value_key' => 'fingerprint']));
            self::assertFalse($dictionary->exists('connections_banned', ['value_key' => 'missing']));
        } finally {
            $dictionary->clearCache();
        }
    }

    #[DataProvider('databases')]
    public function testCoreBanBlocksTheAddressAndTheBrowserUntilItEnds(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $agent = 'BadBot/1.0';
        $ban = static fn(int $type, string $value, ?string $until): int|string => $db->insertRow('connections_banned', [
            'entity_type_id' => $type, 'entity_value' => $value, 'source' => 'test', 'server_id' => 1, 'expires_at' => $until,
        ]);
        $ban(1, '203.0.113.5', null);
        $ban(1, '203.0.113.6', '2001-01-01 00:00:00');
        $ban(1, '203.0.113.7', '2101-01-01 00:00:00');
        $ban(5, \hash('sha256', \strtolower($agent)), null);
        // The same text banned as another kind of value must not block an address.
        $ban(3, '203.0.113.8', null);

        $reason = function (string $ip, string $userAgent = 'Mozilla/5.0') use ($db): ?string {
            $guard = new AccessGuard(
                ['on' => true, 'enforceInCli' => true, 'checkDatabaseBans' => true],
                memoryCache: new MemoryCacheManager(),
                db: $db,
            );
            $verdict = $guard->inspect(Request::fromRequest(
                'GET',
                '/',
                headers: ['User-Agent' => $userAgent],
                serverParams: ['REMOTE_ADDR' => $ip],
            ));

            return $verdict->blocked ? $verdict->reason : null;
        };

        self::assertSame('connections_banned', $reason('203.0.113.5'));
        self::assertNull($reason('203.0.113.6'));
        self::assertSame('connections_banned', $reason('203.0.113.7'));
        self::assertNull($reason('203.0.113.8'));
        self::assertSame('connections_banned', $reason('203.0.113.9', $agent));
        self::assertNull($reason('203.0.113.9'));
    }

    #[DataProvider('databases')]
    public function testUpdateCheckpointsAreKeptInTheDatabase(string $driver): void
    {
        $db = self::openDatabase($driver);
        $root = \dirname(__DIR__, 3) . '/runtime/temp/no_such_project_' . \bin2hex(\random_bytes(4));
        $manager = new UpdateManager($root, ['on' => true], $db->getPdo(), $db->tablePrefix);
        $save = new \ReflectionMethod($manager, 'persistCheckpointToDatabase');

        foreach ([UpdateCheckpoint::STATUS_PENDING, UpdateCheckpoint::STATUS_FAILED] as $status) {
            $save->invoke($manager, new UpdateCheckpoint(
                updateId: 'upd-1',
                fromVersion: '3.0.0',
                toVersion: '4.0.0',
                status: $status,
                createdAtUtc: '2026-12-24T10:00:00Z',
                updatedAtUtc: '2026-12-24T10:00:00Z',
            ));
        }

        $checkpoints = $manager->listCheckpoints();
        self::assertCount(1, $checkpoints);
        self::assertSame(['upd-1', UpdateCheckpoint::STATUS_FAILED], [$checkpoints[0]->updateId, $checkpoints[0]->status]);
        self::assertSame(1, $db->countRows('updater_checkpoints'));
    }

    #[DataProvider('databases')]
    public function testUserModelIsSavedFoundAndChanged(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $app = new \ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->db = $db;
        $app->datetime = new DateTime();
        Atom::$app = $app;

        $user = new User();
        $user->username = 'zażółć_user';
        $user->email = 'someone@example.com';
        $user->firstName = "O'Neil";
        $user->lastName = 'Żak';
        $user->password = 'correct horse';
        self::assertTrue($user->save());

        $found = User::findOne(['username' => 'zażółć_user']);
        self::assertInstanceOf(User::class, $found);
        self::assertSame(["O'Neil", 'Żak', 'pl'], [$found->firstName, $found->lastName, $found->language]);
        self::assertTrue(\password_verify('correct horse', $found->password));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $found->userUuid);

        self::assertTrue(User::exists(['firstName' => "O'Neil"]));
        self::assertSame(1, User::updateWhere(['firstName' => 'Jan'], ['id' => $found->id]));
        $all = User::findAll(['id' => $found->id]);
        self::assertSame(['Jan', $found->userUuid], [$all[0]->firstName, $all[0]->userUuid]);

        // The registration form must see that this name is taken.
        $again = new User();
        $again->username = 'zażółć_user';
        self::assertFalse($again->validate());
        self::assertArrayHasKey('username', $again->errors);

        self::assertSame(1, User::deleteWhere(['id' => $found->id]));
        self::assertFalse(User::findOne(['id' => $found->id]));
    }
}
