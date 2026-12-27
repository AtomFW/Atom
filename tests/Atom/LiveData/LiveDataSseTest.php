<?php

declare(strict_types=1);

namespace Tests\Atom\LiveData;

use Atom\Atom;
use Atom\Cache\InMemoryRedisAdapter;
use Atom\Config\Config;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\LiveData\Broker\RedisLiveDataBroker;
use Atom\LiveData\LiveData;
use Atom\LiveData\SseEvent;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

final class LiveDataSseTest extends TestCase
{
    private string $sandboxRoot;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        $this->sandboxRoot = \dirname(__DIR__, 3) . '/runtime/temp/livedata_sse_test_' . \uniqid();
        \mkdir($this->sandboxRoot . '/config', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/log', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/cache', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/temp', 0777, true);

        if (isset(Atom::$app)) {
            $this->previousApp = Atom::$app;
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousApp instanceof Atom) {
            Atom::$app = $this->previousApp;
        }

        $ref = new ReflectionClass(Config::class);
        $ref->getProperty('from')->setValue(null, []);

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

    public function testSseEventWireFormattingAndRedisBrokerLastEventIdCatchUp(): void
    {
        $frame = SseEvent::data("line1\nline2", event: "chat\r\nmsg", id: "10", retry: 2500)->toFrame();
        self::assertSame("id: 10\nevent: chatmsg\nretry: 2500\ndata: line1\ndata: line2\n\n", $frame);

        $broker = new RedisLiveDataBroker(new InMemoryRedisAdapter(), maxEventsPerChannel: 10);
        $live = new LiveData($broker);

        $live->publish('sensors.temp', ['c' => 21.5], 'reading');
        $live->publish('sensors.temp', ['c' => 22.0], 'reading');
        $live->publish('sensors.temp', ['c' => 22.8], 'reading');

        // Client reconnecting with `Last-Event-ID: 1` receives ONLY events #2 and #3!
        $missed = $live->history('sensors.temp', '1');
        self::assertCount(2, $missed);
        self::assertSame('2', $missed[0]->id);
        self::assertSame('3', $missed[1]->id);

        $req = Request::create(server: ['HTTP_ACCEPT' => 'text/event-stream', 'HTTP_LAST_EVENT_ID' => '1']);
        $res = Response::createIsolated();
        $live->subscribe($req, $res, 'sensors.temp', maxDuration: 0, maxEvents: 2);

        self::assertTrue($res->hasStream());
        self::assertStringContainsString('text/event-stream', (string) $res->getHeader('Content-Type'));
        self::assertSame('no', $res->getHeader('X-Accel-Buffering'));

        $renderedSse = LiveData::collectBufferedStream($res);
        self::assertStringContainsString("id: 2\nevent: reading\ndata: {\"c\":22}\n\n", $renderedSse);
        self::assertStringContainsString("id: 3\nevent: reading\ndata: {\"c\":22.8}\n\n", $renderedSse);
        self::assertStringNotContainsString("id: 1\n", $renderedSse);
    }

    public function testAtomCoreInLiveDataRoleStreamsChunksThroughOpenSwooleBridgeAndBlocksHtml(): void
    {
        $this->writeSandboxConfigs('livedata');
        $app = new Atom($this->sandboxRoot);

        self::assertTrue($app->isLiveDataMode());
        self::assertSame('', $app->headTag);

        $app->router->sse('/live/ticker', static function (Request $req, Response $res, LiveData $live): iterable {
            yield SseEvent::data(['btc' => 98000], 'tick', '101');
            yield SseEvent::data(['btc' => 98150], 'tick', '102');
        }, retry: 2000);

        $app->router->get('/live/illegal-html', static fn(): string => '<!doctype html><html><body>Forbidden</body></html>');

        $rawReq = new class {
            /** @var array<string, mixed> */
            public array $server = ['request_method' => 'GET', 'request_uri' => '/live/ticker'];
            /** @var array<string, string> */
            public array $header = ['accept' => 'text/event-stream'];
        };

        $chunks = [];
        $rawRes = new class ($chunks) {
            /** @var list<string> */
            private array $chunks;
            public int $status = 200;
            /** @var array<string, string> */
            public array $headers = [];

            /**
             * @param list<string> $chunks
             */
            public function __construct(array &$chunks)
            {
                $this->chunks = &$chunks;
            }

            public function status(int $code): void
            {
                $this->status = $code;
            }

            public function header(string $k, string $v): void
            {
                $this->headers[$k] = $v;
            }

            public function write(string $chunk): bool
            {
                $this->chunks[] = $chunk;
                return true;
            }

            public function end(string $body = ''): void
            {
                if ($body !== '') {
                    $this->chunks[] = $body;
                }
            }
        };

        $bridge = $app->createOpenSwooleServer();
        $bridge->dispatchRequest($rawReq, $rawRes);

        self::assertSame(200, $rawRes->status);
        self::assertStringContainsString('text/event-stream', $rawRes->headers['Content-Type']);
        self::assertCount(3, $chunks); // retry frame + tick 101 + tick 102
        self::assertSame("retry: 2000\n\n", $chunks[0]);
        self::assertStringContainsString("id: 101\nevent: tick\n", $chunks[1]);

        // Attempting to return HTML in LiveData role converts format violation into an SSE `event: error` frame!
        $badBody = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/live/illegal-html', 'HTTP_ACCEPT' => 'text/event-stream']),
            Response::createIsolated(),
        );
        self::assertStringContainsString("event: error\n", $badBody);
        self::assertStringContainsString('format_violation', $badBody);
        self::assertStringNotContainsString('<!doctype html>', $badBody);
    }

    private function writeSandboxConfigs(string $role): void
    {
        $configs = [
            'app' => [
                'name' => 'AtomLive',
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
                'atomRole' => $role,
                'noDB' => true,
                'browserDetector' => true,
                'connectionInformation' => ['on' => false],
                'botDetection' => ['on' => false],
                'dom' => ['on' => true],
                'shrink' => ['on' => true, 'autoMinify' => false],
                'head' => ['on' => true, 'autoGenerate' => true, 'description' => 'Test'],
                'scheme' => ['on' => true, 'automaticallyFreeMemory' => true],
                'webManifest' => ['on' => true, 'autoSave' => false, 'colorTheme' => '#000', 'backgroundColor' => '#000'],
                'connectionSaving' => ['on' => false],
                'actionEventSaving' => ['on' => false],
                'autoMigrate' => ['on' => false],
                'stateless' => ['on' => true, 'runtimeEngine' => 'openswoole', 'openswoole' => ['on' => true], 'microservice' => ['on' => false]],
            ],
            'database' => ['noDB' => true, 'default' => 'mysql', 'choices' => ['mysql' => ['driver' => 'mysql']]],
            'cache' => ['prefix' => 't_', 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'session' => ['default' => 'file', 'newSessionWhenLogin' => true, 'choices' => ['file' => ['driver' => 'file', 'sessionName' => 'T', 'lifetime' => 3600]]],
            'mail' => ['default' => 'smtp', 'choices' => ['smtp' => ['driver' => 'smtp']]],
            'auth' => ['default' => ['provider' => 'user'], 'provider' => ['user' => ['driver' => 'native', 'model' => 'App\\Models\\User']]],
            'filesystem' => ['default' => 'local', 'choices' => ['local' => ['driver' => 'local']]],
            'modul' => ['enabled' => ['NameGenerator' => ['on' => true]], 'required' => ['NameGenerator']],
            'logger' => ['default' => 'log', 'choices' => ['log' => ['driver' => 'log', 'path' => $this->sandboxRoot . '/runtime/log/']], 'globalErrors' => ['on' => false]],
            'cluster' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'oauth' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'exchange' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'mcp' => ['on' => false, 'default' => 'http', 'choices' => ['http' => ['driver' => 'http']]],
            'profiler' => ['on' => false, 'default' => 'visual', 'choices' => ['visual' => ['driver' => 'visual']]],
            'inspector' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'async' => ['on' => true, 'default' => 'auto', 'choices' => ['auto' => ['driver' => 'auto']]],
            'uid' => ['on' => true, 'default' => 'uuid7', 'choices' => ['uuid7' => ['driver' => 'uuid7']]],
            'cron' => ['on' => true, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'atpi' => ['on' => true, 'prefix' => '/atpi', 'strictFormat' => true],
            'updater' => ['on' => true, 'default' => 'local', 'choices' => ['local' => ['driver' => 'local']], 'endpoint' => ['on' => false]],
        ];

        foreach ($configs as $name => $data) {
            \file_put_contents($this->sandboxRoot . "/config/{$name}.php", "<?php\ndeclare(strict_types=1);\nreturn " . \var_export($data, true) . ";\n");
        }
        \file_put_contents($this->sandboxRoot . '/.env', "APP_ENV=test\nAPP_NO_DB=true\n");
    }
}
