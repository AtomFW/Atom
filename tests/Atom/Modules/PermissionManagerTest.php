<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\AllowedValue\AllowedValues;
use Atom\Atom;
use Atom\Atpi\Atpi;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\T4LOG;
use Atom\Modules\PermissionManager\AccessStore;
use Atom\Modules\PermissionManager\ActorRights;
use Atom\Modules\PermissionManager\DatabasePermissionSource;
use Atom\Modules\PermissionManager\PermissionActor;
use Atom\Modules\PermissionManager\PermissionAdmin;
use Atom\Modules\PermissionManager\PermissionChangeException;
use Atom\Modules\PermissionManager\PermissionManager;
use Atom\Modules\PermissionManager\PermissionParts;
use Atom\Permission\ConfigPermissionSource;
use Atom\Permission\Permissions;
use Atom\Permission\RoleBook;
use Atom\Router;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Terminal\Terminal;
use Atom\User\UserModel;
use Atom\Uuid\Uuid;
use Closure;
use InvalidArgumentException;
use LogicException;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\CompleteApplication;

/**
 * Permissions kept in the database: what they give, who may change them, the API and the commands.
 */
final class PermissionManagerTest extends TestCase
{
    use TestDatabases;

    private const array ROLES = ['admin' => 48, 'moderator' => 49, 'super_admin' => 50, 'support' => 51, 'editor' => 53, 'user' => 111];

    private const array CONFIG = [
        'roles' => [
            'guest' => ['allow' => ['articles.view']],
            'user' => ['inherits' => ['guest'], 'allow' => ['comments.add']],
            'editor' => ['allow' => ['articles.*'], 'deny' => ['articles.delete']],
            'moderator' => ['allow' => ['posts.hide']],
            'admin' => ['allow' => ['permissions.*', 'articles.*', 'comments.*', 'posts.*'], 'deny' => ['posts.purge']],
            'local_admin' => ['allow' => ['permissions.users', 'permissions.view', 'posts.*']],
        ],
    ];

    private Database $database;
    private ?Atom $previousApp = null;

    /** @var array<string, mixed> */
    private array $previousConfig = [];
    private string $logDirectory = '';

    protected function setUp(): void
    {
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;
        $this->previousConfig = (array) new ReflectionProperty(Config::class, 'from')->getValue();
        // Another test may have left an application without a database.
        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        Atom::$app = $app;
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Config::class, 'from')->setValue(null, $this->previousConfig);
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
        if ($this->logDirectory !== '') {
            \array_map(\unlink(...), \glob($this->logDirectory . '/{,dev/}*.*', \GLOB_BRACE) ?: []);
            foreach ([$this->logDirectory . '/dev', $this->logDirectory] as $directory) {
                if (\is_dir($directory)) {
                    \rmdir($directory);
                }
            }
        }
    }

    #[DataProvider('databases')]
    public function testChangesTakeEffectAndAreRecorded(string $driver): void
    {
        $this->open($driver);
        $boss = $this->person('super_admin');
        $anna = $this->person('user');
        $admin = $this->admin($boss);

        $admin->createRole('writers', 'Pisarze', 'Dział tekstów', ['user']);
        $admin->allowRole('writers', 'articles.*');
        $admin->denyRole('writers', 'articles.delete');
        $admin->assignRole($anna, 'writers', note: 'Zastępstwo');
        self::assertTrue($this->may($anna, 'articles.edit'));
        self::assertFalse($this->may($anna, 'articles.delete'));

        $admin->assignRole($anna, 'moderator', 'forum:3', \time() + 3600);
        self::assertTrue($this->may($anna, 'posts.hide', 'forum:3'));
        self::assertFalse($this->may($anna, 'posts.hide'));
        self::assertFalse($this->may($anna, 'posts.hide', 'forum:4'));

        $admin->deny($anna, 'comments.add');
        self::assertFalse($this->may($anna, 'comments.add', 'forum:3'));
        $admin->allow($anna, 'comments.add');
        self::assertTrue($this->may($anna, 'comments.add'), 'The new rule replaces the old one.');
        $admin->clear($anna, 'comments.add');
        self::assertTrue($this->may($anna, 'comments.add'), 'The role still gives it.');

        $access = $admin->accessOf($anna, 'forum:3');
        self::assertSame('user', $access['main_role']);
        self::assertSame(['writers', 'moderator'], \array_column($access['given_roles'], 'role'));
        self::assertSame('Zastępstwo', $access['given_roles'][0]['note']);
        self::assertSame(['is_allowed' => false, 'reason' => 'articles.delete is refused by role writers'], $admin->explain($anna, 'articles.delete'));

        $admin->clearRole('writers', 'articles.delete');
        self::assertTrue($this->may($anna, 'articles.delete'));
        $admin->updateRole('writers', label: 'Autorzy');
        $writers = \array_find($admin->roles(), static fn(array $role): bool => $role['name'] === 'writers');
        self::assertSame(['Autorzy', 'Dział tekstów', ['user'], true], [$writers['label'], $writers['description'], $writers['inherits'], $writers['can_be_deleted']]);

        $admin->removeRole($anna, 'moderator', 'forum:3');
        self::assertFalse($this->may($anna, 'posts.hide', 'forum:3'));
        $admin->setMainRole($anna, 'editor');
        self::assertSame('editor', $admin->accessOf($anna)['main_role']);

        $admin->deleteRole('writers');
        self::assertSame([], $admin->accessOf($anna)['given_roles']);

        $history = $admin->history($anna);
        self::assertSame('role.main', $history[0]['action']);
        self::assertSame($boss, $history[0]['actor_id']);
        self::assertSame("person {$boss}", $history[0]['actor_name'], 'A person without a name is still recognizable.');
        self::assertSame(['old' => 'user'], $history[0]['details']);
        self::assertSame('role.delete', $admin->history(role: 'writers')[0]['action']);
        self::assertCount(2, $admin->history(limit: 2));
    }

    #[DataProvider('databases')]
    public function testEndedAndOrphanedRowsGiveNothingAndAreRemoved(string $driver): void
    {
        $this->open($driver);
        $anna = $this->person('user');
        $admin = $this->admin(null);
        $admin->assignRole($anna, 'moderator', until: \time() + 3600);
        $admin->allow($anna, 'x.y');
        self::assertTrue($this->may($anna, 'posts.hide'));
        $this->database->updateRows('permission_user_roles', ['expires_at' => \time()], ['user_id' => $anna]);
        self::assertFalse($this->may($anna, 'posts.hide'));

        $gone = $this->person('user');
        $admin->allow($gone, 'x.y');
        $this->database->deleteRows('users', ['id' => $gone]);
        self::assertSame(2, $admin->removeUnused());
        self::assertTrue($this->may($anna, 'x.y'));
    }

    /**
     * Ways to get more than one has. Each must be refused and change nothing.
     *
     * @return iterable<string, array{0: Closure(PermissionAdmin, array<string, int>): mixed, 1?: int}>
     */
    public static function attacks(): iterable
    {
        yield 'role without limits for another person' => [static fn($admin, $people) => $admin->assignRole($people['anna'], 'super_admin')];
        yield 'main role without limits' => [static fn($admin, $people) => $admin->setMainRole($people['anna'], 'super_admin')];
        yield 'own role' => [static fn($admin, $people) => $admin->assignRole($people['me'], 'editor')];
        yield 'own main role' => [static fn($admin, $people) => $admin->setMainRole($people['me'], 'user')];
        yield 'own permission' => [static fn($admin, $people) => $admin->allow($people['me'], 'articles.view')];
        yield 'permission the admin does not have' => [static fn($admin, $people) => $admin->allow($people['anna'], 'billing.pay')];
        yield 'everything' => [static fn($admin, $people) => $admin->allow($people['anna'], '*')];
        yield 'group with a part refused to the admin' => [static fn($admin, $people) => $admin->allow($people['anna'], 'posts.*')];
        yield 'permission refused to the admin' => [static fn($admin, $people) => $admin->allow($people['anna'], 'posts.purge', 'forum:3')];
        yield 'taking rights from a stronger person' => [static fn($admin, $people) => $admin->deny($people['boss'], 'articles.view')];
        yield 'degrading a stronger person' => [static fn($admin, $people) => $admin->setMainRole($people['boss'], 'user')];
        yield 'giving back what somebody stronger refused' => [static fn($admin, $people) => $admin->clear($people['refused'], 'billing.pay')];
        yield 'giving it back only in one place' => [static fn($admin, $people) => $admin->removeRole($people['mixed'], 'no_billing')];
        yield 'rule for the own role' => [static fn($admin, $people) => $admin->allowRole('admin', 'articles.view')];
        yield 'rule for a role the own one inherits' => [static fn($admin, $people) => $admin->allowRole('guest', 'articles.edit')];
        yield 'permission through a role' => [static fn($admin, $people) => $admin->allowRole('editor', 'billing.pay')];
        yield 'everything through a role' => [static fn($admin, $people) => $admin->allowRole('moderator', '*')];
        yield 'role without limits by inheritance' => [static fn($admin, $people) => $admin->createRole('mine', inherits: ['super_admin'])];
        yield 'stronger role by inheritance' => [static fn($admin, $people) => $admin->createRole('mine', inherits: ['cashier'])];
        yield 'removing a refusal from a role' => [static fn($admin, $people) => $admin->clearRole('no_billing', 'billing.pay')];
        yield 'deleting a role that refuses' => [static fn($admin, $people) => $admin->deleteRole('no_billing')];
        yield 'changing a role without limits' => [static fn($admin, $people) => $admin->denyRole('super_admin', 'articles.view'), 422];
        yield 'changing a stronger role' => [static fn($admin, $people) => $admin->denyRole('cashier', 'billing.pay')];
        yield 'deleting a stronger role' => [static fn($admin, $people) => $admin->deleteRole('cashier')];
        yield 'assigning a stronger role' => [static fn($admin, $people) => $admin->assignRole($people['anna'], 'cashier')];
        yield 'a role about which nothing is known' => [static fn($admin, $people) => $admin->setMainRole($people['anna'], 'support')];
        yield 'inheriting such a role' => [static fn($admin, $people) => $admin->createRole('mine', inherits: ['support'])];
        yield 'number of nobody' => [static fn($admin, $people) => $admin->allow(999_999, 'articles.view'), 404];
        yield 'number zero' => [static fn($admin, $people) => $admin->allow(0, 'articles.view'), 404];
    }

    /**
     * @param Closure(PermissionAdmin, array<string, int>): mixed $attack
     */
    #[DataProvider('attacks')]
    public function testNobodyCanGiveMoreThanTheyHave(Closure $attack, int ...$expected): void
    {
        $this->open('sqlite');
        $code = $this->admin(null);
        $people = [
            'me' => $this->person('admin'),
            'boss' => $this->person('super_admin'),
            'anna' => $this->person('user'),
            'refused' => $this->person('user'),
            'mixed' => $this->person('user'),
        ];
        $code->createRole('cashier');
        $code->allowRole('cashier', 'billing.pay');
        $code->createRole('no_billing');
        $code->denyRole('no_billing', 'billing.pay');
        $code->allow($people['refused'], 'billing.*');
        $code->deny($people['refused'], 'billing.pay');
        $code->allow($people['mixed'], 'billing.pay', 'shop:1');
        $code->assignRole($people['mixed'], 'no_billing');
        $before = $this->content();

        try {
            $attack($this->admin($people['me']), $people);
            self::fail('The change should be refused.');
        } catch (PermissionChangeException $e) {
            self::assertSame(\array_last($expected) ?? 403, $e->getCode(), $e->getMessage());
        }
        self::assertSame($before, $this->content());
    }

    public function testAdminCanDoOrdinaryWork(): void
    {
        $this->open('sqlite');
        $me = $this->person('admin');
        $anna = $this->person('user');
        $admin = $this->admin($me);

        $admin->setMainRole($anna, 'editor');
        $admin->allow($anna, 'posts.hide');
        $admin->deny($anna, 'billing.*');
        $admin->createRole('helpers', inherits: ['moderator']);
        $admin->allowRole('helpers', 'comments.edit');
        $admin->assignRole($anna, 'helpers', 'forum:3');
        $admin->denyRole('moderator', 'articles.edit');
        self::assertTrue($this->may($anna, 'comments.edit', 'forum:3'));
        self::assertFalse($this->may($anna, 'articles.edit', 'forum:3'));
        self::assertTrue($this->may($anna, 'articles.edit'));
        $admin->setMainRole($anna, 'user');
        $admin->deleteRole('helpers');
        self::assertFalse($this->may($anna, 'comments.edit', 'forum:3'));
    }

    public function testAdminOfOnePlaceWorksOnlyThere(): void
    {
        $this->open('sqlite');
        $local = $this->person('user');
        $anna = $this->person('user');
        $this->admin(null)->assignRole($local, 'local_admin', 'forum:3');
        $admin = $this->admin($local);

        $admin->assignRole($anna, 'moderator', 'forum:3');
        self::assertTrue($this->may($anna, 'posts.hide', 'forum:3'));
        foreach (['', 'forum:4', 'forum:33'] as $place) {
            $this->assertRefused(static fn() => $admin->assignRole($anna, 'moderator', $place));
            $this->assertRefused(static fn() => $admin->accessOf($anna, $place));
        }
        $this->assertRefused(static fn() => $admin->allow($anna, 'articles.edit', 'forum:3'));
        $this->assertRefused(static fn() => $admin->setMainRole($anna, 'user'));
        $this->assertRefused(static fn() => $admin->createRole('mine'));
        $this->assertRefused(static fn() => $admin->history());
    }

    public function testNobodyGivesAccessForLongerThanTheyHaveIt(): void
    {
        $this->open('sqlite');
        $temporary = $this->person('user');
        $anna = $this->person('user');
        $end = \time() + 1000;
        $this->admin(null)->assignRole($temporary, 'admin', until: $end);
        $admin = $this->admin($temporary);

        $this->assertRefused(static fn() => $admin->allow($anna, 'posts.hide'));
        $this->assertRefused(static fn() => $admin->allow($anna, 'posts.hide', until: $end + 1));
        $this->assertRefused(static fn() => $admin->allowRole('moderator', 'articles.edit'));
        $admin->allow($anna, 'posts.hide', until: $end);
        self::assertTrue($this->may($anna, 'posts.hide'));
    }

    public function testRefusalOfTheAdminInOnePlaceLimitsWhatTheyGiveEverywhere(): void
    {
        $this->open('sqlite');
        $me = $this->person('admin');
        $anna = $this->person('user');
        $this->admin(null)->deny($me, 'posts.hide', 'forum:9');
        $admin = $this->admin($me);

        $this->assertRefused(static fn() => $admin->allow($anna, 'posts.hide'));
        $this->assertRefused(static fn() => $admin->allowRole('editor', 'posts.hide'));
        $admin->allow($anna, 'posts.hide', 'forum:8');
        self::assertTrue($this->may($anna, 'posts.hide', 'forum:8'));
    }

    public function testRightsTakenFromTheAdminStopTheirNextChange(): void
    {
        $this->open('sqlite');
        $me = $this->person('admin');
        $anna = $this->person('user');
        $admin = $this->admin($me);
        $admin->allow($anna, 'posts.hide');
        $this->admin(null)->setMainRole($me, 'user');
        $this->assertRefused(static fn() => $admin->allow($anna, 'posts.edit'));
        $this->database->deleteRows('users', ['id' => $me]);
        $this->assertRefused(static fn() => $admin->allow($anna, 'posts.edit'));
    }

    /**
     * @return iterable<string, array{Closure(PermissionAdmin, int): mixed, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'unknown role' => [static fn($admin, $user) => $admin->assignRole($user, 'nobody'), 'does not exist'];
        yield 'wrong permission' => [static fn($admin, $user) => $admin->allow($user, 'Articles Edit'), 'not a name of a permission'];
        yield 'wrong place' => [static fn($admin, $user) => $admin->allow($user, 'a.b', 'forum 3'), 'is not a place'];
        yield 'end in the past' => [static fn($admin, $user) => $admin->allow($user, 'a.b', until: \time() - 5), 'in the future'];
        yield 'new line in a note' => [static fn($admin, $user) => $admin->allow($user, 'a.b', note: "a\nb"), 'without new lines'];
        yield 'long note' => [static fn($admin, $user) => $admin->allow($user, 'a.b', note: \str_repeat('ż', 256)), '255'];
        yield 'role that exists in the configuration' => [static fn($admin) => $admin->createRole('editor'), 'already exists'];
        yield 'role that exists in the dictionary' => [static fn($admin) => $admin->createRole('support'), 'already exists'];
        yield 'role twice' => [static function ($admin): void {
            $admin->createRole('new');
            $admin->createRole('new');
        }, 'already exists'];
        yield 'deleting a role from the configuration' => [static fn($admin) => $admin->deleteRole('editor'), 'config/permission.php'];
        yield 'circle' => [static function ($admin): void {
            $admin->createRole('one');
            $admin->createRole('two', inherits: ['one']);
            $admin->updateRole('one', inherits: ['two']);
        }, 'circle'];
        yield 'deleting an inherited role' => [static function ($admin): void {
            $admin->createRole('one');
            $admin->createRole('two', inherits: ['one']);
            $admin->deleteRole('one');
        }, 'inherit'];
        yield 'nothing to clear' => [static fn($admin, $user) => $admin->clear($user, 'a.b'), 'no such own permission'];
        yield 'switched off role' => [static function ($admin, $user): void {
            $admin->createRole('new');
            $admin->switchOffRole('new');
            $admin->setMainRole($user, 'new');
        }, 'switched off'];
        yield 'switching off twice' => [static function ($admin): void {
            $admin->switchOffRole('editor');
            $admin->switchOffRole('editor');
        }, 'already switched off'];
        yield 'switching off the role of everybody' => [static fn($admin) => $admin->switchOffRole('user'), 'special meaning'];
        yield 'deleting a main role in use' => [static function ($admin, $user): void {
            $admin->createRole('new');
            $admin->setMainRole($user, 'new');
            $admin->deleteRole('new');
        }, 'main role of 1 people'];
    }

    /**
     * @param Closure(PermissionAdmin, int): mixed $mistake
     */
    #[DataProvider('mistakes')]
    public function testMistakesAreExplained(Closure $mistake, string $message): void
    {
        $this->open('sqlite');
        $user = $this->person('user');
        $this->expectException(PermissionChangeException::class);
        $this->expectExceptionMessage($message);
        $mistake($this->admin(null), $user);
    }

    public function testDeletedRoleComesBackWithoutOldHolders(): void
    {
        $this->open('sqlite');
        $anna = $this->person('user');
        $admin = $this->admin(null);
        $admin->createRole('team');
        $admin->allowRole('team', 'x.y');
        $admin->assignRole($anna, 'team');
        $admin->deleteRole('team');
        $this->database->insertRow('permission_role_rules', ['role_name' => 'team', 'permission' => 'old.rule', 'is_allowed' => 1]);
        $admin->createRole('team');
        self::assertFalse($this->may($anna, 'x.y'));
        self::assertSame([], $this->store()->roleRules());
    }

    public function testSwitchedOffPartsCannotBeUsedAndDoNotCount(): void
    {
        $this->open('sqlite');
        $anna = $this->person('user');
        $this->admin(null)->allow($anna, 'x.y');
        $this->admin(null)->assignRole($anna, 'moderator', 'forum:3');
        $this->admin(null)->allowRole('user', 'x.z');

        $off = new PermissionParts(false, false, false, false, false, false, false, false);
        $source = $this->source($off);
        $admin = $this->tools(PermissionActor::trusted('test'), $off);
        $grants = $source->sheetOfId($anna)->grants('forum:3');
        self::assertFalse($grants->decide('x.y')->isAllowed);
        self::assertFalse($grants->decide('x.z')->isAllowed);
        self::assertFalse($grants->decide('posts.hide')->isAllowed);
        self::assertTrue($grants->decide('comments.add')->isAllowed);

        foreach ([
            static fn() => $admin->createRole('new'),
            static fn() => $admin->allowRole('user', 'a.b'),
            static fn() => $admin->assignRole($anna, 'moderator'),
            static fn() => $admin->allow($anna, 'a.b'),
            static fn() => $admin->accessOf($anna, 'forum:3'),
            static fn() => $admin->history(),
        ] as $use) {
            $this->assertRefused($use, 422);
        }

        $noEnds = new PermissionParts(temporary: false, scopes: false);
        $limited = $this->tools(PermissionActor::trusted('test'), $noEnds);
        $this->assertRefused(static fn() => $limited->allow($anna, 'a.b', until: \time() + 10), 422);
        self::assertFalse($this->source($noEnds)->sheetOfId($anna)->grants('forum:3')->decide('posts.hide')->isAllowed);

        $this->expectException(InvalidArgumentException::class);
        PermissionParts::fromConfig(['histroy' => true]);
    }

    public function testMissingTablesAreExplained(): void
    {
        $store = new AccessStore(Database::fromExistingPdo(new PDO('sqlite::memory:')));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('module:migrate PermissionManager');
        $store->roles();
    }

    public function testApiChecksThePersonWhoAsks(): void
    {
        $this->open('sqlite');
        $me = $this->person('admin');
        $anna = $this->person('user');
        $app = $this->application(['api' => true, 'confirmPassword' => false]);

        self::assertSame(403, $this->call('GET', '/atpi/v1/permissions/roles', null)[0]);
        self::assertSame(403, $this->call('PUT', "/atpi/v1/permissions/users/{$anna}/rules", $anna, ['permission' => 'x.y', 'effect' => 'allow'])[0]);

        [$status, $data] = $this->call('GET', '/atpi/v1/permissions/me?ask=articles.view,articles.edit', $anna);
        self::assertSame(200, $status);
        self::assertSame(['articles.view' => true, 'articles.edit' => false], $data['can']);
        self::assertSame(422, $this->call('GET', '/atpi/v1/permissions/me?ask=BAD', $anna)[0]);

        self::assertSame(201, $this->call('POST', '/atpi/v1/permissions/roles', $me, ['name' => 'helpers', 'inherits' => ['moderator']])[0]);
        self::assertSame(200, $this->call('PUT', '/atpi/v1/permissions/roles/helpers/rules', $me, ['permission' => 'comments.*', 'effect' => 'allow'])[0]);
        self::assertSame(200, $this->call('PUT', "/atpi/v1/permissions/users/{$anna}/roles", $me, ['role' => 'helpers', 'in' => 'forum:3', 'until' => \time() + 60])[0]);
        self::assertTrue($app->permissions->of(PermissionManagerTestUser::findOne(['id' => $anna]) ?: null)->can('comments.edit', in: 'forum:3'));
        [$status, $data] = $this->call('GET', "/atpi/v1/permissions/users/{$anna}?in=forum:3", $me);
        self::assertSame([200, 'helpers'], [$status, $data['given_roles'][0]['role']]);

        self::assertSame(422, $this->call('PUT', "/atpi/v1/permissions/users/{$anna}/rules", $me, ['permission' => 'x.y', 'effect' => 'yes'])[0]);
        self::assertSame(422, $this->call('PUT', "/atpi/v1/permissions/users/{$anna}/rules", $me, ['permission' => ['x.y'], 'effect' => 'allow'])[0]);
        self::assertSame(422, $this->call('PUT', "/atpi/v1/permissions/users/{$anna}/rules", $me, ['permission' => 'posts.hide', 'effect' => 'allow', 'until' => 'tomorrow'])[0]);
        self::assertSame(403, $this->call('PUT', "/atpi/v1/permissions/users/{$anna}/main-role", $me, ['role' => 'super_admin'])[0]);
        self::assertSame(403, $this->call('PUT', "/atpi/v1/permissions/users/{$me}/main-role", $me, ['role' => 'editor'])[0]);
        self::assertSame(404, $this->call('DELETE', "/atpi/v1/permissions/users/{$anna}/rules", $me, ['permission' => 'x.y'])[0]);
        self::assertSame(200, $this->call('DELETE', "/atpi/v1/permissions/users/{$anna}/roles", $me, ['role' => 'helpers', 'in' => 'forum:3'])[0]);
        self::assertSame(200, $this->call('DELETE', '/atpi/v1/permissions/roles/helpers', $me)[0]);
        [$status, $data] = $this->call('GET', "/atpi/v1/permissions/history?user={$anna}&limit=1", $me);
        self::assertSame([200, 'role.remove'], [$status, $data[0]['action']]);
        self::assertNotSame('', $data[0]['actor_name']);
    }

    public function testApiIsOffByDefaultAndRulesOfTheApplicationDoNotOpenManagement(): void
    {
        $this->open('sqlite');
        $anna = $this->person('user');
        $app = $this->application();
        self::assertSame(404, $this->call('GET', '/atpi/v1/permissions/me', $anna)[0]);

        $app->permissions->rule('permissions.users', static fn(): bool => true);
        $user = PermissionManagerTestUser::findOne(['id' => $anna]);
        self::assertInstanceOf(PermissionManagerTestUser::class, $user);
        $app->user = $user;
        $manager = $app->modul->get('PermissionManager');
        self::assertInstanceOf(PermissionManager::class, $manager);
        $this->assertRefused(static fn() => $manager->admin()->allow(1, 'articles.view'));
    }

    public function testCommandsManagePermissions(): void
    {
        $this->open('sqlite');
        $anna = $this->person('user', 'anna@example.test');
        $this->configure([]);
        $run = function (string ...$words): array {
            $terminal = new PermissionManager()->registerCommands(new Terminal(colorsEnabled: false)
                ->withPdo($this->pdo(), $this->database->tablePrefix));
            \ob_start();
            try {
                $code = $terminal->run(['atom.php', ...$words]);
            } finally {
                \ob_end_clean();
            }

            return [$code, $terminal->getOutputBuffer()];
        };

        self::assertSame(1, $run('permission:verify')[0]);
        self::assertSame(0, $run('permission:main-role', 'anna@example.test', 'super_admin')[0]);
        self::assertSame(0, $run('permission:verify')[0]);
        self::assertSame(0, $run('permission:main-role', (string) $anna, 'user')[0]);

        self::assertSame(0, $run('permission:role-create', 'team', '--label=Zespół', '--inherits=moderator')[0]);
        self::assertSame(0, $run('permission:role-allow', 'team', 'shop.*')[0]);
        self::assertSame(0, $run('permission:assign', (string) $anna, 'team', '--for=7d', '--in=shop:1', '--note=Urlop')[0]);
        self::assertTrue($this->may($anna, 'shop.sell', 'shop:1'));
        self::assertStringContainsString('YES, because shop.* is allowed by role team.', $run('permission:explain', (string) $anna, 'shop.sell', '--in=shop:1')[1]);
        self::assertStringContainsString('Urlop', $run('permission:user', (string) $anna, '--in=shop:1')[1]);
        self::assertStringContainsString('team', $run('permission:roles')[1]);
        self::assertStringContainsString('role.assign', $run('permission:history', '--user=anna@example.test')[1]);
        self::assertSame(0, $run('permission:unassign', (string) $anna, 'team', '--in=shop:1')[0]);
        self::assertSame(0, $run('permission:deny', (string) $anna, 'comments.add', '--until=2099-01-31 18:00')[0]);
        self::assertFalse($this->may($anna, 'comments.add'));
        self::assertSame(0, $run('permission:clear', (string) $anna, 'comments.add')[0]);
        self::assertSame(0, $run('permission:role-delete', 'team')[0]);
        self::assertSame(0, $run('permission:cleanup')[0]);

        foreach ([
            ['permission:assign', (string) $anna],
            ['permission:assign', (string) $anna, 'editor', '--untill=2099-01-01'],
            ['permission:assign', (string) $anna, 'editor', '--until=2099-02-31'],
            ['permission:assign', (string) $anna, 'editor', '--for=7'],
            ['permission:assign', 'nobody@example.test', 'editor'],
            ['permission:history', '--limit=0'],
        ] as $words) {
            try {
                $run(...$words);
                self::fail(\implode(' ', $words));
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->store()->userRoles($anna));
            }
        }
    }

    public function testVerifyFindsLeftovers(): void
    {
        $this->open('sqlite');
        $boss = $this->person('super_admin');
        $this->configure(['permissions' => ['articles.view' => '', 'posts.hide' => ''], 'roles' => []]);
        $this->database->insertRow('permission_role_rules', ['role_name' => 'gone', 'permission' => 'old.rule', 'is_allowed' => 1]);
        $terminal = new PermissionManager()->registerCommands(new Terminal(colorsEnabled: false)->withPdo($this->pdo(), $this->database->tablePrefix));
        \ob_start();
        $code = $terminal->run(['atom.php', 'permission:verify']);
        \ob_end_clean();
        self::assertSame(1, $code);
        self::assertStringContainsString('"gone"', $terminal->getOutputBuffer());
        self::assertStringContainsString('"old.rule"', $terminal->getOutputBuffer());
        self::assertGreaterThan(0, $boss);
    }

    private function open(string $driver): void
    {
        $this->database = self::migratedDatabase($driver);
        foreach (['permission_roles', 'permission_role_rules', 'permission_user_roles', 'permission_user_rules', 'permission_history'] as $table) {
            $this->database->rawExecute('DELETE FROM ' . $this->database->quotedTable($table));
        }
        $this->database->rawExecute("DELETE FROM {$this->database->quotedTable('users')} WHERE id > 1");
        $this->database->rawExecute("DELETE FROM {$this->database->quotedTable('allowed_values')} WHERE id > 10000");
        $this->database->updateRows('allowed_values', ['is_active' => 1], ['table_name' => 'users', 'column_name' => 'role_id']);
    }

    private function person(string $role, ?string $email = null): int
    {
        $name = 'p' . \bin2hex(\random_bytes(6));

        return (int) $this->database->insertRow('users', [
            'user_uuid' => Uuid::v7()->toBinary(),
            'username' => $name,
            'email' => $email ?? "{$name}@example.test",
            'country' => 'PL',
            'language' => 'pl',
            'role_id' => self::ROLES[$role],
            'avatar_uri' => '',
            'registration_ip_id' => 1,
            'last_login_ip_id' => 1,
            'password_hash' => '',
            'last_active_at' => '2026-01-01 00:00:00.000',
            'last_login_at' => '2026-01-01 00:00:00.000',
        ], ['user_uuid' => 'binary']);
    }

    private function store(): AccessStore
    {
        return new AccessStore($this->database);
    }

    private function source(PermissionParts $parts = new PermissionParts()): DatabasePermissionSource
    {
        return new DatabasePermissionSource(new ConfigPermissionSource(RoleBook::fromConfig(self::CONFIG), $this->lists()->list(...)), $this->store(), $parts);
    }

    /**
     * @param int|null $actor Null for the trusted code
     */
    private function admin(?int $actor): PermissionAdmin
    {
        $person = new PermissionManagerTestUser();
        $person->id = $actor ?? 0;

        return $this->tools($actor === null ? PermissionActor::trusted('test') : PermissionActor::person($person));
    }

    private function tools(PermissionActor $actor, PermissionParts $parts = new PermissionParts()): PermissionAdmin
    {
        $source = $this->source($parts);

        return new PermissionAdmin($this->store(), $source, $parts, new ActorRights($actor, $this->store(), $source));
    }

    private function lists(): AllowedValues
    {
        return new AllowedValues(new SafetyDataStructureVariable($this->database, cacheTtl: 0));
    }

    private function may(int $user, string $permission, string $in = ''): bool
    {
        return $this->source()->sheetOfId($user)->grants($in)->decide($permission)->isAllowed;
    }

    private function assertRefused(Closure $change, int $code = 403): void
    {
        $before = $this->content();
        try {
            $change();
        } catch (PermissionChangeException $e) {
            self::assertSame($code, $e->getCode(), $e->getMessage());
            self::assertSame($before, $this->content());

            return;
        }
        self::fail('The change should be refused.');
    }

    /**
     * @return list<mixed> Everything stored about permissions
     */
    private function content(): array
    {
        return [
            ...\array_map(
                fn(string $table): array => $this->database->fetchRows($table, orderBy: 'id', limit: 0),
                ['permission_roles', 'permission_role_rules', 'permission_user_roles', 'permission_user_rules', 'permission_history'],
            ),
            $this->database->fetchRows('users', columns: ['id', 'role_id'], orderBy: 'id', limit: 0),
        ];
    }

    private function pdo(): PDO
    {
        $pdo = $this->database->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);

        return $pdo;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function configure(array $changes): void
    {
        $loaded = new ReflectionProperty(Config::class, 'from');
        $loaded->setValue(null, [...(array) $loaded->getValue(), 'permission' => [...self::CONFIG, ...$changes]]);
    }

    /**
     * @param array<string, bool> $parts
     */
    private function application(array $parts = []): Atom
    {
        $this->configure(['manager' => $parts]);
        $this->logDirectory = \dirname(__DIR__, 3) . '/runtime/temp/permission_manager_' . \bin2hex(\random_bytes(4));
        DateTime::setMacro();

        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = new T4LOG(['logRootDir' => $this->logDirectory . '/']);
        $app->router = new Router(Request::create(), Response::createIsolated());
        $app->atpi = new Atpi($app->router, null, null, null, ['on' => true, 'prefix' => 'atpi']);
        $app->db = $this->database;
        $app->userClass = PermissionManagerTestUser::class;
        $app->allowedValues = $this->lists();
        $app->permissions = Permissions::forApplication($app, self::CONFIG);
        $app->modul = new \Atom\Modules\Modul(
            ['enabled' => ['UserAuth' => ['on' => true], 'PermissionManager' => ['on' => true]]],
            new \Atom\FileSystem\FileSystem(),
            $app->log,
        );
        Atom::$app = CompleteApplication::of($app);
        $manager = $app->modul->get('PermissionManager');
        self::assertInstanceOf(PermissionManager::class, $manager);
        $manager->boot($app);

        return $app;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, mixed}
     */
    private function call(string $method, string $address, ?int $user, array $body = []): array
    {
        $person = $user === null ? null : PermissionManagerTestUser::findOne(['id' => $user]);
        Atom::$app->user = $person === false ? null : $person;
        $response = Response::createIsolated();
        [$path, $query] = [...\explode('?', $address, 2), ''];
        \parse_str($query, $values);
        $content = Atom::$app->handle(Request::fromRequest($method, $path, query: $values, post: $body), $response);

        return [$response->getStatusCode(), \json_decode((string) $content, true)['data'] ?? null];
    }
}

final class PermissionManagerTestUser extends UserModel
{
    public int $id = 0;
    public int $roleId = 0;
    public string $username = '';

    #[Override]
    public static function tableName(): string
    {
        return 'users';
    }

    #[Override]
    public function getDisplayName(): string
    {
        return $this->username;
    }

    #[Override]
    public function roleNames(): ?array
    {
        return match ($this->roleId) {
            48 => ['admin'],
            50 => ['super_admin'],
            53 => ['editor'],
            default => [],
        };
    }
}
