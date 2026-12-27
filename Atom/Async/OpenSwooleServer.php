<?php

declare(strict_types=1);

namespace Atom\Async;

use Atom\Atom;
use Atom\Cache\RespConnections;
use Atom\Config\Config;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use RuntimeException;
use Throwable;

/**
 * Turnkey OpenSwoole & Swoole HTTP Server bridge for the Atom core.
 *
 * Simplifies OpenSwoole / Swoole deployment to a single `.env` flag (`APP_RUNTIME_ENGINE=openswoole`
 * or `OPENSWOOLE_ON=true`) and one command (`php atom.php serve` or `$app->serve()`):
 * - Automatically detects `OpenSwoole\Http\Server` or `Swoole\Http\Server` and enables preemptive coroutine I/O hooks.
 * - Translates incoming coroutine HTTP requests into isolated stateless `Atom\HttpFoundation\Request` DTOs.
 * - Captures status, headers, and cookies via `Response::createIsolated()` without calling native `header()`.
 * - Calls `$rawResponse->end($body)` FIRST to send the response immediately to the user, and THEN executes
 *   all queued post-response async tasks (`$app->flushAfterResponse()`) with zero client wait time!
 */
final class OpenSwooleServer
{
    public const string VERSION = '1.0.0';

    private string $host;
    private int $port;
    private int $workerNum;
    private int $maxRequest;
    private int $maxWaitTime;
    private bool $enableCoroutine;
    private int $maxCoroutine;
    private string $pidFile;
    private bool $preferOpenSwoole;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly Atom $app,
        array $options = [],
    ) {
        $this->host = (string) ($options['host'] ?? '0.0.0.0');
        $this->port = \clamp((int) ($options['port'] ?? 9501), 1, 65535);
        $this->workerNum = \clamp((int) ($options['workerNum'] ?? 0), 0, 1024);
        $this->maxRequest = \clamp((int) ($options['maxRequest'] ?? 10_000), 0, 10_000_000);
        $this->maxWaitTime = \clamp((int) ($options['maxWaitTime'] ?? 30), 1, 3600);
        $this->enableCoroutine = (bool) ($options['enableCoroutine'] ?? true);
        $this->maxCoroutine = \clamp((int) ($options['maxCoroutine'] ?? 100_000), 64, 10_000_000);
        $this->preferOpenSwoole = (bool) ($options['preferOpenSwoole'] ?? true);

        $defaultPid = (Atom::$ROOT_DIR !== '' ? \rtrim(Atom::$ROOT_DIR, '/\\') : \dirname(__DIR__, 2))
            . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'temp' . \DIRECTORY_SEPARATOR . 'openswoole.pid';
        $this->pidFile = (string) ($options['pidFile'] ?? $defaultPid);
    }

    /**
     * Builds an `OpenSwooleServer` from `config/app.php` (`stateless.openswoole` / `stateless.swoole`).
     *
     * @param array<string, mixed>|null $appConfig
     */
    public static function fromConfig(Atom $app, ?array $appConfig = null): self
    {
        $cfg = $appConfig ?? (Config::isLoaded('app') && \is_array($loaded = Config::get('app')) ? $loaded : []);
        $stateless = \is_array($cfg['stateless'] ?? null) ? $cfg['stateless'] : [];
        $engine = \strtolower(\trim((string) ($stateless['runtimeEngine'] ?? 'openswoole')));

        $swooleCfg = \is_array($stateless['swoole'] ?? null) ? $stateless['swoole'] : [];
        $openSwooleCfg = \is_array($stateless['openswoole'] ?? null) ? $stateless['openswoole'] : [];

        $preferOpen = $engine === 'openswoole'
            || !empty($openSwooleCfg['on'])
            || (\extension_loaded('openswoole') && $engine !== 'swoole');

        $merged = $preferOpen
            ? \array_replace($swooleCfg, $openSwooleCfg)
            : \array_replace($openSwooleCfg, $swooleCfg);

        $merged['preferOpenSwoole'] = $preferOpen;

        return new self($app, $merged);
    }

    /**
     * One-line bootstrap helper: boots `Atom`, registers routes via `$configureRoutes`, and starts OpenSwoole/Swoole!
     *
     * @param (callable(Atom): void)|null $configureRoutes
     */
    public static function bootAndServe(string $rootDir, ?callable $configureRoutes = null): void
    {
        $app = new Atom($rootDir);
        if ($configureRoutes !== null) {
            $configureRoutes($app);
        }

        self::fromConfig($app)->start();
    }

    /**
     * Resolves the available HTTP server class (`OpenSwoole\Http\Server` or `Swoole\Http\Server`), or `null` if neither extension is loaded.
     */
    public static function resolveServerClass(bool $preferOpenSwoole = true): ?string
    {
        $openCls = \implode('\\', ['OpenSwoole', 'Http', 'Server']);
        $openUpperCls = \implode('\\', ['OpenSwoole', 'HTTP', 'Server']);
        $swooleCls = \implode('\\', ['Swoole', 'Http', 'Server']);

        if ($preferOpenSwoole) {
            if (\class_exists($openCls)) {
                return $openCls;
            }
            if (\class_exists($openUpperCls)) {
                return $openUpperCls;
            }
            if (\class_exists($swooleCls)) {
                return $swooleCls;
            }
            return null;
        }

        if (\class_exists($swooleCls)) {
            return $swooleCls;
        }
        if (\class_exists($openCls)) {
            return $openCls;
        }
        if (\class_exists($openUpperCls)) {
            return $openUpperCls;
        }

        return null;
    }

    /**
     * Enables preemptive coroutine I/O hooks on OpenSwoole or Swoole runtime when available.
     *
     * Files are left out. A coroutine paused while PHP reads the file of a class makes the class look missing to the other
     * coroutines, and one paused while it holds `flock()` stops the whole worker when another asks for the same lock.
     */
    public static function enableCoroutineRuntimeHooks(bool $preferOpenSwoole = true): bool
    {
        $candidates = $preferOpenSwoole
            ? [\implode('\\', ['OpenSwoole', 'Runtime']), \implode('\\', ['Swoole', 'Runtime'])]
            : [\implode('\\', ['Swoole', 'Runtime']), \implode('\\', ['OpenSwoole', 'Runtime'])];

        foreach ($candidates as $runtimeCls) {
            if (\class_exists($runtimeCls) && \method_exists($runtimeCls, 'enableCoroutine')) {
                try {
                    $ref = new \ReflectionMethod($runtimeCls, 'enableCoroutine');
                    if ($ref->getNumberOfParameters() >= 2 && \defined($runtimeCls . '::HOOK_ALL')) {
                        /** @var int $hookAll */
                        $hookAll = \constant($runtimeCls . '::HOOK_ALL');
                        foreach (['HOOK_FILE', 'HOOK_STDIO'] as $fileHook) {
                            if (\defined("{$runtimeCls}::{$fileHook}")) {
                                $hookAll &= ~(int) \constant("{$runtimeCls}::{$fileHook}");
                            }
                        }
                        $runtimeCls::enableCoroutine(true, $hookAll);
                    } else {
                        $runtimeCls::enableCoroutine(true);
                    }
                    return true;
                } catch (Throwable) {
                    return false;
                }
            }
        }

        return false;
    }

    /**
     * Converts an `OpenSwoole\Http\Request` / `Swoole\Http\Request` (or compatible object) into an isolated `Atom\HttpFoundation\Request`.
     */
    public static function createAtomRequest(object $rawRequest): Request
    {
        $rawServer = isset($rawRequest->server) && \is_array($rawRequest->server) ? $rawRequest->server : [];
        $rawHeaders = isset($rawRequest->header) && \is_array($rawRequest->header) ? $rawRequest->header : [];

        $normalizedServer = [];
        foreach ($rawServer as $k => $v) {
            $normalizedServer[\strtoupper((string) $k)] = $v;
        }

        foreach ($rawHeaders as $hKey => $hVal) {
            $upper = \strtoupper(\str_replace('-', '_', (string) $hKey));
            if ($upper === 'CONTENT_TYPE' || $upper === 'CONTENT_LENGTH') {
                $normalizedServer[$upper] = $hVal;
            }
            $normalizedServer['HTTP_' . $upper] = $hVal;
        }

        $query = isset($rawRequest->get) && \is_array($rawRequest->get) ? $rawRequest->get : [];
        $post = isset($rawRequest->post) && \is_array($rawRequest->post) ? $rawRequest->post : [];
        $cookies = isset($rawRequest->cookie) && \is_array($rawRequest->cookie) ? $rawRequest->cookie : [];
        $files = isset($rawRequest->files) && \is_array($rawRequest->files) ? $rawRequest->files : [];

        $rawBody = null;
        if (\method_exists($rawRequest, 'rawContent')) {
            $content = $rawRequest->rawContent();
            $rawBody = \is_string($content) ? $content : null;
        } elseif (\method_exists($rawRequest, 'getContent')) {
            $content = $rawRequest->getContent();
            $rawBody = \is_string($content) ? $content : null;
        }

        return Request::create(
            query: $query,
            post: $post,
            server: $normalizedServer,
            cookies: $cookies,
            rawBody: $rawBody,
            files: $files,
        );
    }

    /**
     * Executes one full stateless OpenSwoole / Swoole HTTP request cycle on `$this->app`:
     * 1. Builds isolated `Request` and `Response::createIsolated()`
     * 2. Runs `$app->handle($request, $response)` (including `BeforeResponse` async tasks)
     * 3. Emits status, headers, cookies, and `$rawResponse->end($body)` to immediately finish client I/O
     * 4. Executes all `AfterResponse` async tasks (`$app->flushAfterResponse()`) AFTER `$rawResponse->end()`!
     */
    public function dispatchRequest(object $rawRequest, object $rawResponse): string
    {
        $atomRequest = self::createAtomRequest($rawRequest);
        $atomResponse = Response::createIsolated();
        $body = '';
        $this->app->becomeServer($this->preferOpenSwoole);

        try {
            $body = $this->app->handle($atomRequest, $atomResponse);
        } catch (Throwable $e) {
            $this->app->log->captureThrowable($e, 'openswoole_bridge');
            $atomResponse->statusCode(500, 'Internal Server Error');
            $body = 'Internal Server Error';
        }

        if (\method_exists($rawResponse, 'status')) {
            $rawResponse->status($atomResponse->getStatusCode());
        }

        foreach ($atomResponse->getHeaders() as $headerName => $headerValue) {
            if (\method_exists($rawResponse, 'header')) {
                $rawResponse->header($headerName, $headerValue);
            }
        }

        foreach ($atomResponse->getCookies() as $cookie) {
            if (\method_exists($rawResponse, 'cookie')) {
                $rawResponse->cookie(
                    $cookie['name'],
                    $cookie['value'],
                    $cookie['expires'],
                    $cookie['path'],
                    $cookie['domain'],
                    $cookie['secure'],
                    $cookie['httpOnly'],
                    $cookie['sameSite'],
                );
            }
        }

        if ($atomResponse->hasStream()) {
            $stream = $atomResponse->consumeStream();
            $streamedChunks = '';
            if ($stream !== null && !$atomRequest->isHead()) {
                foreach ($stream as $chunk) {
                    $frame = (string) $chunk;
                    // A stream may stay open for hours and mostly waits.
                    $this->app->db?->releaseConnection();
                    if (\method_exists($rawResponse, 'write')) {
                        $written = $rawResponse->write($frame);
                        if ($written === false) {
                            break;
                        }
                    } else {
                        $streamedChunks .= $frame;
                    }
                }
            }

            if (\method_exists($rawResponse, 'end')) {
                $rawResponse->end($streamedChunks);
            }
            $body = $streamedChunks;
        } elseif (\method_exists($rawResponse, 'end')) {
            $rawResponse->end($body);
        }

        // Client already received the HTTP response; now run post-response async tasks with zero user latency!
        try {
            $this->app->flushAfterResponse();
        } catch (Throwable $postErr) {
            $this->app->log->captureThrowable($postErr, 'openswoole_after_response');
        } finally {
            $this->app->closeVisitorScope();
        }

        return $body;
    }

    /**
     * Starts the native OpenSwoole / Swoole HTTP server loop.
     *
     * @param (callable(object): void)|null $onStart
     */
    public function start(?callable $onStart = null): void
    {
        $serverClass = self::resolveServerClass($this->preferOpenSwoole);
        if ($serverClass === null) {
            throw new RuntimeException(
                'Neither ext-openswoole nor ext-swoole is installed in this PHP runtime. Install openswoole or swoole to start the coroutine HTTP server.',
            );
        }

        if ($this->enableCoroutine) {
            self::enableCoroutineRuntimeHooks($this->preferOpenSwoole);
        }

        $this->app->becomeServer($this->preferOpenSwoole);
        $this->app->rateLimiter->enforceForServer();

        $pidDir = \dirname($this->pidFile);
        if (!\is_dir($pidDir)) {
            \mkdir($pidDir, 0750, true);
        }

        $server = new $serverClass($this->host, $this->port);
        if (\method_exists($server, 'set')) {
            $settings = [
                'max_request' => $this->maxRequest,
                'max_wait_time' => $this->maxWaitTime,
                'enable_coroutine' => $this->enableCoroutine,
                'max_coroutine' => $this->maxCoroutine,
                'pid_file' => $this->pidFile,
                'http_compression' => true,
            ];
            if ($this->workerNum > 0) {
                $settings['worker_num'] = $this->workerNum;
            }
            $server->set($settings);
        }

        if (\method_exists($server, 'on')) {
            $server->on('Start', function (object $srv) use ($onStart): void {
                $this->app->log->info('Atom OpenSwoole/Swoole HTTP server started.', $this->configurationSummary());
                if ($onStart !== null) {
                    $onStart($srv);
                }
            });

            $server->on('Request', function (object $req, object $res): void {
                $this->dispatchRequest($req, $res);
            });
        }

        // Worker processes are copies of this one and must not share its connections to the database and Redis.
        $this->app->db?->close();
        $this->app->cache()->releaseConnections();
        RespConnections::closeIdle();

        if (\method_exists($server, 'start')) {
            $server->start();
        }
    }

    /**
     * Sends a graceful shutdown (`SIGTERM`) or reload (`SIGUSR1`) signal to a running server via its PID file.
     */
    public function sendSignal(int $signal): bool
    {
        $pid = $this->readPid();
        if ($pid === null) {
            return false;
        }

        if (\function_exists('posix_kill')) {
            return \posix_kill($pid, $signal);
        }

        $procCls = $this->preferOpenSwoole
            ? (\class_exists('OpenSwoole\\Process') ? 'OpenSwoole\\Process' : (\class_exists('Swoole\\Process') ? 'Swoole\\Process' : null))
            : (\class_exists('Swoole\\Process') ? 'Swoole\\Process' : (\class_exists('OpenSwoole\\Process') ? 'OpenSwoole\\Process' : null));

        if ($procCls !== null && \method_exists($procCls, 'kill')) {
            return (bool) $procCls::kill($pid, $signal);
        }

        return false;
    }

    public function readPid(): ?int
    {
        if (!\is_file($this->pidFile)) {
            return null;
        }

        $raw = \file_get_contents($this->pidFile);
        if (!\is_string($raw)) {
            return null;
        }

        $trimmed = \trim($raw);
        return \ctype_digit($trimmed) && (int) $trimmed > 0 ? (int) $trimmed : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function configurationSummary(): array
    {
        $resolvedCls = self::resolveServerClass($this->preferOpenSwoole);

        return [
            'preferOpenSwoole' => $this->preferOpenSwoole,
            'resolvedServerClass' => $resolvedCls,
            'extensionInstalled' => $resolvedCls !== null,
            'host' => $this->host,
            'port' => $this->port,
            'workerNum' => $this->workerNum,
            'maxRequest' => $this->maxRequest,
            'maxWaitTime' => $this->maxWaitTime,
            'enableCoroutine' => $this->enableCoroutine,
            'maxCoroutine' => $this->maxCoroutine,
            'pidFile' => $this->pidFile,
            'runningPid' => $this->readPid(),
        ];
    }
}
