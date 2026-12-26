<?php

declare(strict_types=1);

namespace Tests\Atom\Database;

use App\Models\User;
use Atom\AllowedValue\AllowedValues;
use Atom\Atom;
use Atom\Cache\MemoryCacheManager;
use Atom\Component\Task\Driver\DoctrineDriver;
use Atom\Component\Task\QueueManager;
use Atom\Cron\CronTaskRecord;
use Atom\Cron\Store\DatabaseCronStore;
use Atom\DataBase\Database;
use Atom\DataBase\DbModel;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\TableDefinition;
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
        // An application left by another test class may work without a database.
        Atom::$app = new \ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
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

    #[DataProvider('databases')]
    public function testOneMessageIsGivenToOneWorker(string $driver): void
    {
        $db = self::openDatabase($driver);
        $first = new DoctrineDriver($db, 'reserved');
        $second = new DoctrineDriver($db, 'reserved');
        $id = $first->saveMessage(['class' => 'App\\A', 'body' => ['n' => 1], 'available_at' => 5]);

        $message = $first->reserve($id, 60_000);
        self::assertNotNull($message);
        self::assertNull($second->reserve($id, 60_000));

        $first->release([...$message, 'attempts' => 1, 'available_at' => 7]);
        self::assertSame(1, $second->reserve($id, 1)['attempts'] ?? null);
        \usleep(5_000);
        self::assertNotNull($first->reserve($id, 60_000), 'A message of a stopped worker comes back');

        $first->remove($id);
        self::assertNull($second->reserve($id, 60_000));
    }

    #[DataProvider('databases')]
    public function testMisspelledRolesOfOlderInstallationsAreCorrected(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $role = ['table_name' => 'users', 'column_name' => 'role_id'];
        $db->updateRows('allowed_values', ['value_key' => 'ovner', 'value_label' => 'ovner'], [...$role, 'value_key' => 'owner']);
        $db->updateRows('allowed_values', ['value_key' => 'datap_rotection_officer'], [...$role, 'value_key' => 'data_protection_officer']);

        $migration = require \dirname(__DIR__, 3) . '/Atom/DataBase/migrations/at0017_fix_role_names.schema.php';
        $migration->up(SchemaBuilder::forDatabase($db));
        $migration->up(SchemaBuilder::forDatabase($db));

        self::assertSame('owner', $db->fetchRow('allowed_values', [...$role, 'value_key' => 'owner'])['value_label'] ?? null);
        self::assertSame(
            'Data Protection Officer',
            $db->fetchRow('allowed_values', [...$role, 'value_key' => 'data_protection_officer'])['value_label'] ?? null,
        );
        self::assertFalse($db->exists('allowed_values', [...$role, 'value_key' => 'ovner']));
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
    public function testNetworksBannedInTheDatabaseAndWithdrawnBans(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $db->insertRow('connections_banned', [
            'entity_type_id' => 4, 'entity_value' => '198.18.0.0/16', 'source' => 'test', 'server_id' => 1,
        ]);
        $rule = static fn(string $type, string $value, string $action): int|string => $db->insertRow('access_guard_rules', [
            'rule_type' => $type, 'rule_value' => $value, 'action' => $action, 'reason' => 'test', 'is_active' => 1,
            'created_at' => '2026-12-26 00:00:00',
        ]);
        $rule('cidr', '2001:db8:5::/48', 'block');
        $rule('cidr', '198.18.7.0/24', 'allow');

        $guard = new AccessGuard(
            ['on' => true, 'enforceInCli' => true, 'checkDatabaseBans' => true],
            memoryCache: new MemoryCacheManager(),
            db: $db,
        );
        $reason = static fn(string $ip): string => $guard->inspect(Request::fromRequest(
            'GET',
            '/',
            headers: ['User-Agent' => 'Mozilla/5.0'],
            serverParams: ['REMOTE_ADDR' => $ip],
        ))->reason;
        $allowed = $reason('192.0.2.77');

        self::assertSame('db_cidr', $reason('198.18.3.4'));
        self::assertSame('db_cidr', $reason('2001:db8:5::9'));
        self::assertSame($allowed, $reason('198.18.7.4'));

        $guard->banIp('192.0.2.77', persistToDb: true);
        self::assertSame('blocked_ip', $reason('192.0.2.77'));
        self::assertSame(1, $db->countRows('access_guard_rules', ['rule_value' => '192.0.2.77', 'is_active' => 1]));
        $guard->unbanIp('192.0.2.77');
        self::assertSame($allowed, $reason('192.0.2.77'));

        $guard->banIp('203.0.112.0/24', persistToDb: true);
        self::assertSame('blocked_ip', $reason('203.0.112.4'));
        $guard->unbanIp('203.0.112.0/24');
        self::assertSame($allowed, $reason('203.0.112.4'));
    }

    #[DataProvider('databases')]
    public function testOneUserMayOwnManyServersAndGiveManyBans(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $ban = static fn(string $ip): int|string => $db->insertRow('connections_banned', [
            'entity_type_id' => 1, 'entity_value' => $ip, 'source' => 'test', 'server_id' => 1, 'user_id' => 1,
        ]);
        $ban('203.0.113.201');
        $ban('203.0.113.202');
        self::assertSame(2, $db->countRows('connections_banned', ['user_id' => 1]));

        // The first server of an older installation had ids of other things.
        $wrong = [
            'location_id' => 13, 'provider_id' => 120, 'environment_id' => 0, 'main_service_type_id' => 120,
            'server_role_id' => 0, 'type_id' => 1,
        ];
        $db->updateRows('servers', $wrong, ['id' => 1]);
        $migration = require \dirname(__DIR__, 3) . '/Atom/DataBase/migrations/at0018_servers_and_bans_of_one_user.schema.php';
        $migration->up(SchemaBuilder::forDatabase($db));
        $migration->up(SchemaBuilder::forDatabase($db));

        $server = $db->fetchRow('servers', ['id' => 1]) ?? [];
        self::assertSame([0, 123, 16, 114, 19, 94], \array_map(static fn(string $name): int => (int) $server[$name], \array_keys($wrong)));
    }

    #[DataProvider('databases')]
    public function testNewModelKnowsItsNumberAndSortsByTheNameOfTheProperty(string $driver): void
    {
        $db = self::openDatabase($driver);
        SchemaBuilder::forDatabase($db)->createTable('notes', static function (TableDefinition $table): void {
            $table->id();
            $table->string('note_title', 50);
        });
        $app = new \ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->db = $db;
        $app->datetime = new DateTime();
        Atom::$app = $app;

        foreach (['b', 'c', 'a'] as $title) {
            $note = new StoredNote();
            $note->noteTitle = $title;
            self::assertTrue($note->save());
            self::assertSame($title, $db->fetchRow('notes', ['id' => $note->id])['note_title'] ?? null);
        }

        self::assertSame(['a', 'b', 'c'], \array_column(StoredNote::findAll(orderBy: 'noteTitle'), 'noteTitle'));

        $statement = StoredNote::prepare('SELECT COUNT(*) FROM {{prefix}}notes');
        $statement->execute();
        self::assertSame(3, (int) $statement->fetchColumn());
    }

    #[DataProvider('databases')]
    public function testUserModelIsSavedFoundAndChanged(string $driver): void
    {
        $db = self::migratedDatabase($driver);
        $app = new \ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->db = $db;
        $app->datetime = new DateTime();
        $app->allowedValues = new AllowedValues(new SafetyDataStructureVariable($db));
        Atom::$app = $app;

        $user = new User();
        $user->username = 'zażółć_user';
        $user->email = 'someone@example.com';
        $user->firstName = "O'Neil";
        $user->lastName = 'Żak';
        $user->password = 'correct horse';
        self::assertTrue($user->save());
        self::assertGreaterThan(0, $user->id);

        $found = User::findOne(['username' => 'zażółć_user']);
        self::assertInstanceOf(User::class, $found);
        self::assertSame(["O'Neil", 'Żak', 'pl'], [$found->firstName, $found->lastName, $found->language]);
        self::assertTrue(\password_verify('correct horse', $found->password));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $found->userUuid);

        self::assertTrue(User::exists(['firstName' => "O'Neil"]));
        self::assertSame(1, User::updateWhere(['firstName' => 'Jan'], ['id' => $found->id]));
        $all = User::findAll(['id' => $found->id]);
        self::assertSame(['Jan', $found->userUuid], [$all[0]->firstName, $all[0]->userUuid]);

        $all[0]->firstName = "D'Arc";
        $all[0]->lastName = 'Not saved';
        self::assertSame(1, $all[0]->saveChanges('firstName'));
        $changed = User::findOne(['id' => $found->id]);
        self::assertInstanceOf(User::class, $changed);
        self::assertSame(["D'Arc", 'Żak'], [$changed->firstName, $changed->lastName]);
        $changed->lastName = 'Łuk';
        self::assertSame(1, $changed->saveChanges());
        $changed = User::findOne(['id' => $found->id]);
        self::assertInstanceOf(User::class, $changed);
        self::assertSame(["D'Arc", 'Łuk', $found->userUuid], [$changed->firstName, $changed->lastName, $changed->userUuid]);
        self::assertTrue(\password_verify('correct horse', $changed->password), 'The password is not hashed again');

        // The registration form must see that this name is taken.
        $again = new User();
        $again->username = 'zażółć_user';
        self::assertFalse($again->validate());
        self::assertArrayHasKey('username', $again->errors);

        self::assertSame(1, User::deleteWhere(['id' => $found->id]));
        self::assertFalse(User::findOne(['id' => $found->id]));
    }
}

final class StoredNote extends DbModel
{
    public ?int $id = null;
    public string $noteTitle = '';

    public static function tableName(): string
    {
        return 'notes';
    }

    public static function attributes(): array
    {
        return ['id', 'noteTitle'];
    }

    public function rules(): array
    {
        return [];
    }
}
