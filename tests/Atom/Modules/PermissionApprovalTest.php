<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Modules\PermissionManager\PermissionAdmin;
use Atom\Modules\PermissionManager\PermissionManager;
use Atom\Terminal\Terminal;
use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Roles on the list of main roles, roles given by the status of the account, previews and the consent of a second person.
 */
final class PermissionApprovalTest extends TestCase
{
    use PermissionPeople;

    #[DataProvider('databases')]
    public function testRoleMadeInTheApplicationCanBeAMainRole(string $driver): void
    {
        $this->openWith($driver);
        $anna = $this->addPerson();
        $admin = $this->toolsOf($this->addPerson('admin'));

        $admin->createRole('writers', 'Pisarze', inherits: ['editor']);
        self::assertSame('Pisarze', \allowed('users.role_id')->get('writers')->label);
        $admin->setMainRole($anna, 'writers');
        self::assertTrue($this->mayNow($anna, 'articles.edit'));
        self::assertTrue($this->manager()->forTerminal($this->database)['source']->sheetOfId($anna)->grants()->decide('articles.edit')->isAllowed);

        $admin->updateRole('writers', label: 'Autorzy');
        self::assertSame('Autorzy', \allowed('users.role_id')->get('writers')->label);
        $this->assertRefusedWith(422, static fn() => $admin->deleteRole('writers'));

        $admin->switchOffRole('writers');
        self::assertFalse($this->mayNow($anna, 'articles.edit'));
        $this->assertRefusedWith(422, fn() => $admin->assignRole($this->addPerson(), 'writers'));
        $admin->switchOnRole('writers');
        self::assertTrue($this->mayNow($anna, 'articles.edit'));

        $admin->setMainRole($anna, 'user');
        $admin->deleteRole('writers');
        self::assertFalse(\allowed('users.role_id')->accepts('writers'));
    }

    public function testRoleFromTheConfigurationIsPutOnTheListWhenItIsNeeded(): void
    {
        $this->openWith('sqlite');
        $anna = $this->addPerson();
        $this->toolsOf(null)->setMainRole($anna, 'premium_member');
        self::assertTrue($this->mayNow($anna, 'extras.download'));
        self::assertTrue(\allowed('users.role_id')->accepts('premium_member'));
    }

    public function testSwitchedOffRoleAlsoStopsAsAnAdditionalOne(): void
    {
        $this->openWith('sqlite');
        $anna = $this->addPerson();
        $admin = $this->toolsOf($this->addPerson('admin'));
        $admin->assignRole($anna, 'moderator', 'forum:3');
        self::assertTrue($this->mayNow($anna, 'posts.hide', 'forum:3'));
        $admin->switchOffRole('moderator');
        self::assertFalse($this->mayNow($anna, 'posts.hide', 'forum:3'));
    }

    public function testStrongRoleCannotBeSwitchedByAWeakerPerson(): void
    {
        $this->openWith('sqlite');
        $code = $this->toolsOf(null);
        $code->createRole('cashier');
        $code->allowRole('cashier', 'billing.pay');
        $code->createRole('no_billing');
        $code->denyRole('no_billing', 'billing.pay');
        $code->switchOffRole('cashier');
        $admin = $this->toolsOf($this->addPerson('admin'));
        $this->assertRefusedWith(403, static fn() => $admin->switchOnRole('cashier'));
        $code->switchOnRole('cashier');
        $this->assertRefusedWith(403, static fn() => $admin->switchOffRole('cashier'));
        $this->assertRefusedWith(403, static fn() => $admin->switchOffRole('admin'));
        // Without the refusal some people could pay, which the admin cannot do.
        $this->assertRefusedWith(403, static fn() => $admin->switchOffRole('no_billing'));
        $this->assertRefusedWith(422, static fn() => $code->switchOffRole('super_admin'));
    }

    #[DataProvider('databases')]
    public function testStatusAndAccountTypeGiveRoles(string $driver): void
    {
        $app = $this->openWith($driver, ['automaticRoles' => [
            'users.status_id' => ['pending_verification' => 'unverified'],
            'users.account_type_id' => ['premium' => 'premium_member'],
        ]]);
        $new = $this->addPerson(values: ['status_id' => \allowed('users.status_id')->id('pending_verification')]);
        $premium = $this->addPerson(values: ['account_type_id' => \allowed('users.account_type_id')->id('premium')]);
        self::assertFalse($this->mayNow($new, 'comments.add'));
        self::assertTrue($this->mayNow($premium, 'comments.add'));
        self::assertTrue($this->mayNow($premium, 'extras.download'));
        self::assertFalse($this->mayNow($new, 'extras.download'));

        $terminal = $this->manager()->forTerminal($this->database);
        self::assertFalse($terminal['admin']->explain($new, 'comments.add')['is_allowed']);
        self::assertTrue($terminal['admin']->explain($premium, 'extras.download')['is_allowed']);

        $this->database->updateRows('users', ['status_id' => \allowed('users.status_id')->id('active')], ['id' => $new]);
        $app->permissions->forget();
        self::assertTrue($this->mayNow($new, 'comments.add'));

        $effect = $this->toolsOf(null)->preview(static fn(PermissionAdmin $admin) => $admin->denyRole('premium_member', 'extras.print'));
        self::assertSame(1, $effect->people);
        self::assertTrue($effect->isComplete);
        $this->assertRefusedWith(422, fn() => $this->toolsOf(null)->switchOffRole('unverified'));
    }

    public function testMisspeltAutomaticRolesStopTheApplication(): void
    {
        $this->openWith('sqlite', ['automaticRoles' => ['users.status_id' => ['pendng' => 'unverified']]]);
        $anna = $this->addPerson();
        $this->expectException(\Atom\AllowedValue\AllowedValueException::class);
        $this->mayNow($anna, 'comments.add');
    }

    public function testAutomaticRoleMustExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"nobody"');
        $this->openWith('sqlite', ['automaticRoles' => ['users.status_id' => ['active' => 'nobody']]]);
    }

    #[DataProvider('databases')]
    public function testPreviewShowsWhoGainsAndLosesWithoutChangingAnything(string $driver): void
    {
        $this->openWith($driver);
        $anna = $this->addPerson('editor');
        $piotr = $this->addPerson();
        $admin = $this->toolsOf($this->addPerson('admin'));
        $admin->assignRole($piotr, 'editor', 'shop:1');
        $before = $this->rows();

        $effect = $admin->preview(static fn(PermissionAdmin $admin) => $admin->setMainRole($anna, 'moderator'));
        self::assertSame([['posts.hide'], ['articles.*']], [$effect->gained, $effect->lost]);
        self::assertSame([['moderator'], ['editor']], [$effect->rolesGained, $effect->rolesLost]);

        $effect = $admin->preview(static fn(PermissionAdmin $admin) => $admin->allowRole('editor', 'comments.edit'));
        self::assertSame(2, $effect->people);
        self::assertSame([
            ['user_id' => $anna, 'in' => '', 'gained' => ['comments.edit'], 'lost' => []],
            ['user_id' => $piotr, 'in' => 'shop:1', 'gained' => ['comments.edit'], 'lost' => []],
        ], $effect->changes);
        self::assertTrue($effect->isComplete);

        $this->assertRefusedWith(403, static fn() => $admin->preview(static fn(PermissionAdmin $admin) => $admin->allow($anna, 'billing.pay')));
        self::assertSame($before, $this->rows());

        $this->expectException(LogicException::class);
        $admin->preview(static fn(PermissionAdmin $admin) => $admin->roles());
    }

    #[DataProvider('databases')]
    public function testImportantChangeWaitsForASecondPerson(string $driver): void
    {
        $this->openWith($driver, ['approval' => ['roles' => 'super_admin', 'permissions' => 'posts.purge']]);
        [$first, $second, $weak, $anna] = [$this->addPerson('super_admin'), $this->addPerson('super_admin'), $this->addPerson('admin'), $this->addPerson()];
        $admin = $this->toolsOf($first);

        self::assertTrue($admin->preview(static fn(PermissionAdmin $admin) => $admin->setMainRole($anna, 'super_admin'))->needsApproval);
        $result = $admin->setMainRole($anna, 'super_admin');
        self::assertFalse($result->isDone());
        $request = (int) $result->requestId;
        self::assertSame($request, $admin->setMainRole($anna, 'super_admin')->requestId, 'The same change does not wait twice.');
        self::assertFalse($this->mayNow($anna, 'anything.at.all'));

        $this->assertRefusedWith(403, static fn() => $admin->approve($request));
        $this->assertRefusedWith(403, fn() => $this->toolsOf($weak)->approve($request));
        $this->assertRefusedWith(403, fn() => $this->toolsOf($anna)->approve($request));
        $this->assertRefusedWith(404, fn() => $this->toolsOf($second)->approve($request + 1));
        self::assertSame([], $this->toolsOf($anna)->requests());
        self::assertSame(['setMainRole', [$anna, 'super_admin']], [$admin->requests()[0]['change'], $admin->requests()[0]['arguments']]);
        self::assertSame(['super_admin'], $this->toolsOf($second)->previewRequest($request)->rolesGained);
        self::assertFalse($this->mayNow($anna, 'anything.at.all'));

        $this->toolsOf($second)->approve($request);
        self::assertTrue($this->mayNow($anna, 'anything.at.all'));
        $history = $admin->history($anna)[0];
        self::assertSame(['role.main', $first, $second], [$history['action'], $history['actor_id'], $history['details']['approved_by_id']]);
        $this->assertRefusedWith(404, fn() => $this->toolsOf($second)->approve($request));

        // Taking away does not wait, and neither does the trusted terminal.
        self::assertTrue($admin->setMainRole($anna, 'user')->isDone());
        self::assertTrue($this->toolsOf(null)->setMainRole($anna, 'super_admin')->isDone());
    }

    /**
     * Ways around the consent. Each must wait.
     *
     * @return iterable<string, array{Closure(PermissionAdmin, int): mixed}>
     */
    public static function detours(): iterable
    {
        yield 'additional role' => [static fn($admin, $user) => $admin->assignRole($user, 'super_admin')];
        yield 'only in one place' => [static fn($admin, $user) => $admin->assignRole($user, 'super_admin', 'forum:1')];
        yield 'for a moment' => [static fn($admin, $user) => $admin->assignRole($user, 'super_admin', until: \time() + 60)];
        yield 'new role that inherits it' => [static fn($admin) => $admin->createRole('helpers', inherits: ['super_admin'])];
        yield 'old role that inherits it' => [static fn($admin) => $admin->updateRole('team', inherits: ['super_admin'])];
        yield 'everything' => [static fn($admin, $user) => $admin->allow($user, '*')];
        yield 'watched permission' => [static fn($admin, $user) => $admin->allow($user, 'payments.refund')];
        yield 'group with a watched permission' => [static fn($admin) => $admin->allowRole('editor', 'payments.*')];
        yield 'role with a watched permission' => [static fn($admin, $user) => $admin->assignRole($user, 'cashier')];
        yield 'removing a refusal' => [static fn($admin, $user) => $admin->clear($user, 'payments.refund')];
        yield 'removing a refusal of a role' => [static fn($admin) => $admin->clearRole('no_payments', 'payments.*')];
        yield 'switching on a role' => [static fn($admin) => $admin->switchOnRole('sleeping')];
        yield 'more for a watched role' => [static fn($admin) => $admin->allowRole('admin', 'comments.purge.all')];
        yield 'more for a role that a watched one inherits' => [static fn($admin) => $admin->allowRole('base', 'x.y')];
    }

    /**
     * @param Closure(PermissionAdmin, int): mixed $detour
     */
    #[DataProvider('detours')]
    public function testConsentCannotBeAvoided(Closure $detour): void
    {
        $this->openWith('sqlite', [
            'approval' => ['roles' => ['super_admin', 'admin'], 'permissions' => ['payments.*']],
            'roles' => [
                'admin' => ['inherits' => ['base'], 'allow' => ['comments.view']],
                'base' => ['allow' => []],
                'editor' => ['allow' => ['articles.*']],
            ],
        ]);
        $code = $this->toolsOf(null);
        $anna = $this->addPerson();
        $code->allow($anna, '*');
        $code->deny($anna, 'payments.refund');
        $code->createRole('team');
        foreach (['cashier', 'sleeping'] as $role) {
            $code->createRole($role);
            $code->allowRole($role, 'payments.refund');
        }
        $code->createRole('no_payments');
        $code->denyRole('no_payments', 'payments.*');
        $code->switchOffRole('sleeping');
        $piotr = $this->addPerson();
        $before = $this->rows();

        $person = \str_contains((string) $this->dataName(), 'refusal') ? $anna : $piotr;
        $result = $detour($this->toolsOf($this->addPerson('super_admin')), $person);
        self::assertFalse($result->isDone());
        self::assertSame($before, $this->rows());
    }

    public function testRequestIsCheckedAgainWhenItIsApproved(): void
    {
        $this->openWith('sqlite', ['approval' => ['permissions' => 'posts.*']]);
        [$boss, $admin, $anna] = [$this->addPerson('super_admin'), $this->addPerson('admin'), $this->addPerson()];
        $request = (int) $this->toolsOf($admin)->allow($anna, 'posts.hide')->requestId;

        // The person who asked lost their rights in the meantime.
        $this->toolsOf($boss)->setMainRole($admin, 'user');
        $this->assertRefusedWith(403, fn() => $this->toolsOf($boss)->approve($request));
        $this->toolsOf(null)->setMainRole($admin, 'admin');
        $this->database->updateRows('users', ['status_id' => \allowed('users.status_id')->id('permanent_banned')], ['id' => $admin]);
        $this->assertRefusedWith(403, fn() => $this->toolsOf($boss)->approve($request));
        $this->database->updateRows('users', ['status_id' => \allowed('users.status_id')->id('active')], ['id' => $admin]);
        self::assertFalse($this->mayNow($anna, 'posts.hide'));
        $this->toolsOf($boss)->approve($request);
        self::assertTrue($this->mayNow($anna, 'posts.hide'));
    }

    public function testRequestsCanBeRejectedTakenBackAndEnd(): void
    {
        $this->openWith('sqlite', ['approval' => ['permissions' => 'posts.*', 'hours' => 1]]);
        [$boss, $admin, $anna] = [$this->addPerson('super_admin'), $this->addPerson('admin'), $this->addPerson()];
        $ask = fn(string $permission): int => (int) $this->toolsOf($admin)->allow($anna, $permission)->requestId;

        $rejected = $ask('posts.hide');
        $this->assertRefusedWith(403, fn() => $this->toolsOf($anna)->reject($rejected));
        $this->toolsOf($boss)->reject($rejected, 'Niepotrzebne');
        self::assertSame('request.reject', $this->toolsOf($boss)->history($anna)[0]['action']);
        $own = $ask('posts.hide');
        $this->toolsOf($admin)->reject($own);
        $ended = $ask('posts.edit');
        $this->database->updateRows('permission_requests', ['expires_at' => \time()], ['id' => $ended]);
        foreach ([$rejected, $own, $ended] as $id) {
            $this->assertRefusedWith(404, fn() => $this->toolsOf($boss)->approve($id));
        }
        self::assertSame([], $this->toolsOf($boss)->requests());
        self::assertSame(1, $this->toolsOf(null)->removeUnused());
    }

    public function testApprovalCanBeSwitchedOff(): void
    {
        $this->openWith('sqlite', ['approval' => ['roles' => 'super_admin'], 'manager' => ['approval' => false]]);
        $admin = $this->toolsOf($this->addPerson('super_admin'));
        self::assertTrue($admin->setMainRole($this->addPerson(), 'super_admin')->isDone());
        $this->assertRefusedWith(422, static fn() => $admin->requests());
    }

    public function testApiPreviewsAndApproves(): void
    {
        $app = $this->openWith('sqlite', ['approval' => ['roles' => 'super_admin'], 'manager' => ['api' => true, 'confirmPassword' => false]]);
        [$first, $second, $anna] = [$this->addPerson('super_admin'), $this->addPerson('super_admin'), $this->addPerson()];
        $address = "/atpi/v1/permissions/users/{$anna}/main-role";

        $app->user = $this->load($first);
        [$status, $effect] = $this->send('PUT', $address, ['role' => 'super_admin', 'preview' => 1]);
        self::assertSame([200, true, ['*']], [$status, $effect['needs_approval'], $effect['gained']]);
        [$status, $data] = $this->send('PUT', $address, ['role' => 'super_admin']);
        self::assertSame(202, $status);
        $request = "/atpi/v1/permissions/requests/{$data['request_id']}";
        self::assertSame(403, $this->send('POST', "{$request}/approve")[0]);
        self::assertCount(1, $this->send('GET', '/atpi/v1/permissions/requests')[1]);

        $app->user = $this->load($second);
        self::assertSame(['super_admin'], $this->send('GET', "{$request}/effect")[1]['roles_gained']);
        self::assertSame(200, $this->send('POST', "{$request}/approve")[0]);
        self::assertSame(404, $this->send('POST', "{$request}/reject")[0]);
        self::assertTrue($this->mayNow($anna, 'anything.at.all'));
        self::assertSame(200, $this->send('PUT', '/atpi/v1/permissions/roles/moderator/active', ['active' => false])[0]);
        self::assertFalse(\allowed('users.role_id')->get('moderator')->isActive);
    }

    public function testCommandsPreviewAndApprove(): void
    {
        $this->openWith('sqlite', ['approval' => ['roles' => 'super_admin']]);
        $anna = $this->addPerson();
        $request = (string) $this->toolsOf($this->addPerson('super_admin'))->setMainRole($anna, 'super_admin')->requestId;
        $run = function (string ...$words): string {
            $pdo = $this->database->getNativeConnection();
            self::assertInstanceOf(PDO::class, $pdo);
            $terminal = new PermissionManager()->registerCommands(new Terminal(colorsEnabled: false)->withPdo($pdo, $this->database->tablePrefix));
            \ob_start();
            try {
                self::assertSame(0, $terminal->run(['atom.php', ...$words]));
            } finally {
                \ob_end_clean();
            }

            return $terminal->getOutputBuffer();
        };

        self::assertStringContainsString('Gains: posts.hide', $run('permission:assign', (string) $anna, 'moderator', '--preview'));
        self::assertFalse($this->mayNow($anna, 'posts.hide'));
        self::assertStringContainsString('setMainRole', $run('permission:requests'));
        self::assertStringContainsString('Nothing was changed.', $run('permission:approve', $request, '--preview'));
        $run('permission:approve', $request);
        self::assertTrue($this->mayNow($anna, 'posts.hide'));
        $run('permission:role-off', 'moderator');
        self::assertStringContainsString('off', $run('permission:roles'));
        $run('permission:role-on', 'moderator');

        $carl = $this->addPerson();
        $run('permission:assign', (string) $carl, 'moderator');
        $run('permission:role-deny', 'moderator', 'posts.hide');
        self::assertFalse($this->mayNow($carl, 'posts.hide'));
        $run('permission:role-clear', 'moderator', 'posts.hide');
        self::assertTrue($this->mayNow($carl, 'posts.hide'));
        $bert = $this->addPerson();
        $run('permission:allow', (string) $bert, 'posts.hide');
        self::assertTrue($this->mayNow($bert, 'posts.hide'));

        $refused = (string) $this->toolsOf($this->addPerson('super_admin'))->setMainRole($bert, 'super_admin')->requestId;
        $run('permission:reject', $refused, '--note=Pomyłka');
        self::assertStringNotContainsString('setMainRole', $run('permission:requests'));
    }

    /**
     * @return list<mixed> Everything that gives permissions
     */
    private function rows(): array
    {
        return [
            ...\array_map(
                fn(string $table): array => $this->database->fetchRows("permission_{$table}", orderBy: 'id', limit: 0),
                ['roles', 'role_rules', 'user_roles', 'user_rules'],
            ),
            $this->database->fetchRows('allowed_values', orderBy: 'id', limit: 0),
        ];
    }
}
