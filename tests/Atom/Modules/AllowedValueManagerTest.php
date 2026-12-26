<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use App\Models\User;
use Atom\Atom;
use Atom\DataBase\Database;
use Atom\Exception\ForbiddenException;
use Atom\Exception\NotFoundException;
use Atom\Modules\AllowedValueManager\AllowedValueAdmin;
use Atom\Modules\AllowedValueManager\AllowedValueChangeException;
use Atom\Modules\AllowedValueManager\AllowedValueManager;
use Atom\Modules\PermissionManager\PermissionActor;
use Atom\Terminal\Terminal;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

/**
 * Changes of the table `allowed_values`: who may make them, what stays protected, the API and the commands.
 */
final class AllowedValueManagerTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    private const array PERMISSION = ['roles' => [
        'guest' => [],
        'user' => [],
        'editor' => ['allow' => ['values.*']],
        'support' => ['allow' => ['values.view']],
    ]];

    private Database $database;
    private Atom $app;

    #[DataProvider('databases')]
    public function testValueIsAddedChangedSwitchedOffAndDeleted(string $driver): void
    {
        $this->open($driver);
        $admin = $this->trusted();
        $list = 'users.account_type_id';

        $id = $admin->add($list, 'ngo', 'Fundacja', 'Organizacje pożytku publicznego', 9);
        self::assertGreaterThan(10_000, $id, 'Smaller numbers are left for the framework.');
        self::assertSame($id + 1, $admin->add($list, 'school'));
        self::assertSame($id, allowed($list)->id('ngo'), 'The change is visible at once.');
        self::assertSame('Fundacja', allowed($list)->label('ngo'));

        $admin->change($list, 'ngo', label: 'Fundacja lub stowarzyszenie', sortOrder: 1);
        $admin->switchOff($list, 'ngo');
        self::assertArrayNotHasKey($id, allowed($list)->options());
        $admin->switchOff($list, 'ngo');
        $admin->switchOn($list, 'ngo');
        self::assertArrayHasKey($id, allowed($list)->options());
        $admin->delete($list, 'ngo');
        $admin->delete($list, 'school');
        self::assertNull(allowed($list)->find('ngo'));

        $history = $admin->history($list);
        self::assertSame(['delete', 'delete', 'switch-on', 'switch-off', 'change', 'add', 'add'], \array_column($history, 'action'));
        self::assertSame(['old' => ['value_label' => 'Fundacja', 'sort_order' => 9], 'new' => ['value_label' => 'Fundacja lub stowarzyszenie', 'sort_order' => 1]], $history[4]['details']);
        self::assertSame('test', $history[0]['actor_name']);
        self::assertCount(1, $admin->history(limit: 1));
    }

    #[DataProvider('databases')]
    public function testUsedValueCannotBeDeleted(string $driver): void
    {
        $this->open($driver);
        $admin = $this->trusted();
        $id = $admin->add('users.status_id', 'on_holiday', 'Na urlopie');
        $person = $this->person('user', $id);
        self::assertRefusal(static fn() => $admin->delete('users.status_id', 'on_holiday'), 422, 'is used in users.status_id');
        $this->database->deleteRows('users', ['id' => $person]);
        $admin->delete('users.status_id', 'on_holiday');
        self::assertNull(allowed('users.status_id')->find($id));
    }

    public function testValueUsedInAnotherColumnByNameCannotBeDeleted(): void
    {
        $table = 'allowed_test_orders';
        $this->open(config: ['database' => ['allowedValues' => ['usedIn' => ['allowed_test_orders.state' => ['allowed_test_orders.old_state']]]]]);
        $this->database->rawExecute("CREATE TABLE {$this->database->quotedTable($table)} (id INTEGER PRIMARY KEY, state TEXT, old_state TEXT)");
        try {
            $admin = $this->trusted();
            $admin->add("{$table}.state", 'packed', 'Packed');
            $this->database->insertRow($table, ['id' => 1, 'state' => 'other', 'old_state' => 'packed']);
            self::assertRefusal(static fn() => $admin->delete("{$table}.state", 'packed'), 422, 'is used in allowed_test_orders.old_state');
            $this->database->deleteRows($table, ['id' => 1]);
            $admin->delete("{$table}.state", 'packed');
        } finally {
            $this->database->rawExecute("DROP TABLE {$this->database->quotedTable($table)}");
        }
    }

    public function testMistakeInUsedInStopsDeleting(): void
    {
        $this->open(config: ['database' => ['allowedValues' => ['usedIn' => ['users.status_id' => ['invitation.status_id']]]]]);
        $admin = $this->trusted();
        $admin->add('users.status_id', 'new_one');
        self::assertRefusal(static fn() => $admin->delete('users.status_id', 'new_one'), 422, 'no column invitation.status_id');
        $this->database->deleteRows('allowed_values', ['value_key' => 'new_one']);
    }

    public function testValueNamedInAutomaticRolesCannotBeDeleted(): void
    {
        $this->open(config: ['permission' => [...self::PERMISSION, 'automaticRoles' => ['users.account_type_id' => ['gold' => 'support']]]]);
        $admin = $this->trusted();
        $admin->add('users.account_type_id', 'gold');
        self::assertRefusal(static fn() => $admin->delete('users.account_type_id', 'gold'), 422, 'automaticRoles');
        $this->database->deleteRows('allowed_values', ['value_key' => 'gold']);
    }

    /**
     * @return iterable<string, array{string, Closure(AllowedValueAdmin): mixed, int, string}>
     */
    public static function refusals(): iterable
    {
        $list = 'users.account_type_id';
        yield 'reading without a permission' => ['user', static fn($admin) => $admin->lists(), 403, 'values.view'];
        yield 'history without a permission' => ['user', static fn($admin) => $admin->history(), 403, 'values.view'];
        yield 'change with the right to read' => ['support', static fn($admin) => $admin->change($list, 'premium', 'X'), 403, 'values.edit'];
        yield 'new role' => ['editor', static fn($admin) => $admin->add('users.role_id', 'boss'), 403, 'PermissionManager'];
        yield 'role without limits switched off' => ['editor', static fn($admin) => $admin->switchOff('users.role_id', 'super_admin'), 403, 'PermissionManager'];
        yield 'value of the framework switched off' => ['editor', static fn($admin) => $admin->switchOff($list, 'premium'), 403, 'only in the terminal'];
        yield 'value of the framework deleted' => ['editor', static fn($admin) => $admin->delete($list, 'premium'), 422, 'needed by the framework'];
        yield 'the same name' => ['editor', static fn($admin) => $admin->add($list, 'premium'), 422, 'already has'];
        yield 'name with spaces' => ['editor', static fn($admin) => $admin->add($list, 'very good'), 422, 'not a name for code'];
        yield 'name with a new line' => ['editor', static fn($admin) => $admin->add($list, "good\n"), 422, 'not a name for code'];
        yield 'name of capital letters' => ['editor', static fn($admin) => $admin->add($list, 'Premium'), 422, 'not a name for code'];
        yield 'unknown column' => ['editor', static fn($admin) => $admin->add('users.acount_type_id', 'x'), 422, 'no such column'];
        yield 'list with an injection' => ['editor', static fn($admin) => $admin->add('users.id) --', 'x'), 422, 'not a name of a list'];
        yield 'unknown list' => ['editor', static fn($admin) => $admin->values('users.nothing'), 404, 'no list'];
        yield 'unknown value' => ['editor', static fn($admin) => $admin->change($list, 'gold', 'X'), 404, 'no value'];
        yield 'empty label' => ['editor', static fn($admin) => $admin->change($list, 'premium', ' '), 422, 'must not be empty'];
        yield 'long label' => ['editor', static fn($admin) => $admin->change($list, 'premium', \str_repeat('ż', 121)), 422, 'up to 120'];
        yield 'label with a new line' => ['editor', static fn($admin) => $admin->change($list, 'premium', "a\nb"), 422, 'without new lines'];
        yield 'nothing to change' => ['editor', static fn($admin) => $admin->change($list, 'premium'), 422, 'Give a new'];
        yield 'too big order' => ['editor', static fn($admin) => $admin->change($list, 'premium', sortOrder: 70_000), 422, '65535'];
    }

    /**
     * @param Closure(AllowedValueAdmin): mixed $change
     */
    #[DataProvider('refusals')]
    public function testRefusedChangeLeavesTheTable(string $role, Closure $change, int $code, string $message): void
    {
        $this->open();
        $before = [$this->database->fetchRows('allowed_values', limit: 0), $this->database->fetchRows('allowed_value_history', limit: 0)];
        $this->signIn($role);
        self::assertRefusal(fn() => $change($this->manager()->admin()), $code, $message);
        self::assertEquals($before, [$this->database->fetchRows('allowed_values', limit: 0), $this->database->fetchRows('allowed_value_history', limit: 0)]);
    }

    public function testOnlyTheTerminalSwitchesOffValuesOfTheFramework(): void
    {
        $this->open();
        $admin = $this->trusted();
        $admin->switchOff('users.account_type_id', 'education');
        self::assertFalse(allowed('users.account_type_id')->accepts('education'));
        $this->signIn('editor');
        $this->manager()->admin()->switchOn('users.account_type_id', 'education');
        self::assertTrue(allowed('users.account_type_id')->accepts('education'));
    }

    public function testNobodySignedInCannotUseIt(): void
    {
        $this->open();
        $this->expectException(ForbiddenException::class);
        $this->manager()->admin();
    }

    public function testApi(): void
    {
        $this->open(config: ['database' => ['allowedValues' => ['api' => true, 'scriptLists' => 'users.account_type_id']]]);
        $address = '/atpi/v1/values';
        $this->app->user = null;
        self::assertSame(403, $this->send('GET', $address)[0]);

        $person = $this->signIn('editor');
        self::assertSame(6, $this->send('GET', $address)[1]['users.status_id']);
        [$status, $data] = $this->send('POST', "{$address}/users.account_type_id", ['key' => 'gold', 'label' => 'Złote', 'sort_order' => '3']);
        self::assertSame([201, allowed('users.account_type_id')->id('gold')], [$status, $data['id']]);
        self::assertSame(200, $this->send('PATCH', "{$address}/users.account_type_id/gold", ['description' => 'Opis'])[0]);
        self::assertSame(200, $this->send('PUT', "{$address}/users.account_type_id/gold/active", ['active' => 'false'])[0]);
        self::assertSame(422, $this->send('PUT', "{$address}/users.account_type_id/gold/active", ['active' => 'maybe'])[0]);
        self::assertSame(422, $this->send('PATCH', "{$address}/users.account_type_id/gold", ['label' => ['x']])[0]);
        $gold = \array_find($this->send('GET', "{$address}/users.account_type_id")[1], static fn(array $value): bool => $value['key'] === 'gold');
        self::assertSame([false, 'Złote', 'Opis', 3], [$gold['is_active'], $gold['label'], $gold['description'], $gold['sort_order']]);
        self::assertSame(200, $this->send('DELETE', "{$address}/users.account_type_id/gold")[0]);
        self::assertSame(403, $this->send('DELETE', "{$address}/users.role_id/editor")[0]);
        $history = $this->send('GET', "{$address}/history?list=users.account_type_id&limit=1")[1];
        self::assertSame(['delete', $person], [$history[0]['action'], $history[0]['actor_id']]);

        $this->app->user = null;
        [$status, $values] = $this->send('GET', '/_atom/allowed/users.account_type_id');
        self::assertSame([200, ['id' => 45, 'key' => 'private', 'label' => 'private']], [$status, $values[0]]);
        self::assertSame(404, $this->send('GET', '/_atom/allowed/users.role_id')[0], 'Only lists from the configuration are public.');
    }

    public function testCommands(): void
    {
        $this->open();
        $list = 'users.account_type_id';
        self::assertStringContainsString('users.status_id', $this->run_('allowed:lists'));
        self::assertStringContainsString('Added with the number', $this->run_('allowed:add', $list, 'gold', '--label=Złote konto', '--order=5'));
        self::assertStringContainsString('Złote konto', $this->run_('allowed:show', $list));
        $this->run_('allowed:change', $list, 'gold', '--label=Złote');
        $this->run_('allowed:off', $list, 'gold');
        self::assertMatchesRegularExpression('/gold .*Złote .*off/u', $this->run_('allowed:show', $list));
        $this->run_('allowed:on', $list, 'gold');
        $this->run_('allowed:delete', $list, 'gold');
        self::assertStringContainsString("{$list}.gold", $this->run_('allowed:history', "--list={$list}", '--limit=3'));

        foreach ([['allowed:show'], ['allowed:add', $list, 'x', '--order=a'], ['allowed:add', $list, 'x', '--colour=red'], ['allowed:history', '--limit=0']] as $wrong) {
            try {
                $this->run_(...$wrong);
                self::fail(\implode(' ', $wrong));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testMissingTableIsExplained(): void
    {
        $this->open();
        $quoted = $this->database->quotedTable('allowed_value_history');
        $this->database->rawExecute("ALTER TABLE {$quoted} RENAME TO hidden_history");
        try {
            $this->trusted()->add('users.account_type_id', 'gold');
            self::fail('A change without a history was accepted.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('module:migrate AllowedValueManager', $e->getMessage());
            self::assertNull(allowed('users.account_type_id')->find('gold'), 'Nothing was added.');
        } finally {
            $this->database->rawExecute("ALTER TABLE hidden_history RENAME TO {$quoted}");
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function open(string $driver = 'sqlite', array $config = []): void
    {
        $this->database = self::migratedDatabase($driver);
        $this->database->rawExecute("DELETE FROM {$this->database->quotedTable('allowed_value_history')}");
        $this->app = $this->startApplication($this->database, ['permission' => self::PERMISSION, 'database' => [], ...$config]);
        $this->app->userClass = User::class;
        $this->manager()->boot($this->app);
    }

    private function manager(): AllowedValueManager
    {
        static $managers = new \WeakMap();

        return $managers[$this->app] ??= new AllowedValueManager();
    }

    private function trusted(): AllowedValueAdmin
    {
        return $this->manager()->admin(PermissionActor::trusted('test'));
    }

    private function person(string $role, int $status = 70): int
    {
        $user = new User();
        $user->username = 'p' . \bin2hex(\random_bytes(6));
        $user->email = "{$user->username}@example.test";
        $user->roleId = allowed('users.role_id')->id($role);
        $user->statusId = $status;
        $user->save();

        return $user->id;
    }

    private function signIn(string $role): int
    {
        $id = $this->person($role);
        $user = User::findOne(['id' => $id]);
        self::assertInstanceOf(User::class, $user);
        $this->app->user = $user;

        return $id;
    }

    private function run_(string ...$words): string
    {
        $native = $this->database->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        $terminal = $this->manager()->registerCommands(new Terminal(colorsEnabled: false)->withPdo($native, $this->database->tablePrefix));
        \ob_start();
        try {
            $terminal->run(['atom.php', ...$words]);
        } finally {
            $printed = (string) \ob_get_clean();
        }

        return $terminal->getOutputBuffer() . $printed;
    }

    private static function assertRefusal(Closure $change, int $code, string $message): void
    {
        try {
            $change();
        } catch (AllowedValueChangeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame($code, $e->getCode());

            return;
        }
        self::fail('The change should be refused.');
    }
}
