<?php

declare(strict_types=1);

namespace Tests\Atom\Permission;

use Atom\AllowedValue\AllowedList;
use Atom\AllowedValue\AllowedValue;
use Atom\Atom;
use Atom\Atpi\Atpi;
use Atom\Controller;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\T4LOG;
use Atom\Permission\AssignedRole;
use Atom\Permission\ConfigPermissionSource;
use Atom\Permission\Permissions;
use Atom\Permission\PermissionSheet;
use Atom\Permission\PermissionSourceInterface;
use Atom\Permission\RequirePermission;
use Atom\Permission\RoleBook;
use Atom\Router;
use Atom\User\UserModel;
use InvalidArgumentException;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Tests\Atom\Kernel\CompleteApplication;

/**
 * Questions about people, rules of the application and protected routes.
 */
final class PermissionAccessTest extends TestCase
{
    private string $logDirectory;
    private Atom $app;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        $this->logDirectory = \dirname(__DIR__, 3) . '/runtime/temp/permission_' . \bin2hex(\random_bytes(4));
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;

        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = new T4LOG(['logRootDir' => $this->logDirectory . '/']);
        $app->router = new Router(Request::create(), Response::createIsolated());
        $app->atpi = new Atpi($app->router, null, null, null, ['on' => true, 'prefix' => 'atpi']);
        $app->permissions = Permissions::forApplication($app, [
            'roles' => [
                'guest' => ['allow' => ['articles.view']],
                'user' => ['inherits' => ['guest'], 'allow' => ['comments.add']],
                'editor' => ['allow' => ['articles.*'], 'deny' => ['articles.delete']],
            ],
        ]);
        $this->app = CompleteApplication::of($app);
        Atom::$app = $app;
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
        \array_map(\unlink(...), \glob($this->logDirectory . '/{,dev/}*.*', \GLOB_BRACE) ?: []);
        foreach ([$this->logDirectory . '/dev', $this->logDirectory] as $directory) {
            if (\is_dir($directory)) {
                \rmdir($directory);
            }
        }
    }

    public function testGuestAndSignedInPersonHaveTheirRoles(): void
    {
        self::assertTrue($this->app->permissions->can('articles.view'));
        self::assertFalse(\can('comments.add'));

        $this->app->user = new PermissionTestUser(['editor']);
        self::assertTrue(\can('comments.add'));
        self::assertTrue($this->app->permissions->can('articles.edit'));
        self::assertFalse($this->app->permissions->can('articles.delete'));

        $mine = $this->app->permissions->current();
        self::assertTrue($mine->hasRole('guest'));
        self::assertFalse($mine->hasRole('super_admin'));
        self::assertTrue($mine->canAny(['articles.delete', 'articles.edit']));
        self::assertFalse($mine->canAll(['articles.delete', 'articles.edit']));
        self::assertTrue($mine->cannot('users.edit'));
        self::assertSame(['articles.edit' => true, 'articles.delete' => false], $mine->answers(['articles.edit', 'articles.delete']));
        self::assertFalse($this->app->permissions->of(null)->can('comments.add'));
    }

    public function testEmptyListIsNotAPermission(): void
    {
        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        $this->app->permissions->current()->canAll([]);
    }

    public function testMainRoleComesFromTheDictionary(): void
    {
        $list = new AllowedList('users.role_id', [
            new AllowedValue(53, 'users.role_id', 'editor', 'Redaktor'),
            new AllowedValue(54, 'users.role_id', 'old', 'Dawna rola', isActive: false),
        ]);
        $source = new ConfigPermissionSource(new RoleBook(['editor' => []]), static fn(): AllowedList => $list);
        $user = new PermissionTestUser(null);
        $user->roleId = 53;
        self::assertSame(['editor', 'user'], $source->rolesOf($user));
        $user->roleId = 999;
        self::assertSame(['user'], $source->rolesOf($user));
        $user->roleId = 54;
        self::assertSame(['user'], $source->rolesOf($user), 'A switched off role gives nothing.');
        self::assertSame(['guest'], $source->rolesOf(null));
    }

    public function testRuleOfTheApplicationDecidesBetweenRefusalAndRoles(): void
    {
        $permissions = $this->app->permissions;
        $isAuthor = static fn(?UserModel $user, mixed $about, string $in): ?bool => match (true) {
            $in === 'closed' => false,
            $user instanceof PermissionTestUser && $about === $user->id => true,
            default => null,
        };
        $permissions->rule('articles.edit', $isAuthor)->rule('articles.delete', $isAuthor);
        $author = new PermissionTestUser([]);

        self::assertTrue($permissions->of($author)->can('articles.edit', $author->id));
        self::assertFalse($permissions->of($author)->can('articles.edit', 8));
        self::assertFalse($permissions->of($author)->can('articles.edit'));
        self::assertTrue($permissions->of($author)->can('articles.delete', $author->id));

        $editor = new PermissionTestUser(['editor']);
        self::assertTrue($permissions->of($editor)->can('articles.edit', 8));
        self::assertFalse($permissions->of($editor)->can('articles.edit', $editor->id, 'closed'));
        self::assertFalse($permissions->of($editor)->can('articles.delete', $editor->id), 'A refusal of a role is stronger.');
        self::assertTrue($permissions->of(new PermissionTestUser(['super_admin']))->can('articles.edit', 8, 'closed'));
    }

    public function testMistakesInRulesAreLoud(): void
    {
        $this->app->permissions->rule('articles.edit', static fn(): string => 'yes');
        try {
            $this->app->permissions->can('articles.edit');
            self::fail('A rule must not answer with a text.');
        } catch (LogicException $e) {
            self::assertStringContainsString('true, false or null', $e->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->app->permissions->rule('articles.edit', static fn(): bool => true);
    }

    public function testUnknownPermissionIsAMistakeWhenTheListIsGiven(): void
    {
        $permissions = Permissions::forApplication($this->app, ['permissions' => ['articles.edit' => '']]);
        self::assertFalse($permissions->can('articles.edit'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('articles.edti');
        $permissions->can('articles.edti');
    }

    public function testSourceIsAskedOncePerPersonAndAgainWhenSomethingEnds(): void
    {
        $source = new class implements PermissionSourceInterface {
            public int $asked = 0;
            public ?int $until = null;

            #[Override]
            public function sheetOf(?UserModel $user): PermissionSheet
            {
                $this->asked++;

                return new PermissionSheet($this->book(), [new AssignedRole('mod', expiresAt: $this->until)]);
            }

            #[Override]
            public function book(): RoleBook
            {
                return new RoleBook(['mod' => ['allow' => ['posts.hide']]]);
            }
        };
        $permissions = $this->app->permissions->useSource($source);
        $user = new PermissionTestUser([]);
        for ($i = 0; $i < 600; $i++) {
            self::assertTrue($permissions->of($user)->can('posts.hide', in: "forum:{$i}"));
        }
        self::assertSame(1, $source->asked);
        self::assertTrue($permissions->of(new PermissionTestUser([]))->can('posts.hide'));
        self::assertSame(2, $source->asked);

        $source->until = \time() + 2;
        $permissions->forget();
        self::assertTrue($permissions->of($user)->can('posts.hide'));
        \usleep(2_100_000);
        self::assertFalse($permissions->of($user)->can('posts.hide'));
        self::assertSame(3, $source->asked);
    }

    public function testSourceThatFailsNeverGivesAccess(): void
    {
        $this->app->permissions->useSource(new class implements PermissionSourceInterface {
            #[Override]
            public function sheetOf(?UserModel $user): PermissionSheet
            {
                throw new RuntimeException('The database does not answer.');
            }

            #[Override]
            public function book(): RoleBook
            {
                return new RoleBook();
            }
        });
        $this->app->router->get('/view', static fn(): string => 'secret', ['permission' => 'articles.view']);

        self::assertSame([500, false], $this->ask('GET', '/view'));
    }

    /**
     * @return iterable<string, array{string, string, list<string>, int}>
     */
    public static function visits(): iterable
    {
        yield 'open route' => ['GET', '/open', [], 200];
        yield 'permission of the route' => ['GET', '/articles/7', ['editor'], 200];
        yield 'missing permission' => ['GET', '/articles/7', [], 403];
        yield 'HEAD is protected like GET' => ['HEAD', '/articles/7', [], 403];
        yield 'group' => ['GET', '/admin/list', [], 403];
        yield 'group needs all' => ['GET', '/admin/list', ['editor'], 403];
        yield 'super role' => ['GET', '/admin/list', ['super_admin'], 200];
        yield 'nested group' => ['GET', '/admin/deep/list', ['editor'], 403];
        yield 'after the group' => ['GET', '/after', [], 200];
        yield 'attribute of a method' => ['GET', '/controller/edit', [], 403];
        yield 'attribute of a method, allowed' => ['GET', '/controller/edit', ['editor'], 200];
        yield 'attribute of a parent method' => ['GET', '/controller/overridden', [], 403];
        yield 'attribute of a parent class' => ['GET', '/controller/plain', [], 200];
        yield 'attribute of a function' => ['GET', '/closure', [], 403];
        yield 'attribute of an invokable object' => ['GET', '/invokable', [], 403];
        yield 'view' => ['GET', '/a-view', [], 403];
        yield 'stream' => ['GET', '/stream', [], 403];
        yield 'stream with an attribute' => ['GET', '/stream-attribute', [], 403];
        yield 'API' => ['GET', '/atpi/v1/items', [], 403];
        yield 'API, allowed' => ['GET', '/atpi/v1/items', ['editor'], 200];
        yield 'API method with one more' => ['DELETE', '/atpi/v1/items', ['editor'], 403];
        yield 'API preflight' => ['OPTIONS', '/atpi/v1/items', [], 204];
        yield 'API stream' => ['GET', '/atpi/v1/stream', [], 403];
        yield 'API after the group' => ['GET', '/atpi/open', [], 200];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('visits')]
    public function testRouteChecksPermissions(string $method, string $address, array $roles, int $status): void
    {
        $router = $this->app->router;
        $text = static fn(): string => 'secret';
        $router->get('/open', $text);
        $router->get('/articles/{id:\d+}', $text, ['permission' => 'articles.edit']);
        $router->group('/admin', static function (Router $router) use ($text): void {
            $router->get('/list', $text, ['permission' => 'articles.edit']);
            $router->group('/deep', static fn(Router $router) => $router->get('/list', $text), ['permission' => ['articles.edit']]);
        }, ['permission' => 'admin.enter']);
        $router->get('/after', $text);
        foreach (['edit', 'overridden', 'plain'] as $action) {
            $router->get("/controller/{$action}", [PermissionTestController::class, $action]);
        }
        $router->get('/closure', #[RequirePermission('articles.edit')] static fn(): string => 'secret');
        $router->get('/invokable', new #[RequirePermission('articles.edit')] class {
            public function __invoke(): string
            {
                return 'secret';
            }
        });
        $router->get('/a-view', 'some-view', ['permission' => 'articles.edit']);
        $router->sse('/stream', static fn(): string => 'secret', permission: 'articles.edit');
        $router->sse('/stream-attribute', #[RequirePermission('articles.edit')] static fn(): string => 'secret');
        $this->app->atpi->versionGroup('v1', static function (Atpi $atpi): void {
            $atpi->get('/items', static fn(): array => ['secret']);
            $atpi->delete('/items', static fn(): array => ['secret'], permission: 'articles.delete');
            $atpi->sse('/stream', static fn(): string => 'secret');
        }, permission: 'articles.edit');
        $this->app->atpi->get('/open', static fn(): array => ['secret']);

        $this->app->user = $roles === [] ? null : new PermissionTestUser($roles);
        [$answer, $isShown] = $this->ask($method, $address);

        self::assertSame($status, $answer);
        self::assertSame($status === 200, $isShown);
    }

    public function testRouteRegisteredAgainLosesTheOldPermission(): void
    {
        $this->app->router->get('/x', static fn(): string => 'secret', ['permission' => 'articles.edit']);
        $this->app->router->get('/x', static fn(): string => 'secret');
        self::assertSame([200, true], $this->ask('GET', '/x'));
    }

    public function testMisspeltOptionOfARouteIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('permision');
        /** @phpstan-ignore argument.type */
        $this->app->router->get('/x', static fn(): string => 'secret', ['permision' => 'articles.edit']);
    }

    public function testRefusalIsLoggedButNotExplainedToTheVisitor(): void
    {
        try {
            $this->app->permissions->authorize('users.edit');
            self::fail('A guest must not edit people.');
        } catch (ForbiddenException $e) {
            self::assertStringNotContainsString('users.edit', $e->getMessage());
        }
        $entries = \implode('', \array_map(\file_get_contents(...), \glob($this->logDirectory . '/{,dev/}*.*', \GLOB_BRACE) ?: []));
        self::assertStringContainsString('users.edit', $entries);
        self::assertStringContainsString('nothing allows it', $entries);
    }

    public function testRouteWithPermissionStaysClosedWithoutThePermissionSystem(): void
    {
        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->router = $this->app->router;
        Atom::$app = $app;
        $app->router->get('/x', static fn(): string => 'secret', ['permission' => 'articles.view']);

        $this->expectException(LogicException::class);
        $app->router->resolve(Request::fromRequest('GET', '/x'), Response::createIsolated());
    }

    /**
     * @return array{int, bool} Status and whether the content was shown
     */
    private function ask(string $method, string $address): array
    {
        $user = $this->app->user;
        $response = Response::createIsolated();
        $content = $this->app->handle(Request::fromRequest($method, $address), $response);
        $this->app->user = $user;

        return [$response->getStatusCode(), \str_contains((string) $content, 'secret')];
    }
}

final class PermissionTestUser extends UserModel
{
    public int $id = 7;
    public int $roleId = 0;

    /**
     * @param list<string>|null $roles
     */
    public function __construct(private readonly ?array $roles) {}

    #[Override]
    public static function tableName(): string
    {
        return 'users';
    }

    #[Override]
    public function getDisplayName(): string
    {
        return 'Test';
    }

    #[Override]
    public function roleNames(): ?array
    {
        return $this->roles;
    }
}

#[RequirePermission('articles.view')]
abstract class PermissionTestParentController extends Controller
{
    #[RequirePermission('articles.edit')]
    public function overridden(): string
    {
        return '';
    }
}

final class PermissionTestController extends PermissionTestParentController
{
    #[RequirePermission('articles.edit')]
    public function edit(): string
    {
        return 'secret';
    }

    #[Override]
    public function overridden(): string
    {
        return 'secret';
    }

    public function plain(): string
    {
        return 'secret';
    }
}
