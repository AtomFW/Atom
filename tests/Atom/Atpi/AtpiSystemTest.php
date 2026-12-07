<?php

declare(strict_types=1);

namespace Tests\Atom\Atpi;

use Atom\Atom;
use Atom\Atpi\AtpiController;
use Atom\Config\Config;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Model;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

final class SampleCreateProductDto extends Model
{
    public string $sku = '';
    public int $priceCents = 0;

    #[\Override]
    public function rules(): array
    {
        return [
            'sku' => [self::RULE_REQUIRED, [self::RULE_MIN, 'min' => 3]],
            'priceCents' => [self::RULE_REQUIRED],
        ];
    }
}

final class SampleProductAtpiController extends AtpiController
{
    public static int $invocationCount = 0;

    public function index(Request $request): string
    {
        self::$invocationCount++;
        $p = $request->pagination(defaultPerPage: 2, maxPerPage: 10);

        return $this->paginated(
            items: [['sku' => 'ATOM-1'], ['sku' => 'ATOM-2']],
            total: 5,
            page: $p['page'],
            perPage: $p['perPage'],
        );
    }

    public function store(Request $request): string
    {
        self::$invocationCount++;
        $this->requireJson($request);
        $dto = $this->requireValidModel($request, new SampleCreateProductDto());

        return $this->created(
            data: ['sku' => $dto->sku, 'price_cents' => $dto->priceCents],
            location: '/atpi/v1/products/' . $dto->sku,
            message: 'Product created',
        );
    }

    public function show(Request $request): string
    {
        self::$invocationCount++;
        return $this->ok(['id' => $request->getRouteParam('id')]);
    }
}

final class AtpiSystemTest extends TestCase
{
    private string $sandboxRoot;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        SampleProductAtpiController::$invocationCount = 0;
        $this->sandboxRoot = \dirname(__DIR__, 3) . '/runtime/temp/atpi_system_test_' . \uniqid();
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

    public function testAtpiPureDataKernelRestResourcesValidationHmacCorsAndHtmlBlocking(): void
    {
        $this->writeAtpiSandboxConfigs(globalMaxAttempts: 50);
        $app = new Atom($this->sandboxRoot);

        // Pure ATPI role skips HTML head, scheme, DOM, and Shrink overhead
        self::assertTrue($app->isAtpiMode());
        self::assertSame('', $app->headTag);
        self::assertSame('', $app->scheme);
        self::assertFalse(isset($app->dom));

        // Direct call to AtpiController::render() MUST throw ResponseFormatViolationException!
        $ctrl = new SampleProductAtpiController();
        try {
            $ctrl->render('home');
            self::fail('Expected AtpiController::render() to throw ResponseFormatViolationException');
        } catch (ResponseFormatViolationException $e) {
            self::assertStringContainsString('strictly forbidden', $e->getMessage());
        }

        // Register versioned REST resource + raw-array closure + rogue HTML route
        $app->atpi->versionGroup('v1', static function ($api): void {
            $api->resource('/products', SampleProductAtpiController::class);
            $api->get('/ping', static fn(): array => ['pong' => true]);
        });
        $app->router->get('/rogue-html', static fn(): string => '<!doctype html><html><body>Forbidden HTML</body></html>');

        // 1. OPTIONS CORS preflight -> 204 No Content with Access-Control-Allow-* headers
        $optRes = Response::createIsolated();
        $optBody = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'OPTIONS', 'REQUEST_URI' => '/atpi/v1/products']),
            $optRes,
        );
        self::assertSame('', $optBody);
        self::assertSame(204, $optRes->getStatusCode());
        self::assertSame('*', $optRes->getHeader('Access-Control-Allow-Origin'));

        // 2. Auto-wrapped array closure (`GET /atpi/v1/ping`)
        $pingRes = Response::createIsolated();
        $pingJson = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/v1/ping', 'HTTP_X_CORRELATION_ID' => 'req-777']),
            $pingRes,
        );
        $pingDecoded = \json_decode($pingJson, true);
        self::assertSame(200, $pingRes->getStatusCode());
        self::assertTrue($pingDecoded['ok']);
        self::assertSame(['pong' => true], $pingDecoded['data']);
        self::assertSame('req-777', $pingDecoded['meta']['request_id']);

        // 3. Paginated index (`GET /atpi/v1/products?page=2&per_page=2`)
        $listJson = $app->handle(
            Request::create(query: ['page' => '2', 'per_page' => '2'], server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/v1/products']),
            Response::createIsolated(),
        );
        $listDecoded = \json_decode($listJson, true);
        self::assertSame(3, $listDecoded['meta']['pagination']['total_pages']);
        self::assertTrue($listDecoded['meta']['pagination']['has_next']);
        self::assertTrue($listDecoded['meta']['pagination']['has_prev']);

        // 4. Invalid model payload (`POST /atpi/v1/products`) -> automatic 422 VALIDATION_FAILED JSON!
        $invalidRes = Response::createIsolated();
        $invalidJson = $app->handle(
            Request::create(
                server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/atpi/v1/products', 'CONTENT_TYPE' => 'application/json'],
                rawBody: '{"sku":"A"}',
            ),
            $invalidRes,
        );
        $invalidDecoded = \json_decode($invalidJson, true);
        self::assertSame(422, $invalidRes->getStatusCode());
        self::assertFalse($invalidDecoded['ok']);
        self::assertSame('VALIDATION_FAILED', $invalidDecoded['code']);
        self::assertArrayHasKey('sku', $invalidDecoded['errors']);

        // 5. Valid model payload (`POST /atpi/v1/products`) -> 201 CREATED JSON + Location header!
        $validRes = Response::createIsolated();
        $validJson = $app->handle(
            Request::create(
                server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/atpi/v1/products', 'CONTENT_TYPE' => 'application/json'],
                rawBody: '{"sku":"ATOM-PRO","priceCents":49900}',
            ),
            $validRes,
        );
        $validDecoded = \json_decode($validJson, true);
        self::assertSame(201, $validRes->getStatusCode());
        self::assertSame('/atpi/v1/products/ATOM-PRO', $validRes->getHeader('Location'));
        self::assertSame('ATOM-PRO', $validDecoded['data']['sku']);

        // 6. Rogue HTML route in ATPI kernel -> blocked by strict format guard (`406 FORMAT_VIOLATION` JSON, never HTML!)
        $rogueRes = Response::createIsolated();
        $rogueJson = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/rogue-html']),
            $rogueRes,
        );
        $rogueDecoded = \json_decode($rogueJson, true);
        self::assertSame(406, $rogueRes->getStatusCode());
        self::assertFalse($rogueDecoded['ok']);
        self::assertSame('FORMAT_VIOLATION', $rogueDecoded['code']);
        self::assertStringNotContainsString('<!doctype html>', $rogueJson);

        // 7. Inter-Atom HMAC-SHA256 signing & verification
        $headers = $app->atpi->signPayload('POST', '/atpi/v1/sync', '{"node":1}', 1_700_000_500);
        $signedReq = Request::create(
            server: [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/atpi/v1/sync',
                'HTTP_X_ATPI_TIMESTAMP' => $headers['X-ATPI-Timestamp'],
                'HTTP_X_ATPI_SIGNATURE' => $headers['X-ATPI-Signature'],
            ],
            rawBody: '{"node":1}',
        );
        self::assertTrue($app->atpi->verifySignedRequest($signedReq, nowEpoch: 1_700_000_550));
        self::assertFalse($app->atpi->verifySignedRequest($signedReq, nowEpoch: 1_700_005_000)); // Replay skew rejected
    }

    public function testEarlyKernelRateLimiterBlocksAbusiveClientBeforeControllerExecutes(): void
    {
        $this->writeAtpiSandboxConfigs(globalMaxAttempts: 2);
        $app = new Atom($this->sandboxRoot);
        $app->atpi->versionGroup('v1', static function ($api): void {
            $api->get('/products/{id}', [SampleProductAtpiController::class, 'show']);
        });

        for ($i = 1; $i <= 2; $i++) {
            $res = Response::createIsolated();
            $app->handle(
                Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/v1/products/9', 'REMOTE_ADDR' => '198.51.100.77']),
                $res,
            );
            self::assertSame(200, $res->getStatusCode());
        }
        self::assertSame(2, SampleProductAtpiController::$invocationCount);

        // 3rd request is blocked at line 1 of `Atom::handle()` — controller is NEVER instantiated/invoked!
        $blockedRes = Response::createIsolated();
        $blockedJson = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/v1/products/9', 'REMOTE_ADDR' => '198.51.100.77']),
            $blockedRes,
        );
        $blockedDecoded = \json_decode($blockedJson, true);

        self::assertSame(429, $blockedRes->getStatusCode());
        self::assertSame('RATE_LIMITED', $blockedDecoded['code']);
        self::assertNotNull($blockedRes->getHeader('Retry-After'));
        self::assertSame(2, SampleProductAtpiController::$invocationCount);
    }

    private function writeAtpiSandboxConfigs(int $globalMaxAttempts): void
    {
        $configs = [
            'app' => [
                'name' => 'AtomAtpi',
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
                'atomRole' => 'atpi',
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
                'security' => [
                    'on' => true,
                    'maxBodyBytes' => 1_048_576,
                    'rateLimiter' => [
                        'on' => true,
                        'driver' => 'memory',
                        'maxAttempts' => $globalMaxAttempts,
                        'decaySeconds' => 60,
                        'enforceInCli' => true,
                    ],
                ],
                'stateless' => ['on' => true, 'runtimeEngine' => 'openswoole', 'openswoole' => ['on' => true], 'microservice' => ['on' => false]],
            ],
            'database' => ['noDB' => true, 'default' => 'mysql', 'choices' => ['mysql' => ['driver' => 'mysql']]],
            'cache' => ['prefix' => 'atpi_', 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'session' => ['default' => 'file', 'newSessionWhenLogin' => true, 'choices' => ['file' => ['driver' => 'file', 'sessionName' => 'T', 'lifetime' => 3600]]],
            'mail' => ['default' => 'smtp', 'choices' => ['smtp' => ['driver' => 'smtp']]],
            'auth' => ['default' => ['provider' => 'user'], 'provider' => ['user' => ['driver' => 'native', 'model' => 'App\\Models\\User']]],
            'filesystem' => ['default' => 'local', 'choices' => ['local' => ['driver' => 'local']]],
            'modul' => ['enabled' => ['String' => ['on' => true]], 'required' => ['String']],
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
            'atpi' => [
                'on' => true,
                'prefix' => '/atpi',
                'version' => 'v1',
                'defaultFormat' => 'json',
                'strictFormat' => true,
                'auth' => ['hmacSecret' => 'test-hmac-secret-key-2026'],
            ],
            'updater' => [
                'on' => true,
                'default' => 'local',
                'choices' => ['local' => ['driver' => 'local']],
                'endpoint' => ['on' => false],
            ],
        ];

        foreach ($configs as $name => $data) {
            \file_put_contents($this->sandboxRoot . "/config/{$name}.php", "<?php\ndeclare(strict_types=1);\nreturn " . \var_export($data, true) . ";\n");
        }
        \file_put_contents($this->sandboxRoot . '/.env', "APP_ENV=test\nAPP_NO_DB=true\n");
    }
}
