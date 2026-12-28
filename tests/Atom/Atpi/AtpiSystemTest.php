<?php

declare(strict_types=1);

namespace Tests\Atom\Atpi;

use Atom\Atom;
use Atom\Atpi\AtpiController;
use Atom\Config\Config;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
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

    public function dynamicFormat(Request $request): string
    {
        $fmt = $request->str('fmt', '');
        if ($fmt === 'text') {
            return $this->text('PONG_TEXT');
        }
        if ($fmt !== '') {
            $this->withFormat($fmt);
        }

        return $this->ok(['mode' => $fmt !== '' ? $fmt : 'default']);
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
        Request::setTrustedProxies([]);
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

        // The kernel passes `security.trustedProxies` to every request
        self::assertTrue(Request::create(server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https'])->isSecure());
        self::assertFalse(Request::create(server: ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_PROTO' => 'https'])->isSecure());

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
        self::assertSame('https://panel.example', $optRes->getHeader('Access-Control-Allow-Origin'));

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

    public function testHybridWebsiteIndexRoutesWithAtpiFlagSkipUiBlockViewsAndSupportFormatOverrides(): void
    {
        \mkdir($this->sandboxRoot . '/resources/Views/Layouts', 0777, true);
        \file_put_contents(
            $this->sandboxRoot . '/resources/Views/Layouts/main.php',
            '<!doctype html><html><body><main>{{content}}</main></body></html>',
        );
        \file_put_contents(
            $this->sandboxRoot . '/resources/Views/home.php',
            '<h1>Website UI Home</h1>',
        );

        // 1. Verify non-Swoole per-request boot (`index.php` FPM style) skips Head/Dom/Scheme when URL targets `/atpi/`
        $this->writeAtpiSandboxConfigs(
            globalMaxAttempts: 50,
            atomRole: 'website',
            defaultFormat: 'json',
            swooleMode: false,
        );
        $prevUri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/newatom/public/atpi/upload';
        try {
            $fpmAtpiBootApp = new Atom($this->sandboxRoot);
            self::assertFalse($fpmAtpiBootApp->isAtpiMode());
            self::assertSame('', $fpmAtpiBootApp->headTag);
            self::assertSame('', $fpmAtpiBootApp->scheme);
        } finally {
            if ($prevUri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $prevUri;
            }
        }

        $ref = new ReflectionClass(Config::class);
        $ref->getProperty('from')->setValue(null, []);

        // 2. Hybrid Website + ATPI routes registered in `index.php` via `$app->router` (`atpi: true`) and `$app->atpi`
        $this->writeAtpiSandboxConfigs(
            globalMaxAttempts: 50,
            atomRole: 'website',
            defaultFormat: 'json',
            swooleMode: true,
        );
        $app = new Atom($this->sandboxRoot);

        $app->router->get('/home', 'home');
        $app->router->post(
            '/newatom/public/atpi/upload',
            static fn(): array => ['uploaded' => true, 'files' => 2],
            atpi: true,
        );
        $app->router->get('/custom/blocked-ui', 'home', ['atpi' => true]);
        $app->router->group('/integrations', static function ($r): void {
            $r->get('/feed', static fn(): array => [
                'channel' => 'timonix',
                'items' => [['sku' => 'A-1'], ['sku' => 'A-2']],
            ]);
            $r->get('/feed.json', static fn(): array => ['channel' => 'timonix'], format: 'json');
        }, atpi: true, format: ResponseFormat::Xml);

        // Normal website route still builds and renders full HTML UI
        $htmlRes = Response::createIsolated();
        $htmlOut = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/home']),
            $htmlRes,
        );
        self::assertSame(200, $htmlRes->getStatusCode());
        self::assertStringContainsString('<h1>Website UI Home</h1>', $htmlOut);

        // Router route with `atpi: true` automatically wraps array in JSON AtpiEnvelope + supports OPTIONS preflight
        $optRes = Response::createIsolated();
        $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'OPTIONS', 'REQUEST_URI' => '/newatom/public/atpi/upload']),
            $optRes,
        );
        self::assertSame(204, $optRes->getStatusCode());
        self::assertSame('https://panel.example', $optRes->getHeader('Access-Control-Allow-Origin'));

        $uploadRes = Response::createIsolated();
        $uploadJson = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/newatom/public/atpi/upload']),
            $uploadRes,
        );
        $uploadDecoded = \json_decode($uploadJson, true);
        self::assertSame(200, $uploadRes->getStatusCode());
        self::assertStringContainsString('application/json', (string) $uploadRes->getHeader('Content-Type'));
        self::assertTrue($uploadDecoded['ok']);
        self::assertSame(['uploaded' => true, 'files' => 2], $uploadDecoded['data']);

        // Router route with `['atpi' => true]` attempting to render a `View` ('home') is strictly blocked (406 JSON, zero HTML!)
        $blockedUiRes = Response::createIsolated();
        $blockedUiJson = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/custom/blocked-ui']),
            $blockedUiRes,
        );
        $blockedUiDecoded = \json_decode($blockedUiJson, true);
        self::assertSame(406, $blockedUiRes->getStatusCode());
        self::assertSame('FORMAT_VIOLATION', $blockedUiDecoded['code']);
        self::assertStringNotContainsString('Website UI Home', $blockedUiJson);

        // Router group with `atpi: true, format: ResponseFormat::Xml` serializes to XML unless child route overrides to JSON!
        $xmlRes = Response::createIsolated();
        $xmlBody = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/integrations/feed']),
            $xmlRes,
        );
        self::assertSame(200, $xmlRes->getStatusCode());
        self::assertStringContainsString('application/xml', (string) $xmlRes->getHeader('Content-Type'));
        $parsedXml = \simplexml_load_string($xmlBody);
        self::assertNotFalse($parsedXml);
        self::assertSame('true', (string) $parsedXml->ok);
        self::assertSame('timonix', (string) $parsedXml->data->channel);
        self::assertSame('A-1', (string) $parsedXml->data->items->item[0]->sku);
        self::assertSame('A-2', (string) $parsedXml->data->items->item[1]->sku);

        $overrideJsonRes = Response::createIsolated();
        $overrideJsonBody = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/integrations/feed.json']),
            $overrideJsonRes,
        );
        self::assertStringContainsString('application/json', (string) $overrideJsonRes->getHeader('Content-Type'));
        self::assertSame('timonix', \json_decode($overrideJsonBody, true)['data']['channel']);
    }

    public function testAtpiXmlDefaultFormatAutoSerializesDataAndErrorsUnlessRouteOrControllerOverridesIt(): void
    {
        $this->writeAtpiSandboxConfigs(
            globalMaxAttempts: 50,
            atomRole: 'atpi',
            defaultFormat: 'xml',
            xmlRootElement: 'atpi_envelope',
        );
        $app = new Atom($this->sandboxRoot);

        $app->atpi->get('/status', static fn(): array => ['node' => 'n1', 'ready' => true]);
        $app->atpi->get('/status.json', static fn(): array => ['node' => 'n1', 'ready' => true], format: 'json');
        $app->atpi->get('/rogue-html', static fn(): string => '<!doctype html><html><body>No UI</body></html>');
        $app->atpi->get('/dynamic', [SampleProductAtpiController::class, 'dynamicFormat']);

        // 1. Default format is XML (`<atpi_envelope>`)
        $xmlRes = Response::createIsolated();
        $xmlOut = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/status']),
            $xmlRes,
        );
        self::assertSame(200, $xmlRes->getStatusCode());
        self::assertStringContainsString('application/xml', (string) $xmlRes->getHeader('Content-Type'));
        $xmlDoc = \simplexml_load_string($xmlOut);
        self::assertNotFalse($xmlDoc);
        self::assertSame('atpi_envelope', $xmlDoc->getName());
        self::assertSame('n1', (string) $xmlDoc->data->node);
        self::assertSame('true', (string) $xmlDoc->data->ready);

        // 2. Rogue HTML under XML default format -> blocked with 406 XML error envelope!
        $errRes = Response::createIsolated();
        $errXmlOut = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/rogue-html']),
            $errRes,
        );
        self::assertSame(406, $errRes->getStatusCode());
        self::assertStringContainsString('application/xml', (string) $errRes->getHeader('Content-Type'));
        $errDoc = \simplexml_load_string($errXmlOut);
        self::assertNotFalse($errDoc);
        self::assertSame('false', (string) $errDoc->ok);
        self::assertSame('FORMAT_VIOLATION', (string) $errDoc->code);

        // 3. Declarative route-level override (`format: 'json'`) overrides XML default
        $jsonRes = Response::createIsolated();
        $jsonOut = $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/status.json']),
            $jsonRes,
        );
        self::assertSame(200, $jsonRes->getStatusCode());
        self::assertStringContainsString('application/json', (string) $jsonRes->getHeader('Content-Type'));
        self::assertTrue(\json_decode($jsonOut, true)['data']['ready']);

        // 4. Runtime controller-level override (`withFormat('json')` / `text()`) works while `withFormat('html')` is rejected!
        $ctrlJsonRes = Response::createIsolated();
        $ctrlJsonOut = $app->handle(
            Request::create(query: ['fmt' => 'json'], server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/dynamic']),
            $ctrlJsonRes,
        );
        self::assertSame(200, $ctrlJsonRes->getStatusCode());
        self::assertStringContainsString('application/json', (string) $ctrlJsonRes->getHeader('Content-Type'));
        self::assertSame('json', \json_decode($ctrlJsonOut, true)['data']['mode']);

        $ctrlTextRes = Response::createIsolated();
        $ctrlTextOut = $app->handle(
            Request::create(query: ['fmt' => 'text'], server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/dynamic']),
            $ctrlTextRes,
        );
        self::assertSame(200, $ctrlTextRes->getStatusCode());
        self::assertStringContainsString('text/plain', (string) $ctrlTextRes->getHeader('Content-Type'));
        self::assertSame('PONG_TEXT', $ctrlTextOut);

        $ctrlHtmlRes = Response::createIsolated();
        $ctrlHtmlOut = $app->handle(
            Request::create(query: ['fmt' => 'html'], server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/atpi/dynamic']),
            $ctrlHtmlRes,
        );
        self::assertSame(406, $ctrlHtmlRes->getStatusCode());
        self::assertStringContainsString('FORMAT_VIOLATION', $ctrlHtmlOut);
    }

    private function writeAtpiSandboxConfigs(
        int $globalMaxAttempts,
        string $atomRole = 'atpi',
        string $defaultFormat = 'json',
        string $xmlRootElement = 'response',
        bool $swooleMode = true,
    ): void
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
                'atomRole' => $atomRole,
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
                    'trustedProxies' => '10.0.0.0/8',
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
                'stateless' => [
                    'on' => $swooleMode,
                    'runtimeEngine' => $swooleMode ? 'openswoole' : 'fpm',
                    'openswoole' => ['on' => $swooleMode],
                    'microservice' => ['on' => false],
                ],
            ],
            'database' => ['noDB' => true, 'default' => 'mysql', 'choices' => ['mysql' => ['driver' => 'mysql']]],
            'cache' => ['prefix' => 'atpi_', 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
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
            'atpi' => [
                'on' => true,
                'prefix' => '/atpi',
                'version' => 'v1',
                'defaultFormat' => $defaultFormat,
                'xmlRootElement' => $xmlRootElement,
                'strictFormat' => true,
                'skipUiOnPrefix' => true,
                'cors' => ['allowOrigin' => 'https://panel.example'],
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
