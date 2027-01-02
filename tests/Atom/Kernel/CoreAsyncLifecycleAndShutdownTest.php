<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use Atom\Async\OpenSwooleServer;
use Atom\Async\RuntimeDetector;
use Atom\Atom;
use Atom\Config\Config;
use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

final class CoreAsyncLifecycleAndShutdownTest extends TestCase
{
    private string $sandboxRoot;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        $this->sandboxRoot = \dirname(__DIR__, 3) . '/runtime/temp/core_async_lifecycle_' . \uniqid();
        \mkdir($this->sandboxRoot . '/config', 0777, true);
        \mkdir($this->sandboxRoot . '/resources/css', 0777, true);
        \mkdir($this->sandboxRoot . '/resources/js', 0777, true);
        \mkdir($this->sandboxRoot . '/storage/assets/css', 0777, true);
        \mkdir($this->sandboxRoot . '/storage/assets/js', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/log', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/cache', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/temp', 0777, true);

        if (isset(Atom::$app)) {
            $this->previousApp = Atom::$app;
        }

        $this->writeSandboxConfigs();
    }

    protected function tearDown(): void
    {
        if ($this->previousApp instanceof Atom) {
            Atom::$app = $this->previousApp;
        }

        $ref = new ReflectionClass(Config::class);
        $fromProp = $ref->getProperty('from');
        $fromProp->setValue(null, []);

        unset($_ENV['APP_MICROSERVICE'], $_ENV['OPENSWOOLE_ON']);

        if (\is_dir($this->sandboxRoot)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->sandboxRoot, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->sandboxRoot);
        }
    }

    private function writeSandboxConfigs(): void
    {
        $configs = [
            'app' => [
                'name' => 'AtomOpenSwooleApp',
                'env' => 'test',
                'debug' => true,
                'uri' => 'http://localhost',
                'timezone' => 'UTC',
                'toTimezone' => 'UTC',
                'datetimeFormat' => 'Y-m-d H:i',
                'dateFormat' => 'Y-m-d',
                'timeFormat' => 'H:i',
                'locale' => 'pl',
                'fallbackLocale' => 'en',
                'atomRole' => 'website',
                'noDB' => true,
                'browserDetector' => false,
                'connectionInformation' => ['on' => false, 'extension' => false],
                'botDetection' => ['on' => false, 'extension' => false],
                'dom' => ['on' => false],
                'shrink' => [
                    'on' => false,
                    'autoMinify' => false,
                    'singleFile' => false,
                    'autoMapResources' => false,
                    'onlyRootDir' => false,
                    'rootCssDirName' => 'global',
                    'rootJsDirName' => 'global',
                    'cssSingleFileName' => 'main',
                    'jsSingleFileName' => 'main',
                ],
                'head' => ['on' => false, 'description' => 'Test'],
                'scheme' => ['on' => false, 'automaticallyFreeMemory' => true],
                'webManifest' => ['on' => false, 'autoSave' => false, 'colorTheme' => '#000', 'backgroundColor' => '#000'],
                'connectionSaving' => ['on' => false],
                'actionEventSaving' => ['on' => false],
                'autoMigrate' => ['on' => false],
                'stateless' => [
                    'on' => true,
                    'runtimeEngine' => 'openswoole',
                    'openswoole' => [
                        'on' => true,
                        'host' => '127.0.0.1',
                        'port' => 9505,
                        'pidFile' => $this->sandboxRoot . '/runtime/temp/openswoole.pid',
                    ],
                    'microservice' => ['on' => true],
                ],
            ],
            'database' => [
                'noDB' => true,
                'default' => 'mysql',
                'choices' => ['mysql' => ['driver' => 'mysql', 'dsn' => 'mysql:host=invalid', 'prefix' => '']],
            ],
            'cache' => [
                'prefix' => 'test_',
                'default' => 'file',
                'choices' => ['file' => ['driver' => 'file', 'path' => $this->sandboxRoot . '/runtime/cache']],
            ],
            'session' => [
                'default' => 'file',
                'newSessionWhenLogin' => true,
                'choices' => ['file' => ['driver' => 'file', 'sessionName' => 'ATOM_TEST', 'lifetime' => 3600]],
            ],
            'mail' => ['default' => 'smtp', 'choices' => ['smtp' => ['driver' => 'smtp']]],
            'auth' => ['default' => ['provider' => 'user'], 'provider' => ['user' => ['driver' => 'native', 'model' => 'App\\Models\\User']]],
            'filesystem' => ['default' => 'local', 'choices' => ['local' => ['driver' => 'local']]],
            'modul' => ['enabled' => ['NameGenerator' => ['on' => true]], 'required' => ['NameGenerator']],
            'logger' => [
                'default' => 'log',
                'choices' => ['log' => ['driver' => 'log', 'path' => $this->sandboxRoot . '/runtime/log/']],
                'globalErrors' => ['on' => false, 'captureFatalShutdown' => false],
                'traceEvents' => ['on' => true],
            ],
            'cluster' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'oauth' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'exchange' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'mcp' => ['on' => false, 'default' => 'http', 'choices' => ['http' => ['driver' => 'http']]],
            'profiler' => ['on' => false, 'default' => 'visual', 'choices' => ['visual' => ['driver' => 'visual']]],
            'inspector' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'async' => ['on' => true, 'default' => 'openswoole', 'choices' => ['openswoole' => ['driver' => 'openswoole']]],
            'uid' => ['on' => true, 'default' => 'uuid7', 'choices' => ['uuid7' => ['driver' => 'uuid7']]],
            'cron' => ['on' => true, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'atpi' => ['on' => true, 'prefix' => '/atpi', 'strictFormat' => true],
            'updater' => ['on' => true, 'default' => 'local', 'choices' => ['local' => ['driver' => 'local']], 'endpoint' => ['on' => false]],
        ];

        foreach ($configs as $name => $data) {
            $exported = \var_export($data, true);
            \file_put_contents($this->sandboxRoot . "/config/{$name}.php", "<?php\ndeclare(strict_types=1);\nreturn {$exported};\n");
        }

        \file_put_contents($this->sandboxRoot . '/.env', "APP_ENV=test\nAPP_MICROSERVICE=true\nOPENSWOOLE_ON=true\n");
    }

    public function testOpenSwooleBridgeSendsResponseToClientBeforeDrainingAfterResponseQueue(): void
    {
        $app = new Atom($this->sandboxRoot);

        self::assertTrue($app->runtime->isOpenSwooleMode());
        self::assertTrue($app->runtime->canReturnResponseAndContinue());
        self::assertFalse($app->response->emitsNativeHeaders());

        $events = [];

        $app->router->get('/api/fast', static function (Request $req, Response $res) use ($app, &$events): string {
            $events[] = 'controller_run';
            $res->statusCode(201);
            $res->setHeader('X-Powered-By', 'Atom-OpenSwoole');

            $app->beforeResponse(static function () use (&$events): void {
                $events[] = 'before_response_task';
            });

            $app->afterResponse(static function () use (&$events): void {
                $events[] = 'after_response_heavy_audit';
            });

            return '{"ok":true,"user":"' . (string) ($req->getQueryParams()['u'] ?? '') . '"}';
        });

        $app->on(Atom::EVENT_AFTER_RESPONSE, static function () use (&$events): void {
            $events[] = 'event_after_response';
        });

        $mockRawRequest = new class {
            /** @var array<string, mixed> */
            public array $server = ['request_method' => 'GET', 'request_uri' => '/api/fast'];
            /** @var array<string, string> */
            public array $header = ['host' => 'localhost:9505', 'accept' => 'application/json'];
            /** @var array<string, mixed> */
            public array $get = ['u' => 'timonix'];
            /** @var array<string, mixed> */
            public array $post = [];
            /** @var array<string, mixed> */
            public array $cookie = [];
            /** @var array<string, mixed> */
            public array $files = [];

            public function rawContent(): string
            {
                return '';
            }
        };

        $mockRawResponse = new class ($events) {
            public int $emittedStatus = 200;
            /** @var array<string, string> */
            public array $emittedHeaders = [];
            public string $emittedBody = '';
            /** @var list<string> */
            private array $timeline;

            /**
             * @param list<string> $timeline
             */
            public function __construct(array &$timeline)
            {
                $this->timeline = &$timeline;
            }

            public function status(int $code): void
            {
                $this->emittedStatus = $code;
            }

            public function header(string $key, string $val): void
            {
                $this->emittedHeaders[$key] = $val;
            }

            public function end(string $body): void
            {
                $this->emittedBody = $body;
                $this->timeline[] = 'client_received_response_end';
            }
        };

        $bridge = $app->createOpenSwooleServer();
        $summary = $bridge->configurationSummary();
        self::assertTrue($summary['preferOpenSwoole']);
        self::assertSame(9505, $summary['port']);

        $body = $bridge->dispatchRequest($mockRawRequest, $mockRawResponse);

        self::assertSame('{"ok":true,"user":"timonix"}', $body);
        self::assertSame(201, $mockRawResponse->emittedStatus);
        self::assertSame('Atom-OpenSwoole', $mockRawResponse->emittedHeaders['X-Powered-By']);

        // Crucial proof: `client_received_response_end` happened BEFORE `after_response_heavy_audit`!
        self::assertSame([
            'controller_run',
            'before_response_task',
            'client_received_response_end',
            'after_response_heavy_audit',
            'event_after_response',
        ], $events);
    }

    /**
     * OpenSwoole sends 200 instead of a code it does not know, unless it gets a description as well.
     */
    #[DataProvider('statusesWithDescriptions')]
    public function testOpenSwooleBridgeSendsStatusWithDescription(int $status, string $description): void
    {
        $app = new Atom($this->sandboxRoot);
        $app->router->get('/status', static function (Request $request, Response $response) use ($status): string {
            $response->statusCode($status);

            return '';
        });

        $rawRequest = new class {
            /** @var array<string, mixed> */
            public array $server = ['request_method' => 'GET', 'request_uri' => '/status'];
            /** @var array<string, string> */
            public array $header = ['host' => 'localhost:9505'];
        };
        $rawResponse = new class {
            /** @var list<int|string> */
            public array $sent = [];

            public function status(int $code, string $reason = ''): void
            {
                $this->sent = [$code, $reason];
            }

            public function header(string $key, string $val): void
            {
            }

            public function end(string $body): void
            {
            }
        };

        $app->createOpenSwooleServer()->dispatchRequest($rawRequest, $rawResponse);

        self::assertSame([$status, $description], $rawResponse->sent);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function statusesWithDescriptions(): iterable
    {
        yield 'known to OpenSwoole' => [404, HttpStatus::NotFound->reasonPhrase()];
        yield 'permanent redirect' => [308, HttpStatus::from(308)->reasonPhrase()];
        yield 'too early' => [425, HttpStatus::from(425)->reasonPhrase()];
        yield 'not a standard code' => [444, 'Status 444'];
    }

    public function testCoreShutdownHandlerDrainsRemainingQueuedTasksAndFiresShutdownEvent(): void
    {
        $fpmRuntime = RuntimeDetector::detect(
            appConfig: ['stateless' => ['runtimeEngine' => 'fpm']],
            asyncConfig: [],
            sapiOverride: 'fpm-fcgi',
            availableFunctionsOverride: ['fastcgi_finish_request'],
            loadedExtensionsOverride: [],
            inCoroutineOverride: false,
        );

        $app = new Atom($this->sandboxRoot, $fpmRuntime);

        $sequence = [];
        $app->afterResponse(static function () use (&$sequence): void {
            $sequence[] = 'drained_in_shutdown';
        });
        $app->on(Atom::EVENT_SHUTDOWN, static function () use (&$sequence): void {
            $sequence[] = 'shutdown_listener_fired';
        });

        self::assertSame(1, $app->asyncQueue->pendingCount());

        $app->executeShutdownHandler();
        // Calling a second time is idempotent
        $app->executeShutdownHandler();

        self::assertSame(0, $app->asyncQueue->pendingCount());
        self::assertSame(['drained_in_shutdown', 'shutdown_listener_fired'], $sequence);
    }
}
