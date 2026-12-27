<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use Atom\Atom;
use Atom\Component\Cache\CacheWrapper;
use Atom\Config\Config;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\LogStream\LogStream;
use Atom\Modules\LogStream\LogStreamAuth;
use Atom\Modules\VisitorStats\VisitorStats;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Time\Duration;

final class CoreFixesVerificationTest extends TestCase
{
    private string $sandboxRoot;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        $this->sandboxRoot = \dirname(__DIR__, 3) . '/runtime/temp/core_fixes_test_' . \bin2hex(\random_bytes(4));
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
        } else {
            $appRef = new ReflectionClass(Atom::class);
            $appProp = $appRef->getProperty('app');
            if ($appProp->isInitialized()) {
                // Allow static kernel reference from this test to be released before removing sandboxDir
                $dummy = $appRef->newInstanceWithoutConstructor();
                Atom::$app = $dummy;
            }
        }
        \gc_collect_cycles();

        $ref = new ReflectionClass(Config::class);
        $ref->getProperty('from')->setValue(null, []);

        if (\is_dir($this->sandboxRoot)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->sandboxRoot, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $path = $file->getPathname();
                $file->isDir() ? \rmdir($path) : \unlink($path);
            }
            \rmdir($this->sandboxRoot);
        }
    }

    public function testKernelBootsWithConnectionInformationEmptyUaExposesSharedCacheAndSupportsHeadRoutes(): void
    {
        $this->writeSandboxConfigs();

        $previousUa = $_SERVER['HTTP_USER_AGENT'] ?? null;
        unset($_SERVER['HTTP_USER_AGENT']);

        try {
            $app = new Atom($this->sandboxRoot);

            // 1. Data about the browser are ready also when HTTP_USER_AGENT is empty/absent
            $connection = atom_module(VisitorStats::class)->connection();
            self::assertSame('', $connection->getUserAgent());
            self::assertNull($connection->getBrowserVersion());
            self::assertSame('Unknown', $connection->getBrowserName());

            // 2. Public cache getters return the exact shared CacheWrapper instance of the kernel
            $cache = $app->getCache();
            self::assertInstanceOf(CacheWrapper::class, $cache);
            self::assertSame($cache, $app->cache());
            self::assertSame($cache, \atom_cache());

            self::assertTrue($cache->set('shared_service_key', ['status' => 'warm'], Duration::fromSeconds(60)));
            self::assertSame(['status' => 'warm'], $app->cache()->get('shared_service_key'));

            // The HTTP client works with defaults although this application has no config/http.php
            $app->http->fake(['https://partner.example/*' => ['ok' => true]]);
            self::assertTrue($app->http->cache(60)->get('https://partner.example/state')->json('ok'));
            self::assertTrue($app->http->cache(60)->get('https://partner.example/state')->fromCache);

            // 3. Router::head() supports both static and TUS-style parameterized routes with empty wire body
            $app->router->head('/tus/files/{id:[a-f0-9\-]+}', static function (Request $req, Response $res): string {
                $res->statusCode(200);
                $res->setHeader('Tus-Resumable', '1.0.0');
                $res->setHeader('Upload-Offset', '8192');
                $res->setHeader('X-Upload-Id', (string) $req->input('id', ''));
                return 'must-be-suppressed-for-head';
            });

            $app->atpi->head('/v1/videos/{slug:[a-z0-9\-]+}', static function (Request $req, Response $res): array {
                $res->setHeader('Accept-Ranges', 'bytes');
                $res->setHeader('Content-Length', '10485760');
                $res->setHeader('X-Video-Slug', (string) $req->input('slug', ''));
                return ['ok' => true];
            });

            self::assertArrayHasKey('/tus/files/{id:[a-f0-9\-]+}', $app->router->getRouteMap('HEAD'));

            $tusRes = Response::createIsolated();
            $tusBody = $app->handle(
                Request::fromRequest('HEAD', '/tus/files/abc-123'),
                $tusRes,
            );

            self::assertSame('', $tusBody);
            self::assertSame(200, $tusRes->getStatusCode());
            self::assertSame('1.0.0', $tusRes->getHeader('Tus-Resumable'));
            self::assertSame('8192', $tusRes->getHeader('Upload-Offset'));
            self::assertSame('abc-123', $tusRes->getHeader('X-Upload-Id'));

            $videoRes = Response::createIsolated();
            $videoBody = $app->handle(
                Request::fromRequest('HEAD', '/atpi/v1/videos/intro-clip'),
                $videoRes,
            );

            self::assertSame('', $videoBody);
            self::assertSame(200, $videoRes->getStatusCode());
            self::assertSame('bytes', $videoRes->getHeader('Accept-Ranges'));
            self::assertSame('10485760', $videoRes->getHeader('Content-Length'));
            self::assertSame('intro-clip', $videoRes->getHeader('X-Video-Slug'));

            // 4. LogStream registers HEAD route on Router and returns checksum headers with empty body
            $cryptoKey = LogStreamAuth::generateCryptoKey();
            $logStream = new LogStream([
                'on' => true,
                'endpointOn' => true,
                'path' => '/_atom/logs/stream',
                'authMode' => 'hmac',
                'keyId' => 'head-test',
                'cryptoKey' => $cryptoKey,
                'logRootDir' => $this->sandboxRoot . '/runtime/log',
                'projectRoot' => $this->sandboxRoot,
                'scopes' => ['systemDiagnostics' => true],
            ]);
            $logStream->boot($app);

            $query = 'scope=systemDiagnostics';
            $signedHeaders = LogStreamAuth::createSignedHeadersHmac(
                'HEAD',
                '/_atom/logs/stream',
                $query,
                $cryptoKey,
                'head-test',
            );
            $headLogRes = Response::createIsolated();
            $headLogBody = $app->handle(
                Request::fromRequest(
                    'HEAD',
                    '/_atom/logs/stream',
                    query: ['scope' => 'systemDiagnostics'],
                    headers: $signedHeaders,
                    serverParams: ['QUERY_STRING' => $query],
                ),
                $headLogRes,
            );
            self::assertSame('', $headLogBody);
            self::assertSame(200, $headLogRes->getStatusCode());
            self::assertNotEmpty($headLogRes->getHeader(LogStreamAuth::HEADER_CHECKSUM));

            // 5. FileSystem::isReadable() works publicly on UNC/local files and directories
            $envPath = $this->sandboxRoot . '/.env';
            self::assertTrue($app->filesystem->isReadable($envPath));
            self::assertTrue($app->filesystem->isReadable($this->sandboxRoot . '/config'));
            self::assertFalse($app->filesystem->isReadable($this->sandboxRoot . '/missing.env'));
        } finally {
            if ($previousUa !== null) {
                $_SERVER['HTTP_USER_AGENT'] = $previousUa;
            } else {
                unset($_SERVER['HTTP_USER_AGENT']);
            }
        }
    }

    private function writeSandboxConfigs(): void
    {
        $configs = [
            'app' => [
                'name' => 'AtomCoreFixes',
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
                'connectionInformation' => ['on' => true, 'extension' => false],
                'botDetection' => ['on' => false, 'extension' => false],
                'dom' => ['on' => false],
                'shrink' => ['on' => false, 'autoMinify' => false],
                'head' => ['on' => false, 'description' => 'Test'],
                'scheme' => ['on' => false, 'automaticallyFreeMemory' => true],
                'webManifest' => ['on' => false, 'autoSave' => false, 'colorTheme' => '#000', 'backgroundColor' => '#000'],
                'connectionSaving' => ['on' => false],
                'actionEventSaving' => ['on' => false],
                'autoMigrate' => ['on' => false],
                'stateless' => ['on' => true, 'microservice' => ['on' => false]],
            ],
            'database' => ['noDB' => true, 'default' => 'mysql', 'choices' => ['mysql' => ['driver' => 'mysql']]],
            'cache' => [
                'prefix' => 'fix_',
                'default' => 'file',
                'choices' => ['file' => ['driver' => 'file', 'path' => $this->sandboxRoot . '/runtime/cache']],
            ],
            'session' => [
                'default' => 'file',
                'newSessionWhenLogin' => true,
                'choices' => ['file' => ['driver' => 'file', 'sessionName' => 'ATOM_FIX', 'lifetime' => 3600]],
            ],
            'mail' => ['default' => 'smtp', 'choices' => ['smtp' => ['driver' => 'smtp']]],
            'auth' => [
                'default' => ['provider' => 'user'],
                'provider' => ['user' => ['driver' => 'native', 'model' => 'App\\Models\\User']],
            ],
            'filesystem' => ['default' => 'local', 'choices' => ['local' => ['driver' => 'local']]],
            'modul' => ['enabled' => ['NameGenerator' => ['on' => true], 'VisitorStats' => ['on' => true]], 'required' => ['NameGenerator']],
            'logger' => [
                'default' => 'log',
                'choices' => ['log' => ['driver' => 'log', 'path' => $this->sandboxRoot . '/runtime/log/']],
                'globalErrors' => ['on' => false],
            ],
            'cluster' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'oauth' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'exchange' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'mcp' => ['on' => false, 'default' => 'http', 'choices' => ['http' => ['driver' => 'http']]],
            'profiler' => ['on' => false, 'default' => 'visual', 'choices' => ['visual' => ['driver' => 'visual']]],
            'inspector' => ['on' => false, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'async' => ['on' => true, 'default' => 'auto', 'choices' => ['auto' => ['driver' => 'auto']]],
            'uid' => ['on' => true, 'default' => 'uuid7', 'choices' => ['uuid7' => ['driver' => 'uuid7']]],
            'cron' => ['on' => true, 'default' => 'memory', 'choices' => ['memory' => ['driver' => 'memory']]],
            'atpi' => ['on' => true, 'prefix' => '/atpi', 'version' => 'v1', 'strictFormat' => true],
            'updater' => ['on' => true, 'default' => 'local', 'choices' => ['local' => ['driver' => 'local']], 'endpoint' => ['on' => false]],
        ];

        foreach ($configs as $name => $data) {
            \file_put_contents($this->sandboxRoot . "/config/{$name}.php", "<?php\ndeclare(strict_types=1);\nreturn " . \var_export($data, true) . ";\n");
        }

        \file_put_contents($this->sandboxRoot . '/.env', "APP_ENV=test\nAPP_NO_DB=true\n");
    }
}
