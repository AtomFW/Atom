<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use ArrayObject;
use Atom\Async\Async;
use Atom\Async\AsyncEventQueue;
use Atom\Async\OpenSwooleServer;
use Atom\Async\RuntimeDetector;
use Atom\Atom;
use Atom\Config\Config;
use Atom\DateTime\DateTime;
use Atom\FileSystem\FileSystem;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\T4LOG;
use Atom\Modules\Modul;
use Atom\Modules\VisitorStats\LogEvent;
use Atom\Modules\VisitorStats\VisitorStats;
use Atom\Router;
use Atom\Server\ServerIdentity;
use Atom\Session\Session;
use Atom\Session\Store\FileSessionStore;
use Atom\Support\DataRegistry;
use Atom\User\Account;
use Atom\User\UserModel;
use Atom\View;
use Fiber;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * One process of a persistent server serves many visitors, who must never see anything of one another.
 */
final class VisitorIsolationTest extends TestCase
{
    private string $directory;
    private Atom $app;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 3) . '/runtime/temp/visitors_' . \bin2hex(\random_bytes(4));
        \mkdir($this->directory . '/sessions', 0777, true);
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;

        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = new T4LOG(['logRootDir' => $this->directory . '/log/']);
        $app->runtime = RuntimeDetector::detect(['stateless' => ['openswoole' => ['on' => true]]], []);
        $app->async = new Async();
        $app->asyncQueue = new AsyncEventQueue(async: $app->async, runtime: $app->runtime, logger: $app->log);
        $app->account = new Account();
        $app->session = new Session();
        $app->data = new DataRegistry(['shop' => ['name' => 'Atom']]);
        $app->view = new View();
        $app->headTag = '<title>Start</title>';
        $app->router = new Router(Request::create(), Response::createIsolated());
        $app->useSessionStore(new FileSessionStore($this->directory . '/sessions'));
        $app->resolveUserWith(static function (Atom $app): void {
            $id = $app->session->get('user');
            $app->user = $id !== null ? self::person((int) $id) : null;
        });
        $this->app = CompleteApplication::of($app);
        Atom::$app = $app;

        $app->router->get('/login/{id}', static function (Request $request) use ($app): string {
            $app->account?->login(self::person((int) $request->getRouteParam('id')));
            return 'ok';
        });
        $app->router->get('/logout', static function () use ($app): string {
            $app->account?->logout();
            return 'ok';
        });
        $app->router->get('/who', static function () use ($app): string {
            return $app->user?->getDisplayName() ?? 'guest';
        });
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
        self::removeDirectory($this->directory);
    }

    public function testLoginOfOnePersonIsNotVisibleToAnother(): void
    {
        [, $anna] = $this->visit('/login/42');
        self::assertSame('guest', $this->visit('/who')[0]);

        [, $bert] = $this->visit('/login/7');
        self::assertSame('user 42', $this->visit('/who', $anna)[0]);
        self::assertSame('user 7', $this->visit('/who', $bert)[0]);
        self::assertSame('guest', $this->visit('/who')[0]);

        $this->visit('/logout', $anna);
        self::assertSame('guest', $this->visit('/who', $anna)[0]);
        self::assertSame('user 7', $this->visit('/who', $bert)[0]);
    }

    public function testServerBridgeForgetsTheVisitorAfterTheRequest(): void
    {
        $bridge = new OpenSwooleServer($this->app);
        $answer = $this->rawResponse();
        $bridge->dispatchRequest((object) ['server' => ['request_method' => 'GET', 'request_uri' => '/login/42']], $answer);

        self::assertSame('ok', $answer->body);
        self::assertCount(1, $answer->cookies);
        self::assertNull($this->app->user);
        self::assertNull($this->app->session->get('user'));

        $next = $this->rawResponse();
        $bridge->dispatchRequest((object) [
            'server' => ['request_method' => 'GET', 'request_uri' => '/who'],
            'cookie' => $answer->cookies,
        ], $next);
        self::assertSame('user 42', $next->body);
    }

    public function testServerSeparatesVisitorsAlsoWhenTheSettingsNameAnotherEngine(): void
    {
        $this->app->runtime = RuntimeDetector::detect(['stateless' => ['runtimeEngine' => 'fpm']], [], 'cli', [], [], false);
        self::assertFalse($this->app->runtime->isPersistentWorker());

        $bridge = new OpenSwooleServer($this->app);
        $login = $this->rawResponse();
        $bridge->dispatchRequest((object) ['server' => ['request_method' => 'GET', 'request_uri' => '/login/42']], $login);
        $next = $this->rawResponse();
        $bridge->dispatchRequest((object) ['server' => ['request_method' => 'GET', 'request_uri' => '/who']], $next);

        self::assertCount(1, $login->cookies);
        self::assertSame('guest', $next->body);
        self::assertTrue($this->app->runtime->isPersistentWorker());
    }

    public function testPageSettingsOfOneVisitorDoNotReachTheNextOne(): void
    {
        $app = $this->app;
        $app->router->get('/account', static function () use ($app): string {
            $app->data->set('visitor.email', 'anna@example.com');
            $app->view->assign('visitor.phone', '123');
            $app->view->title = 'Account of Anna';
            $app->headTag = '';
            $app->layout = 'account';
            return 'ok';
        });
        $app->router->get('/state', static fn(): string => (string) \json_encode([
            $app->data->get('visitor.email'),
            $app->view->data()->get('visitor.phone'),
            $app->view->title,
            $app->headTag,
            $app->layout,
            $app->data->get('shop.name'),
        ]));

        $this->visit('/account');
        self::assertSame([null, null, '', '<title>Start</title>', 'main', 'Atom'], \json_decode($this->visit('/state')[0], true));
    }

    public function testAuditLogNamesThePersonWhoActed(): void
    {
        $app = $this->app;
        $app->config = new ReflectionClass(Config::class)->newInstanceWithoutConstructor();
        DateTime::setMacro();
        $app->datetime = new DateTime();
        $app->server = ServerIdentity::ofProject($this->directory);
        $app->modul = new Modul(['VisitorStats'], new FileSystem(), $app->log);
        $settings = new ReflectionClass(Config::class)->getProperty('from');
        $previous = $settings->getValue();
        $settings->setValue(null, ['app' => ['actionEventSaving' => ['on' => true]], 'session' => []]);
        $actor = static function (): int {
            $class = new ReflectionClass(LogEvent::class);
            $event = atom_module(VisitorStats::class)->events();

            return $class->getProperty('account')->getValue($event) ? 0 : $class->getProperty('idUser')->getValue($event);
        };
        $app->router->get('/actor', static fn(): string => (string) $actor());

        [, $anna] = $this->visit('/login/42');
        try {
            self::assertSame('42', $this->visit('/actor', $anna)[0]);
            self::assertSame('0', $this->visit('/actor')[0]);
        } finally {
            $settings->setValue(null, $previous);
        }
    }

    /**
     * Two coroutines take turns in the middle of their requests, as during a database query.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRequestsServedAtTheSameTimeStaySeparate(): void
    {
        self::defineCoroutines();
        $app = $this->app;
        [, $anna] = $this->visit('/login/42');
        [, $bert] = $this->visit('/login/7');
        $app->closeVisitorScope();
        $app->router->get('/slow/{name}', static function (Request $request, Response $response) use ($app): string {
            $app->data->set('visitor.name', $request->getRouteParam('name'));
            Fiber::suspend();
            return \implode(' ', [
                $app->request->getPath(),
                $app->user?->getDisplayName() ?? 'guest',
                $app->data->get('visitor.name'),
                $app->response === $response ? 'ok' : 'mixed',
            ]);
        });

        $answers = [];
        $fibers = [];
        foreach (['anna' => $anna, 'bert' => $bert, 'guest' => []] as $name => $cookies) {
            $fibers[$name] = new Fiber(function () use ($name, $cookies, &$answers): void {
                $answers[$name] = $this->visit('/slow/' . $name, $cookies)[0];
            });
        }
        \array_walk($fibers, static fn(Fiber $fiber): mixed => $fiber->start());
        \array_walk($fibers, static fn(Fiber $fiber): mixed => $fiber->resume());

        self::assertSame([
            'anna' => '/slow/anna user 42 anna ok',
            'bert' => '/slow/bert user 7 bert ok',
            'guest' => '/slow/guest guest guest ok',
        ], $answers);
        self::assertNull($app->user, 'Nothing is left in the process.');
    }

    /**
     * @param array<string, string> $cookies
     * @return array{string, array<string, string>}
     */
    private function visit(string $path, array $cookies = []): array
    {
        $response = Response::createIsolated();
        $body = $this->app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path], cookies: $cookies),
            $response,
        );
        self::assertSame(200, $response->getStatusCode(), $body);
        foreach ($response->getCookies() as $cookie) {
            $cookies[$cookie['name']] = $cookie['value'];
        }

        return [$body, $cookies];
    }

    private static function person(int $id): UserModel
    {
        $person = new class () extends UserModel {
            public int $id = 0;

            #[\Override]
            public static function tableName(): string
            {
                return 'users';
            }

            #[\Override]
            public static function attributes(): array
            {
                return ['id'];
            }

            #[\Override]
            public function getDisplayName(): string
            {
                return 'user ' . $this->id;
            }
        };
        $person->id = $id;

        return $person;
    }

    private function rawResponse(): object
    {
        return new class () {
            public string $body = '';

            /** @var array<string, string> */
            public array $cookies = [];

            public function cookie(string $name, string $value): void
            {
                $this->cookies[$name] = $value;
            }

            public function end(string $body): void
            {
                $this->body = $body;
            }
        };
    }

    /**
     * Imitates the coroutine functions of the Swoole extension with fibers of PHP.
     */
    private static function defineCoroutines(): void
    {
        $double = new class () {
            /** @var array<int, ArrayObject<string, mixed>> */
            private static array $contexts = [];

            public static function getCid(): int
            {
                $fiber = Fiber::getCurrent();
                return $fiber !== null ? \spl_object_id($fiber) : -1;
            }

            public static function getPcid(int $id = 0): int
            {
                return -1;
            }

            /**
             * @return ArrayObject<string, mixed>
             */
            public static function getContext(int $id = 0): ArrayObject
            {
                return self::$contexts[$id !== 0 ? $id : self::getCid()] ??= new ArrayObject();
            }
        };
        \class_alias($double::class, 'Swoole\Coroutine');
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (\glob($directory . '/*') ?: [] as $entry) {
            \is_dir($entry) ? self::removeDirectory($entry) : \unlink($entry);
        }
        if (\is_dir($directory)) {
            \rmdir($directory);
        }
    }

    public function testServerWithCertificateTellsTheApplicationAboutHttps(): void
    {
        $app = $this->app;
        $app->router->get('/secure', static fn(): string => $app->request->isSecure() ? 'https' : 'http');
        $request = (object) ['server' => ['request_method' => 'GET', 'request_uri' => '/secure'], 'header' => ['https' => 'on']];

        $plain = $this->rawResponse();
        new OpenSwooleServer($app)->dispatchRequest($request, $plain);
        self::assertSame('http', $plain->body);

        $encrypted = $this->rawResponse();
        $server = new OpenSwooleServer($app, ['sslCertFile' => '/cert.pem', 'sslKeyFile' => '/key.pem']);
        $server->dispatchRequest($request, $encrypted);
        self::assertSame('https', $encrypted->body);
        self::assertTrue($server->configurationSummary()['https']);
    }

    public function testOptionsOfTheServeCommandKeepTheCertificateFromTheConfiguration(): void
    {
        $config = ['stateless' => ['openswoole' => ['on' => true, 'port' => 9501, 'sslCertFile' => '/cert.pem', 'sslKeyFile' => '/key.pem']]];
        $summary = OpenSwooleServer::fromConfig($this->app, $config, ['port' => 9443])->configurationSummary();

        self::assertSame(9443, $summary['port']);
        self::assertTrue($summary['https']);
    }
}
