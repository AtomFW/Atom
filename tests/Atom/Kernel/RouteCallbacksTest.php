<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use Atom\Atom;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Permission\RequirePermission;
use Atom\Router;
use Atom\View;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Functions as routes: parts of the address as parameters, `before`, `after`, `view()`, `redirect()`, `match()`, `fallback()` and `files()`.
 */
final class RouteCallbacksTest extends TestCase
{
    use TestApplication;

    private Router $router;
    private string $rootBefore = '';

    protected function setUp(): void
    {
        $this->rootBefore = Atom::$ROOT_DIR;
        $this->router = $this->startApplication(null)->router;
    }

    protected function tearDown(): void
    {
        Atom::$ROOT_DIR = $this->rootBefore;
    }

    public function testPartsOfTheAddressAreParameters(): void
    {
        $this->router->get('/offer/{id}/{size}', static fn(OfferSize $size, Request $request, int $id, Atom $app, string $more = 'x'): array
            => [$size->name, $id, $request->getUrl(), $app === Atom::$app, $more]);

        self::assertSame([200, ['Big', 7, '/offer/7/b', true, 'x']], $this->answer('GET', '/offer/7/b'));
        self::assertSame(404, $this->answer('GET', '/offer/seven/b')[0], 'A text is not a number.');
        self::assertSame(404, $this->answer('GET', '/offer/7/unknown')[0], 'There is no such size.');
    }

    public function testOldFunctionsStillGetRequestAndResponse(): void
    {
        $this->router->get('/a/{id}', static fn($request, $response): array => [$request instanceof Request, $response instanceof Response]);
        $this->router->get('/b', static fn(): array => \array_map(\get_debug_type(...), \func_get_args()));
        $this->router->get('/c/{id}', static fn(Request $a, Response $b): array => [$a->getRouteParam('id')]);
        $this->router->get('/d', new class {
            public function __invoke(Request $request): string
            {
                return 'object ' . $request->getUrl();
            }
        });

        self::assertSame([true, true], $this->answer('GET', '/a/1')[1]);
        self::assertSame([Request::class, Response::class], $this->answer('GET', '/b')[1]);
        self::assertSame(['5'], $this->answer('GET', '/c/5')[1]);
        self::assertSame('object /d', $this->answer('GET', '/d')[1]);
    }

    public function testLanguageWithoutTheModuleIsThatOfTheApplication(): void
    {
        $this->router = $this->startApplication(null, ['app' => ['debug' => false, 'locale' => 'pl']])->router;
        $this->router->get('/', static fn(Request $request): string => $request->getLocale());

        self::assertSame('pl', $this->answer('GET', '/')[1]);
    }

    public function testParameterThatCannotBeFilledIsAMistake(): void
    {
        $this->router->get('/a', static fn(int $id): int => $id);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs $id, but the address has no {id}');
        $this->router->resolve(Request::fromRequest('GET', '/a'), Response::createIsolated());
    }

    public function testFunctionsOfAGroupAreAroundThoseOfTheRoute(): void
    {
        $calls = [];
        $note = static function (string $name) use (&$calls): \Closure {
            return static function () use ($name, &$calls): void {
                $calls[] = $name;
            };
        };
        $this->router->group('/shop', static function (Router $router) use ($note, &$calls): void {
            $router->get('/{id}', static function (int $id) use (&$calls): string {
                $calls[] = "route {$id}";
                return 'text';
            }, ['before' => [$note('inner 1'), $note('inner 2')], 'after' => static fn(string $text): string => "{$text} inner"]);
        }, ['before' => $note('group'), 'after' => static fn(string $text, Request $request): string => "{$text} group " . $request->getUrl()]);
        $this->router->get('/other', static fn(): string => 'other');

        self::assertSame('text inner group /shop/3', $this->answer('GET', '/shop/3')[1]);
        self::assertSame(['group', 'inner 1', 'inner 2', 'route 3'], $calls);
        self::assertSame('other', $this->answer('GET', '/other')[1]);
        self::assertCount(4, $calls, 'A route outside the group is not affected.');
    }

    /**
     * @return iterable<string, array{\Closure(Router): void}>
     */
    public static function guardedRoutes(): iterable
    {
        yield 'function' => [static fn(Router $router) => $router->get('/x', static fn(): string => 'secret')];
        yield 'view' => [static fn(Router $router) => $router->view('/x', 'secret')];
        yield 'name of a view' => [static fn(Router $router) => $router->get('/x', 'secret')];
        yield 'controller' => [static fn(Router $router) => $router->get('/x', [SecretController::class, 'show'])];
        yield 'events' => [static fn(Router $router) => $router->sse('/x', static fn(): string => 'secret')];
        yield 'redirect' => [static fn(Router $router) => $router->redirect('/x', '/secret')];
        yield 'fallback' => [static fn(Router $router) => $router->fallback(static fn(): string => 'secret')];
        yield 'group inside' => [static fn(Router $router) => $router->group('', static fn(Router $inner) => $inner->get('/x', static fn(): string => 'secret'))];
        yield 'match' => [static fn(Router $router) => $router->match(['GET', 'post'], '/x', static fn(): string => 'secret')];
        yield 'any' => [static fn(Router $router) => $router->any('/x', static fn(): string => 'secret')];
    }

    /**
     * @param \Closure(Router): void $add
     */
    #[DataProvider('guardedRoutes')]
    public function testBeforeOfAGroupStopsEveryKindOfRoute(\Closure $add): void
    {
        $this->router->group('/area', $add, ['before' => static function (Response $response): string {
            $response->statusCode(403);
            return 'stopped';
        }]);

        self::assertSame([403, 'stopped'], $this->answer('GET', '/area/x'));
        self::assertSame(403, $this->answer('HEAD', '/area/x')[0]);
    }

    public function testBeforeMayRefuseWithAnException(): void
    {
        $this->router->get('/x', static fn(): string => 'secret', ['before' => static fn() => throw new ForbiddenException()]);

        self::assertSame(403, $this->answer('GET', '/x')[0]);
    }

    public function testPermissionOfAFunctionBeforeIsNeeded(): void
    {
        $this->router->get('/x', static fn(): string => 'secret', ['before' => #[RequirePermission('shop.see')] static fn(): null => null]);
        $this->router->view('/y', 'secret', #[RequirePermission('shop.edit')] static fn(): array => []);

        $routes = \array_column($this->router->review(), null, 'address');
        self::assertSame(['shop.see'], $routes['/x']['access']->permissions);
        self::assertSame(['shop.edit'], $routes['/y']['access']->permissions);
        self::assertSame('view secret', $routes['/y']['runs']);
        self::assertContains($this->answer('GET', '/x')[0], [401, 403]);
    }

    public function testMisspeltOrWrongHookIsRefused(): void
    {
        foreach ([['befor' => static fn(): null => null], ['before' => 'noSuchFunction'], ['before' => [static fn(): null => null, 5]]] as $options) {
            try {
                $this->router->get('/x', static fn(): string => '', $options);
                self::fail('Accepted ' . \json_encode(\array_keys($options)));
            } catch (InvalidArgumentException) {
                self::assertSame(404, $this->answer('GET', '/x')[0]);
            }
        }
    }

    public function testViewWithValuesFromAFunction(): void
    {
        Atom::$ROOT_DIR = $this->appDirectory;
        Atom::$app->view = new View();
        \mkdir($this->appDirectory . '/resources/Views/Layouts', recursive: true);
        \file_put_contents($this->appDirectory . '/resources/Views/offer.runner.php', "@extends('Layouts.shop')\n<b>{{ \$name }}</b>{{id}}");
        \file_put_contents($this->appDirectory . '/resources/Views/Layouts/shop.runner.php', '<body>{{content}}</body>');
        $this->router->view('/offer/{id}', 'offer', static fn(int $id): array|string => $id > 9 ? 'nothing' : ['id' => $id, 'name' => '<i>']);
        $this->router->view('/fixed', 'offer', ['id' => 1, 'name' => 'n']);

        self::assertSame('<body><b>&lt;i&gt;</b>5</body>', $this->answer('GET', '/offer/5')[1]);
        self::assertSame('nothing', $this->answer('GET', '/offer/10')[1]);
        self::assertSame('<body><b>n</b>1</body>', $this->answer('GET', '/fixed')[1]);
    }

    public function testRedirectLeadsElsewhereOnlyWhenTheRouteSaysSo(): void
    {
        $this->router->redirect('/docs/{page}', 'https://docs.example/{page}');
        $this->router->redirect('/old/{a:.*}/to/{b:.+}', '/{a}/{b}');
        $this->router->get('/next', static function (Request $request, Response $response): string {
            $response->redirect((string) $request->input('next'));

            return '';
        });

        self::assertSame('https://docs.example/start', $this->send('GET', '/docs/start')[2]->getHeader('Location'));
        self::assertSame('/x/evil.example', $this->send('GET', '/old/x/to/evil.example')[2]->getHeader('Location'));
        foreach (['/old//to/evil.example', '/next?next=//evil.example', '/next?next=https://evil.example/'] as $address) {
            [$status, , $response] = $this->send('GET', $address);
            self::assertSame([400, null], [$status, $response->getHeader('Location')], $address);
        }
        self::assertSame('/cart', $this->send('GET', '/next?next=/cart')[2]->getHeader('Location'));
    }

    public function testRedirectKeepsPartsOfTheAddress(): void
    {
        $this->router->redirect('/product/{id}/{name:.+}', '/shop/{id}?name={name}', 301);
        [$status, , $response] = $this->send('GET', '/product/5/a&b=c/d');

        self::assertSame(301, $status);
        self::assertSame('/shop/5?name=a%26b%3Dc%2Fd', $response->getHeader('Location'));
        self::assertTrue($this->router->review()[0]['access']->isPublic);
        $this->expectException(InvalidArgumentException::class);
        $this->router->redirect('/a', '/b', 200);
    }

    public function testFallbackOfTheMostExactGroupAnswers(): void
    {
        $this->router->get('/known', static fn(): string => 'known');
        $this->router->fallback(static fn(Request $request): string => 'no page ' . $request->getUrl());
        $this->router->group('/shop', static fn(Router $router) => $router->fallback(static function (Response $response): ?string {
            $response->statusCode(410);
            return 'no product';
        }));
        $this->router->group('/none', static fn(Router $router) => $router->fallback(static fn(): null => null));

        self::assertSame([404, 'no page /x'], $this->answer('GET', '/x'));
        self::assertSame([410, 'no product'], $this->answer('GET', '/shop/x/y'));
        self::assertSame([404, 'no page /shopping'], $this->answer('GET', '/shopping'));
        self::assertSame(404, $this->answer('GET', '/none/x')[0]);
        self::assertSame([200, 'known'], $this->answer('GET', '/known'));
        self::assertSame(405, $this->answer('POST', '/known')[0], 'A wrong method is not a missing page.');
        self::assertSame('NOT_FOUND', $this->send('GET', '/atpi/x')[1]['error']['code'] ?? 'NOT_FOUND');
        self::assertNotSame('no page /atpi/x', $this->answer('GET', '/atpi/x')[1], 'ATPI keeps its own answers.');
    }

    public function testRoutesFromFiles(): void
    {
        $directory = $this->appDirectory . '/route';
        \mkdir($directory);
        \file_put_contents("{$directory}/b.php", '<?php return static function (Atom\Router $router): void { $router->get("/file", static fn(): string => "b"); };');
        \file_put_contents("{$directory}/a.php", '<?php return static function (Atom\Router $router): void { $router->get("/file", static fn(): string => "a"); };');
        $this->router->files($directory)->files($directory . '/missing');

        self::assertSame('b', $this->answer('GET', '/file')[1], 'Files are read in the order of their names.');
        \file_put_contents("{$directory}/c.php", '<?php return 1;');
        $this->expectException(LogicException::class);
        $this->router->files($directory);
    }

    /**
     * @return array{int, mixed}
     */
    private function answer(string $method, string $address): array
    {
        return \array_slice($this->send($method, $address), 0, 2);
    }
}

enum OfferSize: string
{
    case Big = 'b';
    case Small = 's';
}

final class SecretController extends \Atom\Controller
{
    public function show(): string
    {
        return 'secret';
    }
}
