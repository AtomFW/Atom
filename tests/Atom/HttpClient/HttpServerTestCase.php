<?php

declare(strict_types=1);

namespace Tests\Atom\HttpClient;

use Atom\Async\Async;
use Atom\HttpClient\HttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Runs the tests against a real server (`server.php`), because cURL behaviour cannot be faked reliably.
 */
abstract class HttpServerTestCase extends TestCase
{
    /** @var resource|null */
    private static mixed $process = null;

    /** @var array<int, resource> */
    private static array $pipes = [];
    protected static string $url = '';

    protected Async $async;
    protected HttpClient $http;
    protected string $dir;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        $process = \proc_open(
            [\PHP_BINARY, '-n', __DIR__ . '/server.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            self::$pipes,
        );
        self::assertIsResource($process);
        self::$process = $process;
        self::$url = 'http://127.0.0.1:' . \trim((string) \fgets(self::$pipes[1]));
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        if (self::$process !== null) {
            \proc_terminate(self::$process);
            \array_map(\fclose(...), self::$pipes);
            \proc_close(self::$process);
            self::$process = null;
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->async = new Async();
        $this->http = $this->client();
        $this->dir = \dirname(__DIR__, 3) . '/runtime/temp/http_test_' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir, 0o777, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($this->http, $this->async);
        \gc_collect_cycles();
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            \unlink($file);
        }
        \rmdir($this->dir);
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function client(array $config = []): HttpClient
    {
        return HttpClient::fromConfig($config, $this->async)->allowPrivateNetwork()->baseUrl(self::$url)->timeout(10);
    }

    /**
     * @return array<string, mixed>
     */
    protected function stats(): array
    {
        return $this->http->get('/stats')->json();
    }

    protected static function ms(int $since): float
    {
        return (\hrtime(true) - $since) / 1e6;
    }
}
