<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\Modules\OAuth\OAuth;
use Atom\Modules\PermissionManager\ApiKeyAdmin;
use Atom\Modules\PermissionManager\PermissionActor;
use Atom\Modules\PermissionManager\PermissionManager;
use Atom\Terminal\Terminal;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Programs that act for a person with a key or a token never may do more than their owner, nor change permissions.
 */
final class PermissionApiKeyTest extends TestCase
{
    use PermissionPeople;

    protected function tearDown(): void
    {
        Request::allowBearer(false);
    }

    #[DataProvider('databases')]
    public function testKeyGivesOnlyWhatItWasMadeForAndWhatTheOwnerMayDo(string $driver): void
    {
        $app = $this->openWith($driver);
        $app->router->get('/can', static fn(): array => [
            'edit' => \can('articles.edit'),
            'delete' => \can('articles.delete'),
            'comment' => \can('comments.add'),
            'pay' => \can('billing.pay'),
            'roles' => $app->permissions->current()->roles(),
        ]);
        $owner = $this->addPerson('admin');
        $made = $this->keysOf($owner)->create($owner, 'Skaner', ['articles.edit', 'billing.pay']);
        self::assertStringNotContainsString(\substr($made['key'], -64), (string) \json_encode($this->database->fetchRows('permission_api_keys')));

        [$status, $can] = $this->send('GET', '/can', headers: ['X-API-Key' => $made['key']]);
        self::assertSame(200, $status);
        self::assertSame(['edit' => true, 'delete' => false, 'comment' => false, 'pay' => false, 'roles' => []], $can);
        self::assertNotNull($this->keysOf($owner)->of($owner)[0]['last_used_at']);

        // The owner lost the role, so the key lost its power.
        $this->toolsOf(null)->setMainRole($owner, 'user');
        self::assertFalse($this->send('GET', '/can', headers: ['X-API-Key' => $made['key']])[1]['edit']);

        // The next visitor without a key is not narrowed by the previous one.
        $app->user = $this->load($owner);
        self::assertTrue($this->send('GET', '/can')[1]['comment']);
    }

    public function testWrongKeysAreRefused(): void
    {
        $app = $this->openWith('sqlite');
        $app->router->get('/open', static fn(): string => $app->user === null ? 'guest' : (string) $app->user->id);
        $owner = $this->addPerson('admin');
        $other = $this->addPerson('admin');
        $keys = $this->keysOf($owner);
        $made = $keys->create($owner, 'Skaner', ['*'], \time() + 1000);
        $otherKey = $this->keysOf($other)->create($other, 'Drugi', ['*']);
        $ask = fn(string $key): int => $this->send('GET', '/open', headers: ['X-API-Key' => $key])[0];

        self::assertSame(200, $ask($made['key']));
        self::assertSame(200, $ask('key-of-the-application'), 'Keys of the application itself are not touched.');
        self::assertSame(401, $ask('atk_' . $made['id'] . '_' . \str_repeat('0', 64)));
        self::assertSame(401, $ask('atk_' . $otherKey['id'] . \strrchr($made['key'], '_')));
        self::assertSame(401, $ask('atk_'));
        self::assertSame(401, $ask($made['key'] . "x"));

        // A wrong key does not fall back to the session of somebody else.
        $app->user = $this->load($other);
        self::assertSame(401, $ask('atk_1_wrong'));
        self::assertNull($app->user);

        $this->database->updateRows('users', ['status_id' => \allowed('users.status_id')->id('permanent_banned')], ['id' => $owner]);
        self::assertSame(401, $ask($made['key']));
        $this->database->updateRows('users', ['status_id' => \allowed('users.status_id')->id('active')], ['id' => $owner]);
        self::assertSame(200, $ask($made['key']));
        $this->database->updateRows('permission_api_keys', ['expires_at' => \time()], ['id' => $made['id']]);
        self::assertSame(401, $ask($made['key']));
        $this->keysOf($other)->remove($other, $otherKey['id']);
        self::assertSame(401, $ask($otherKey['key']));
        self::assertSame(1, $this->toolsOf(null)->removeUnused());
    }

    public function testProgramCannotChangePermissionsOrMakeKeys(): void
    {
        $app = $this->openWith('sqlite', ['manager' => ['api' => true, 'confirmPassword' => false]]);
        $owner = $this->addPerson('super_admin');
        $anna = $this->addPerson();
        $key = ['X-API-Key' => $this->keysOf($owner)->create($owner, 'Wszystko', ['*'])['key']];
        self::assertSame(403, $this->send('PUT', "/atpi/v1/permissions/users/{$anna}/rules", ['permission' => 'x.y', 'effect' => 'allow'], $key)[0]);
        self::assertSame(403, $this->send('POST', '/atpi/v1/permissions/keys', ['name' => 'Next', 'permissions' => '*'], $key)[0]);
        self::assertSame(403, $this->send('GET', '/atpi/v1/permissions/keys', [], $key)[0]);
        $this->expectException(ForbiddenException::class);
        self::assertNotNull($app->permissionLimit);
        $this->manager()->admin();
    }

    public function testOnlyTheOwnerMakesKeysAndOthersNeedRightsToSeeOrRemoveThem(): void
    {
        $this->openWith('sqlite', ['permissions' => ['articles.edit' => '', 'comments.add' => '', 'posts.hide' => '', 'extras.see' => '']]);
        [$boss, $admin, $anna] = [$this->addPerson('super_admin'), $this->addPerson('admin'), $this->addPerson()];
        $this->assertRefusedWith(403, fn() => $this->keysOf($anna)->create($anna, 'Mój', ['comments.add']));
        $this->toolsOf(null)->allow($anna, 'permissions.keys');
        $mine = $this->keysOf($anna)->create($anna, 'Mój', ['comments.add']);
        $this->assertRefusedWith(403, fn() => $this->keysOf($boss)->create($anna, 'Cudzy', ['comments.add']));
        foreach ([[], ['bad name'], ['articles.edti']] as $permissions) {
            $this->assertRefusedWith(422, fn() => $this->keysOf($anna)->create($anna, 'Zły', $permissions));
        }
        $this->assertRefusedWith(422, fn() => $this->keysOf($anna)->create($anna, "a\nb", ['comments.add']));
        $this->assertRefusedWith(422, fn() => $this->keysOf($anna)->create($anna, 'Zły', ['comments.add'], \time()));

        $strong = $this->keysOf($boss)->create($boss, 'Szefa', ['*']);
        $this->assertRefusedWith(403, fn() => $this->keysOf($anna)->of($boss));
        $this->assertRefusedWith(403, fn() => $this->keysOf($anna)->remove($boss, $strong['id']));
        $this->assertRefusedWith(403, fn() => $this->keysOf($admin)->remove($boss, $strong['id']));
        $this->assertRefusedWith(404, fn() => $this->keysOf($anna)->remove($anna, $strong['id']));
        self::assertCount(1, $this->keysOf($admin)->of($boss));
        $this->keysOf($admin)->remove($anna, $mine['id']);
        self::assertSame(['key.remove', 'key.create'], \array_slice(\array_column($this->toolsOf($boss)->history($anna), 'action'), 0, 2));
        self::assertStringNotContainsString('atk_', (string) \json_encode($this->toolsOf($boss)->history($anna)));
    }

    public function testKeysThroughTheApiAndTheTerminal(): void
    {
        $app = $this->openWith('sqlite', ['manager' => ['api' => true, 'confirmPassword' => false]]);
        $admin = $this->addPerson('admin');
        $app->user = $this->load($admin);
        [$status, $made] = $this->send('POST', '/atpi/v1/permissions/keys', ['name' => 'Kasa', 'permissions' => ['articles.*']]);
        self::assertSame(201, $status);
        self::assertStringStartsWith('atk_', $made['key']);
        self::assertSame('Kasa', $this->send('GET', '/atpi/v1/permissions/keys')[1][0]['name']);
        self::assertSame(200, $this->send('DELETE', "/atpi/v1/permissions/keys/{$made['id']}")[0]);
        self::assertSame([], $this->send('GET', "/atpi/v1/permissions/users/{$admin}/keys")[1]);

        $pdo = $this->database->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);
        $run = function (string ...$words) use ($pdo): string {
            $terminal = new PermissionManager()->registerCommands(new Terminal(colorsEnabled: false)->withPdo($pdo, $this->database->tablePrefix));
            \ob_start();
            self::assertSame(0, $terminal->run(['atom.php', ...$words]));
            \ob_end_clean();

            return $terminal->getOutputBuffer();
        };
        self::assertStringContainsString('atk_', $run('permission:key-create', (string) $admin, 'Skaner magazynu', '--permissions=articles.*,posts.hide', '--for=30d'));
        self::assertStringContainsString('Skaner magazynu', $run('permission:keys', (string) $admin));
        $run('permission:key-delete', (string) $admin, (string) $this->keysOf($admin)->of($admin)[0]['id']);
        self::assertSame([], $this->keysOf($admin)->of($admin));
    }

    public function testTokenIsNarrowedByItsScopes(): void
    {
        $app = $this->openWith('sqlite');
        Request::allowBearer(true);
        $owner = $this->addPerson('admin');
        $oauth = new OAuth(['on' => true, 'storeDriver' => 'array']);
        $use = function (array $scopes) use ($oauth, $app, $owner): ?array {
            $app->user = null;
            $app->permissionLimit = null;

            return $oauth->authenticateFromHeader('Bearer ' . $oauth->issueTokenPair($owner, 'client', $scopes)->accessToken, $app);
        };

        self::assertNotNull($use(['articles.edit', 'billing.pay']));
        self::assertTrue(\can('articles.edit'));
        self::assertFalse(\can('articles.delete'));
        self::assertFalse(\can('billing.pay'));
        self::assertNotNull($use(['*']));
        self::assertTrue(\can('articles.delete'));
        self::assertFalse(\can('billing.pay'));

        $this->database->updateRows('users', ['status_id' => \allowed('users.status_id')->id('permanent_banned')], ['id' => $owner]);
        self::assertNull($use(['*']));
        self::assertNull($app->user);
    }

    private function keysOf(int $person): ApiKeyAdmin
    {
        return $this->manager()->apiKeys(PermissionActor::person($this->load($person)));
    }
}
