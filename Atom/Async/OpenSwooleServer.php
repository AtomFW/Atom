<?php

declare(strict_types=1);

namespace Atom\Async;

use Atom\Atom;
use Atom\Cache\RespConnections;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use ReflectionMethod;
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
 * - Serves HTTPS itself when `sslCertFile` and `sslKeyFile` are set; behind a proxy that does it they stay empty.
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
    private readonly string $sslCertFile;
    private readonly string $sslKeyFile;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly Atom $app,
        array $options = [],
    ) {
        $settings = Settings::of($options);
        $this->sslCertFile = $settings->string('sslCertFile');
        $this->sslKeyFile = $settings->string('sslKeyFile');
        $this->host = $settings->string('host', '0.0.0.0');
        $this->port = \clamp($settings->int('port', 9501), 1, 65535);
        $this->workerNum = \clamp($settings->int('workerNum'), 0, 1024);
        $this->maxRequest = \clamp($settings->int('maxRequest', 10_000), 0, 10_000_000);
        $this->maxWaitTime = \clamp($settings->int('maxWaitTime', 30), 1, 3600);
        $this->enableCoroutine = $settings->bool('enableCoroutine', true);
        $this->maxCoroutine = \clamp($settings->int('maxCoroutine', 100_000), 64, 10_000_000);
        $this->preferOpenSwoole = $settings->bool('preferOpenSwoole', true);

        $defaultPid = (Atom::$ROOT_DIR !== '' ? \rtrim(Atom::$ROOT_DIR, '/\\') : \dirname(__DIR__, 2))
            . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'temp' . \DIRECTORY_SEPARATOR . 'openswoole.pid';
        $this->pidFile = $settings->string('pidFile', $defaultPid);
    }

    /**
     * Builds an `OpenSwooleServer` from `config/app.php` (`stateless.openswoole` / `stateless.swoole`).
     *
     * @param array<string, mixed>|null $appConfig
     * @param array<string, mixed> $options Settings that replace those from the configuration
     */
    public static function fromConfig(
        Atom $app,
        ?array $appConfig = null,
        array $options = [],
    ): self {
        $cfg = $appConfig ?? (Config::isLoaded('app') ? Config::get('app') : []);
        $stateless = Settings::of($cfg)->section('stateless');
        $engine = \strtolower(\trim($stateless->string('runtimeEngine', 'openswoole')));

        $swooleCfg = $stateless->section('swoole')->all();
        $openSwooleCfg = $stateless->section('openswoole')->all();

        $preferOpen = $engine === 'openswoole'
            || !empty($openSwooleCfg['on'])
            || (\extension_loaded('openswoole') && $engine !== 'swoole');

        $merged = $preferOpen
            ? \array_replace($swooleCfg, $openSwooleCfg)
            : \array_replace($openSwooleCfg, $swooleCfg);

        $merged['preferOpenSwoole'] = $preferOpen;

        return new self($app, Settings::of(\array_replace($merged, $options))->all());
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
            if (\class_exists($runtimeCls)) {
                try {
                    $ref = new \ReflectionMethod($runtimeCls, 'enableCoroutine');
                    if ($ref->getNumberOfParameters() >= 2 && \defined($runtimeCls . '::HOOK_ALL')) {
                        /** @var int $hookAll */
                        $hookAll = \constant($runtimeCls . '::HOOK_ALL');
                        foreach (['HOOK_FILE', 'HOOK_STDIO'] as $fileHook) {
                            if (\defined("{$runtimeCls}::{$fileHook}")) {
                                $hook = \constant("{$runtimeCls}::{$fileHook}");
                                $hookAll &= \is_int($hook) ? ~$hook : -1;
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
     *
     * @param bool $isHttps True when this server encrypts the connection itself, because the extension does not tell it
     */
    public static function createAtomRequest(object $rawRequest, bool $isHttps = false): Request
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
        if ($isHttps) {
            $normalizedServer['HTTPS'] = 'on';
        }

        $query = Settings::of($rawRequest->get ?? null)->all();
        $post = Settings::of($rawRequest->post ?? null)->all();
        $cookies = Settings::of($rawRequest->cookie ?? null)->all();
        $files = Settings::of($rawRequest->files ?? null)->all();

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
        $atomRequest = self::createAtomRequest($rawRequest, $this->isHttps());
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
            $status = $atomResponse->getStatusCode();
            // OpenSwoole answers 200 to a code it does not know (308, 425, 444), unless it gets a description.
            $rawResponse->status($status, HttpStatus::tryFrom($status)?->reasonPhrase() ?? "Status {$status}");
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

        $httpsSettings = $this->httpsSettings();
        if ($this->enableCoroutine) {
            self::enableCoroutineRuntimeHooks($this->preferOpenSwoole);
        }

        $this->app->becomeServer($this->preferOpenSwoole);
        $this->app->rateLimiter->enforceForServer();

        $pidDir = \dirname($this->pidFile);
        if (!\is_dir($pidDir)) {
            \mkdir($pidDir, 0750, true);
        }

        $server = $this->isHttps()
            ? new $serverClass($this->host, $this->port, self::defaultMode($serverClass), self::flag('SWOOLE_SOCK_TCP') | self::flag('SWOOLE_SSL'))
            : new $serverClass($this->host, $this->port);
        if (\method_exists($server, 'set')) {
            $settings = [
                'max_request' => $this->maxRequest,
                'max_wait_time' => $this->maxWaitTime,
                'enable_coroutine' => $this->enableCoroutine,
                'max_coroutine' => $this->maxCoroutine,
                'pid_file' => $this->pidFile,
                'http_compression' => true,
                ...$httpsSettings,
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

    public function isHttps(): bool
    {
        return $this->sslCertFile !== '' || $this->sslKeyFile !== '';
    }

    /**
     * @return array<string, string|int> Settings of the extension, empty when the server works without encryption
     * @throws RuntimeException When the certificate cannot be used, so the server never starts without it by mistake
     */
    private function httpsSettings(): array
    {
        if (!$this->isHttps()) {
            return [];
        }

        foreach (['sslCertFile' => $this->sslCertFile, 'sslKeyFile' => $this->sslKeyFile] as $name => $file) {
            if ($file === '' || !\is_file($file) || !\is_readable($file)) {
                throw new RuntimeException("HTTPS needs a certificate and its key, but the file from `{$name}` is missing or not readable: '{$file}'.");
            }
        }
        if (\extension_loaded('openssl')) {
            $pem = (string) \file_get_contents($this->sslKeyFile);
            if (\str_contains($pem, 'ENCRYPTED')) {
                throw new RuntimeException('The key from `sslKeyFile` is protected with a passphrase, which the extension cannot open. Use a key without it, readable only by the user of the server.');
            }
            $key = \openssl_pkey_get_private($pem);
            if ($key === false || !\openssl_x509_check_private_key((string) \file_get_contents($this->sslCertFile), $key)) {
                throw new RuntimeException('The key from `sslKeyFile` does not belong to the certificate from `sslCertFile`.');
            }
        }

        return [
            'ssl_cert_file' => $this->sslCertFile,
            'ssl_key_file' => $this->sslKeyFile,
            'ssl_protocols' => self::flag('SWOOLE_SSL_TLSv1_2') | self::flag('SWOOLE_SSL_TLSv1_3'),
        ];
    }

    /**
     * Value of a constant that both extensions define, unless they were built without OpenSSL.
     */
    private static function flag(string $name): int
    {
        $value = \defined($name) ? \constant($name) : null;

        return \is_int($value) ? $value : throw new RuntimeException("The installed extension cannot serve HTTPS, because it has no {$name}.");
    }

    /**
     * Mode of processes that the extension uses when none is given. It has to be given to set the type of the socket.
     */
    private static function defaultMode(string $serverClass): int
    {
        $mode = new ReflectionMethod($serverClass, '__construct')->getParameters()[2]->getDefaultValue();

        return \is_int($mode) ? $mode : self::flag('SWOOLE_PROCESS');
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
            'https' => $this->isHttps(),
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
