<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\DataBase\Database;
use Atom\Modules\PermissionManager\PermissionActor;
use Atom\Modules\PermissionManager\PermissionAdmin;
use Atom\Modules\PermissionManager\PermissionChangeException;
use Atom\Modules\PermissionManager\PermissionManager;
use Atom\User\UserModel;
use Atom\Uuid\Uuid;
use Closure;
use Override;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

/**
 * People and roles for tests of the module PermissionManager in a running application.
 */
trait PermissionPeople
{
    use TestApplication;
    use TestDatabases;

    private Database $database;

    /**
     * @param array<string, mixed> $permission Changes of `config/permission.php`
     */
    private function openWith(string $driver, array $permission = []): Atom
    {
        $this->database = self::migratedDatabase($driver);
        foreach (['roles', 'role_rules', 'user_roles', 'user_rules', 'history', 'requests', 'api_keys'] as $table) {
            $this->database->rawExecute('DELETE FROM ' . $this->database->quotedTable("permission_{$table}"));
        }
        $this->database->rawExecute("DELETE FROM {$this->database->quotedTable('users')} WHERE id > 1");
        $this->database->rawExecute("DELETE FROM {$this->database->quotedTable('allowed_values')} WHERE id > 10000");
        $this->database->updateRows('allowed_values', ['is_active' => 1], ['table_name' => 'users', 'column_name' => 'role_id']);

        $app = $this->startApplication($this->database, ['permission' => [
            'roles' => [
                'user' => ['allow' => ['comments.add']],
                'editor' => ['allow' => ['articles.*']],
                'moderator' => ['allow' => ['posts.hide']],
                'admin' => ['allow' => ['permissions.*', 'articles.*', 'comments.*', 'posts.*']],
                'unverified' => ['deny' => ['comments.add']],
                'premium_member' => ['allow' => ['extras.*']],
            ],
            ...$permission,
        ]], ['UserAuth', 'PermissionManager']);
        $app->userClass = PermissionPerson::class;

        return $app;
    }

    private function manager(): PermissionManager
    {
        $manager = Atom::$app->modul->get('PermissionManager');
        self::assertInstanceOf(PermissionManager::class, $manager);

        return $manager;
    }

    /**
     * @param int|null $actor Null for the trusted code
     */
    private function toolsOf(?int $actor): PermissionAdmin
    {
        return $this->manager()->admin($actor === null ? PermissionActor::trusted('test') : PermissionActor::person($this->load($actor)));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function addPerson(string $role = 'user', array $values = []): int
    {
        $name = 'p' . \bin2hex(\random_bytes(6));

        return (int) $this->database->insertRow('users', [
            'user_uuid' => Uuid::v7()->toBinary(),
            'username' => $name,
            'email' => "{$name}@example.test",
            'country' => 'PL',
            'language' => 'pl',
            'role_id' => \allowed('users.role_id')->id($role),
            'status_id' => \allowed('users.status_id')->id('active'),
            'avatar_uri' => '',
            'registration_ip_id' => 1,
            'last_login_ip_id' => 1,
            'password_hash' => '',
            'last_active_at' => '2026-01-01 00:00:00.000',
            'last_login_at' => '2026-01-01 00:00:00.000',
            ...$values,
        ], ['user_uuid' => 'binary']);
    }

    private function load(int $id): PermissionPerson
    {
        $person = PermissionPerson::findOne(['id' => $id]);
        self::assertInstanceOf(PermissionPerson::class, $person);

        return $person;
    }

    private function mayNow(int $user, string $permission, string $in = ''): bool
    {
        return Atom::$app->permissions->of($this->load($user))->can($permission, in: $in);
    }

    private function assertRefusedWith(int $code, Closure $change): void
    {
        try {
            $change();
        } catch (PermissionChangeException $e) {
            self::assertSame($code, $e->getCode(), $e->getMessage());

            return;
        }
        self::fail('The change should be refused.');
    }
}

final class PermissionPerson extends UserModel
{
    public int $id = 0;
    public int $roleId = 0;
    public int $statusId = 0;
    public int $accountTypeId = 0;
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
    public function isAllowedToSignIn(): bool
    {
        return $this->statusId !== \allowed('users.status_id')->id('permanent_banned');
    }
}
