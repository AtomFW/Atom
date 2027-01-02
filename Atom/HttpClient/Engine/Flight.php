<?php

declare(strict_types=1);

namespace Atom\HttpClient\Engine;

use Atom\Async\Future;
use Atom\Config\Settings;
use Atom\HttpClient\Exception\ConnectionException;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\RequestException;
use Atom\HttpClient\Exception\ResponseTooLargeException;
use Atom\HttpClient\Exception\TimeoutException;
use Atom\HttpClient\Exception\TooManyRedirectsException;
use Atom\HttpClient\HttpClient;
use Atom\HttpClient\HttpRequest;
use Atom\HttpClient\HttpResponse;
use Atom\HttpClient\HttpStream;
use Atom\HttpClient\UrlGuard;
use Atom\Security\SecretMasker;
use CurlHandle;
use Throwable;
use Uri\WhatWg\Url;
use WeakReference;

/**
 * Life of one request: hooks, cache, attempts, redirects, and the settlement of its future.
 *
 * It is a state machine moved forward by engine callbacks, so thousands of requests need no fibers.
 *
 * @internal
 */
final class Flight
{
    private const array REDIRECTS = [301, 302, 303, 307, 308];

    /** Options which carry the safety and the operation of the client itself */
    private const array RESERVED_CURL_OPTIONS = [
        \CURLOPT_URL,
        \CURLOPT_WRITEFUNCTION,
        \CURLOPT_HEADERFUNCTION,
        \CURLOPT_RETURNTRANSFER,
        \CURLOPT_HEADER,
        \CURLOPT_FOLLOWLOCATION,
        \CURLOPT_PROTOCOLS,
        \CURLOPT_SHARE,
        \CURLOPT_PRIVATE,
        \CURLOPT_FILE,
        \CURLOPT_WRITEHEADER,
    ];

    /** Options which choose the connected address. They are reserved only where the address is pinned, see `addressOptions()` */
    private const array ADDRESS_CURL_OPTIONS = [
        \CURLOPT_CONNECT_TO,
        \CURLOPT_RESOLVE,
        \CURLOPT_UNIX_SOCKET_PATH,
        \CURLOPT_PROXY,
        \CURLOPT_PRE_PROXY,
    ];

    private UrlGuard $guard;
    private ?Transfer $transfer = null;
    private bool $streamOpen = false;

    /** @var WeakReference<HttpStream>|null Only the caller owns the stream: dropping it ends the transfer */
    private ?WeakReference $stream = null;
    private ?int $timer = null;

    private int $attempt = 0;
    private int $deadlineNs = 0;

    /** @var list<string> */
    private array $redirects = [];
    private string $body = '';
    private int $receivedBytes = 0;
    private bool $discardBody = false;

    /** @var resource|null */
    private mixed $sinkHandle = null;
    private ?string $sinkPart = null;
    private ?int $sinkOffset = null;
    private ?int $uploadOffset = null;
    private ?string $cacheKey = null;
    private string $span = '';

    /**
     * @param Future<HttpResponse>|Future<HttpStream> $future Gets `HttpStream` when `$streaming` is on, otherwise `HttpResponse`
     */
    public function __construct(
        private readonly HttpRunner $runner,
        private readonly CurlEngine $engine,
        private HttpRequest $request,
        private Future $future,
        private readonly bool $streaming,
    ) {
    }

    public function start(): void
    {
        $this->future->onSettle(function (Future $future): void {
            $this->dispose($future);
        });

        $probe = $this->runner->probe();
        if ($probe !== null) {
            $this->span = $probe->startSpan('http.request', 'http', meta: [
                'method' => $this->request->method,
                'url' => $this->request->safeUrl(),
            ]);
        }

        try {
            foreach ($this->request->options->beforeSending as $hook) {
                $changed = $hook($this->request);
                $this->request = $changed instanceof HttpRequest ? $changed : $this->request;
            }

            $options = $this->request->options;
            $this->guard = new UrlGuard($options->blockPrivateNetworks, $options->allowedPrivateHosts);

            if (!$this->answerFromCache()) {
                $this->nextAttempt();
            }
        } catch (Throwable $e) {
            $this->future->reject($e);
        }
    }

    private function nextAttempt(): void
    {
        $this->attempt++;
        $timeout = $this->request->options->timeout;
        $this->deadlineNs = $timeout > 0.0 && !$this->streaming ? \hrtime(true) + (int) ($timeout * 1e9) : 0;
        $this->transmit();
    }

    /**
     * Sends the current request: the first hop of an attempt or the target of a redirect.
     */
    private function transmit(): void
    {
        $this->body = '';
        $this->receivedBytes = 0;
        $this->discardBody = false;

        $fake = $this->runner->fake;
        if ($fake === null) {
            $this->guard->checkUrl($this->request->url);
        }

        $options = $fake === null ? $this->curlOptions() : [];
        $transfer = new Transfer(
            options: $options,
            hostKey: self::origin($this->request->url),
            onDone: function (Transfer $done): void {
                $this->guarded(fn() => $this->onDone($done))();
            },
            onStart: $this->onStart(...),
            onBody: $this->onBody(...),
            challengeAuth: $this->request->options->auth !== null,
        );
        $this->transfer = $transfer;

        // A stream has no total timeout, but its headers have to come in the regular time.
        if ($this->streaming && $this->request->options->timeout > 0.0) {
            $this->replaceTimer($this->request->options->timeout, function (): void {
                $this->future->reject(new TimeoutException("No response from {$this->request->safeUrl()} in time."));
            });
        }

        if ($fake === null) {
            $this->engine->submit($transfer);
            return;
        }

        $result = $fake->respond($this->request);
        $this->engine->postpone(static function () use ($transfer, $result): void {
            self::simulate($transfer, $result);
        });
    }

    /**
     * Plays a prepared response through the same path as a real one.
     */
    private static function simulate(Transfer $transfer, HttpResponse|Throwable $result): void
    {
        if ($transfer->aborted) {
            return;
        }

        try {
            if ($result instanceof Throwable) {
                $transfer->errno = $result instanceof ConnectionException ? \CURLE_COULDNT_CONNECT : 0;
                $transfer->failure = $result;
            } else {
                $transfer->status = $result->status;
                $transfer->headers = $result->headers;
                $transfer->protocol = '1.1';
                $transfer->start();
                if ($result->body !== '') {
                    $transfer->receiveBody($result->body);
                }
            }
        } catch (Throwable $e) {
            $transfer->failure = $e;
        }

        ($transfer->onDone)($transfer);
    }

    private function onStart(Transfer $transfer): void
    {
        $response = $this->response($transfer);
        if ($this->isFollowed($response) || $this->retryDelay($response) !== null) {
            $this->discardBody = true;
            return;
        }

        if ($this->streaming) {
            $this->openStream($transfer, $response);
        } elseif ($this->request->options->sink !== null && $response->ok()) {
            $this->openSink();
        }
    }

    private function onBody(string $chunk, Transfer $transfer): void
    {
        if ($this->streamOpen) {
            $this->stream?->get()?->push($chunk);
            return;
        }

        if ($this->sinkHandle !== null) {
            if (\fwrite($this->sinkHandle, $chunk) !== \strlen($chunk)) {
                throw new HttpClientException('The response body could not be written to its destination.');
            }
            return;
        }

        $this->receivedBytes += \strlen($chunk);
        $limit = $this->request->options->maxResponseBytes;
        if ($limit > 0 && $this->receivedBytes > $limit) {
            throw new ResponseTooLargeException("The response body is larger than {$limit} bytes.");
        }
        if (!$this->discardBody) {
            $this->body .= $chunk;
        }
    }

    private function onDone(Transfer $transfer): void
    {
        if ($this->streamOpen) {
            $failed = $transfer->failure !== null || $transfer->errno !== 0;
            $this->stream?->get()?->finish($failed ? $this->exception($transfer) : null);
            $this->transfer = null;
            return;
        }

        if ($this->future->isSettled()) {
            return;
        }

        if ($transfer->errno !== 0 || $transfer->failure !== null) {
            $retryable = $transfer->failure === null || $transfer->failure instanceof ConnectionException;
            $delay = $retryable
                ? $this->request->options->retry->delayAfter($this->request, $this->attempt, $transfer->errno, null)
                : null;
            $delay !== null && $this->canRepeat() ? $this->retryAfter($delay) : $this->future->reject($this->exception($transfer));
            return;
        }

        $response = $this->response($transfer);
        $this->request->options->cookieJar?->store($this->request->url, $response->headers['set-cookie'] ?? []);

        if ($this->isFollowed($response)) {
            $this->follow($response);
            return;
        }

        $delay = $this->retryDelay($response);
        if ($delay !== null) {
            $this->retryAfter($delay);
            return;
        }

        $this->settle($response->with(['body' => $this->body, 'savedTo' => $this->closeSink()]));
    }

    private function settle(HttpResponse $response): void
    {
        foreach ($this->request->options->afterResponse as $hook) {
            $changed = $hook($response, $this->request);
            $response = $changed instanceof HttpResponse ? $changed : $response;
        }

        if ($this->cacheKey !== null && $response->status === 200 && !$response->fromCache) {
            $this->runner->cache?->set($this->cacheKey, [
                'status' => $response->status,
                'headers' => $response->headers,
                'body' => $response->body,
                'url' => $response->url,
                'httpVersion' => $response->httpVersion,
            ], (int) \ceil($this->request->options->cacheTtl));
        }

        if ($this->request->options->throw && $response->failed()) {
            $this->future->reject(new RequestException($response));
            return;
        }

        $this->future->resolve($response);
    }

    private function retryDelay(HttpResponse $response): ?float
    {
        $delay = $this->request->options->retry->delayAfter($this->request, $this->attempt, 0, $response);

        return $delay !== null && $this->canRepeat() ? $delay : null;
    }

    /**
     * An uploaded stream which cannot be rewound can be sent only once.
     */
    private function canRepeat(): bool
    {
        $body = $this->request->body;

        return !\is_resource($body) || \stream_get_meta_data($body)['seekable'];
    }

    private function retryAfter(float $delay): void
    {
        $this->discardSink();
        $this->replaceTimer($this->runner->fake !== null ? 0.0 : $delay, $this->guarded($this->nextAttempt(...)));
    }

    private function isFollowed(HttpResponse $response): bool
    {
        return $this->request->options->maxRedirects > 0
            && \in_array($response->status, self::REDIRECTS, true)
            && ($response->header('Location') ?? '') !== '';
    }

    private function follow(HttpResponse $response): void
    {
        if (\count($this->redirects) >= $this->request->options->maxRedirects) {
            throw new TooManyRedirectsException(
                "{$this->request->safeUrl()} redirected more than {$this->request->options->maxRedirects} times.",
            );
        }

        $target = Url::parse($response->headers['location'][0], Url::parse($this->request->url));
        if ($target === null || !\in_array($target->getScheme(), ['http', 'https'], true)) {
            throw new HttpClientException("{$this->request->safeUrl()} redirected to an unsupported address.");
        }

        $url = $target->withUsername(null)->withPassword(null)->withFragment(null)->toAsciiString();
        $method = $this->request->method;
        $toGet = ($response->status === 303 && $method !== 'HEAD')
            || (\in_array($response->status, [301, 302], true) && $method === 'POST');
        $keepBody = !$toGet;
        if ($keepBody && !$this->canRepeat()) {
            throw new HttpClientException('A redirect requires sending the uploaded stream again, but it cannot be rewound.');
        }

        $headers = $this->request->headers;
        if ($toGet) {
            unset($headers['content-type'], $headers['content-length'], $headers['content-encoding']);
        }

        // Tokens and cookies meant for one site must not be handed to another one.
        $sameOrigin = self::origin($url) === self::origin($this->request->url);
        if (!$sameOrigin) {
            $masker = new SecretMasker();
            $headers = \array_filter(
                $headers,
                static fn(string $name): bool => !\in_array($name, ['authorization', 'proxy-authorization', 'cookie', 'host'], true)
                    && !$masker->isSensitiveKey($name),
                \ARRAY_FILTER_USE_KEY,
            );
        }

        $this->redirects[] = $this->request->url;
        $this->request = $this->request->redirectedTo($toGet ? 'GET' : $method, $url, $headers, $keepBody, $sameOrigin);
        $this->transmit();
    }

    private function openStream(Transfer $transfer, HttpResponse $response): void
    {
        $this->cancelTimer();
        $engine = $this->engine;
        $stream = new HttpStream(
            response: $response,
            engine: $engine,
            idleTimeout: $this->request->options->idleTimeout,
            flow: static function (bool $pause) use ($engine, $transfer): void {
                $pause ? $engine->pause($transfer) : $engine->resume($transfer);
            },
            abort: static fn() => $engine->abort($transfer),
        );

        $this->streamOpen = true;
        $this->stream = WeakReference::create($stream);

        $future = $this->future;
        $engine->postpone(static fn() => $future->resolve($stream));
    }

    private function openSink(): void
    {
        $sink = $this->request->options->sink;
        if (\is_resource($sink)) {
            if (\stream_get_meta_data($sink)['seekable']) {
                $this->sinkOffset ??= (int) \ftell($sink);
                \fseek($sink, $this->sinkOffset);
                \ftruncate($sink, \max(0, $this->sinkOffset));
            }
            $this->sinkHandle = $sink;
            return;
        }

        // The target appears only once it is complete.
        $this->sinkPart = $sink . '.' . \bin2hex(\random_bytes(6)) . '.part';
        $handle = \fopen($this->sinkPart, 'xb');
        if ($handle === false) {
            $this->sinkPart = null;
            throw new HttpClientException('The destination file could not be created.');
        }
        $this->sinkHandle = $handle;
    }

    private function closeSink(): ?string
    {
        $handle = $this->sinkHandle;
        $this->sinkHandle = null;
        if ($handle === null) {
            return null;
        }

        if ($this->sinkPart === null) {
            \fflush($handle);
            return null; // The stream belongs to the caller
        }

        $part = $this->sinkPart;
        $target = (string) $this->request->options->sink;
        if (!\fclose($handle) || !\rename($part, $target)) {
            throw new HttpClientException('The downloaded file could not be saved.');
        }
        $this->sinkPart = null;

        return $target;
    }

    private function discardSink(): void
    {
        if ($this->sinkPart !== null) {
            if (\is_resource($this->sinkHandle)) {
                \fclose($this->sinkHandle);
            }
            if (\is_file($this->sinkPart)) {
                \unlink($this->sinkPart);
            }
        }
        $this->sinkHandle = null;
        $this->sinkPart = null;
    }

    private function answerFromCache(): bool
    {
        $options = $this->request->options;
        if (
            $options->cacheTtl <= 0.0
            || $this->runner->cache === null
            || $this->request->method !== 'GET'
            || $this->streaming
            || $options->sink !== null
            || $options->cookieJar !== null
            || $options->auth !== null
        ) {
            return false;
        }

        // Headers and cookies are part of the key: answers for different users never mix.
        $this->cacheKey = 'http.' . \hash('sha256', \serialize([$this->request->url, $this->request->headers, $options->cookies]));
        $cached = $this->runner->cache->get($this->cacheKey);
        if (!\is_array($cached)) {
            return false;
        }

        $saved = Settings::of($cached);
        $headers = [];
        foreach ($saved->section('headers')->all() as $name => $values) {
            $headers[$name] = Settings::texts((array) $values);
        }
        $this->settle(new HttpResponse(
            status: $saved->int('status'),
            headers: $headers,
            body: $saved->string('body'),
            url: $saved->string('url'),
            httpVersion: $saved->string('httpVersion'),
            attempts: 0,
            fromCache: true,
        ));

        return true;
    }

    private function response(Transfer $transfer): HttpResponse
    {
        $info = Settings::of($transfer->info);
        $ms = static fn(string $key): float => \round($info->float($key) / 1000, 3);

        return new HttpResponse(
            status: $transfer->status,
            headers: $transfer->headers,
            url: $this->request->url,
            method: $this->request->method,
            httpVersion: $transfer->protocol,
            timings: $transfer->info === [] ? [] : [
                'dns' => $ms('namelookup_time_us'),
                'connect' => $ms('connect_time_us'),
                'tls' => $ms('appconnect_time_us'),
                'firstByte' => $ms('starttransfer_time_us'),
                'total' => $ms('total_time_us'),
            ],
            attempts: $this->attempt,
            redirects: $this->redirects,
        );
    }

    private function exception(Transfer $transfer): Throwable
    {
        if ($transfer->failure !== null) {
            return $transfer->failure;
        }

        $message = "{$this->request->method} {$this->request->safeUrl()} failed: {$transfer->error}";

        return $transfer->errno === \CURLE_OPERATION_TIMEOUTED
            ? new TimeoutException($message, $transfer->errno)
            : new ConnectionException($message, $transfer->errno);
    }

    /**
     * An exception raised while the request is handled settles its future instead of breaking the event loop.
     *
     * @param \Closure(): void $step
     * @return \Closure(): void
     */
    private function guarded(\Closure $step): \Closure
    {
        return function () use ($step): void {
            try {
                $step();
            } catch (Throwable $e) {
                $this->future->reject($e);
            }
        };
    }

    /**
     * Runs when the future settles for any reason, including a timeout or cancellation by the caller.
     *
     * @param Future<HttpResponse>|Future<HttpStream> $future
     */
    private function dispose(Future $future): void
    {
        $this->cancelTimer();
        if (!$this->streamOpen) {
            if ($this->transfer !== null) {
                $this->engine->abort($this->transfer);
            }
            $this->discardSink();
        }

        if ($this->span !== '') {
            $this->runner->probe()?->endSpan($this->span, [
                'status' => $this->transfer->status ?? 0,
                'attempts' => $this->attempt,
            ], $future->getError());
        }

        // Break the reference cycles, so that memory is freed at once in long-running processes. An open stream
        // stays in the settled future, therefore the flight must not hold that future while the transfer lasts.
        if ($this->streamOpen) {
            $this->future = new Future();
        } else {
            $this->transfer = null;
        }
    }

    private function replaceTimer(float $seconds, \Closure $callback): void
    {
        $this->cancelTimer();
        $this->timer = $this->engine->delay($seconds, function () use ($callback): void {
            $this->timer = null;
            $callback();
        });
    }

    private function cancelTimer(): void
    {
        if ($this->timer !== null) {
            $this->engine->cancelDelay($this->timer);
            $this->timer = null;
        }
    }

    private static function origin(string $url): string
    {
        \preg_match('~^[a-z]+://[^/?#]+~', $url, $match);

        return $match[0] ?? '';
    }

    /**
     * @return array<int, mixed>
     */
    private function curlOptions(): array
    {
        $request = $this->request;
        $options = $request->options;

        $headers = $request->headers;
        $cookies = [...($options->cookieJar?->for($request->url) ?? []), ...$options->cookies];
        if ($cookies !== []) {
            $pairs = [];
            foreach ($cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $line = \implode('; ', [...(isset($headers['cookie']) ? [$headers['cookie'][1]] : []), ...$pairs]);
            if (\strpbrk($line, "\r\n\0") !== false) {
                throw new HttpClientException('Cookies cannot contain line breaks.');
            }
            $headers['cookie'] = ['Cookie', $line];
        }

        $lines = [];
        foreach ($headers as [$name, $value]) {
            $lines[] = $value === '' ? $name . ';' : $name . ': ' . $value;
        }
        if (!isset($headers['expect'])) {
            $lines[] = 'Expect:'; // Otherwise cURL may wait up to a second for "100 Continue"
        }
        if (!isset($headers['content-type']) && $request->body !== null && !\is_array($request->body)) {
            $lines[] = 'Content-Type:'; // Do not let cURL label raw data as a form
        }

        $timeoutMs = 0;
        if ($this->deadlineNs > 0) {
            $timeoutMs = (int) \ceil(($this->deadlineNs - \hrtime(true)) / 1e6);
            if ($timeoutMs <= 0) {
                throw new TimeoutException("{$request->method} {$request->safeUrl()} did not finish in time.");
            }
        }

        $curl = [
            \CURLOPT_URL => $request->url,
            \CURLOPT_HTTPHEADER => $lines,
            \CURLOPT_NOSIGNAL => true,
            \CURLOPT_CONNECTTIMEOUT_MS => (int) \ceil($options->connectTimeout * 1000),
            \CURLOPT_TIMEOUT_MS => $timeoutMs,
            \CURLOPT_ACCEPT_ENCODING => '', // Everything this cURL can decode
            \CURLOPT_TCP_KEEPALIVE => 1,
            \CURLOPT_SSL_VERIFYPEER => $options->verify !== false,
            \CURLOPT_SSL_VERIFYHOST => $options->verify !== false ? 2 : 0,
            \CURLOPT_SSLVERSION => \CURL_SSLVERSION_TLSv1_2,
            \CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
            // An empty string also switches off proxies from environment variables.
            \CURLOPT_PROXY => $options->proxy ?? '',
        ] + self::protocolOptions() + $this->methodOptions() + $this->versionOptions();

        if (\is_string($options->verify)) {
            $curl[\CURLOPT_CAINFO] = $options->verify;
        }
        if ($options->proxy !== null && $options->noProxy !== '') {
            $curl[\CURLOPT_NOPROXY] = $options->noProxy;
        }
        if ($options->clientCertificate !== null) {
            $curl[\CURLOPT_SSLCERT] = $options->clientCertificate;
        }
        if ($options->clientKey !== null) {
            $curl[\CURLOPT_SSLKEY] = $options->clientKey;
        }
        if ($options->clientKeyPassword !== null) {
            $curl[\CURLOPT_KEYPASSWD] = $options->clientKeyPassword;
        }
        if ($options->pinnedPublicKey !== null) {
            $curl[\CURLOPT_PINNEDPUBLICKEY] = $options->pinnedPublicKey;
        }
        if ($options->auth !== null) {
            $curl[\CURLOPT_HTTPAUTH] = match ($options->auth['type']) {
                'digest' => \CURLAUTH_DIGEST,
                'ntlm' => \CURLAUTH_NTLM,
                'negotiate' => \CURLAUTH_NEGOTIATE,
            };
            $curl[\CURLOPT_USERNAME] = $options->auth['user'];
            $curl[\CURLOPT_PASSWORD] = $options->auth['password'];
        }


        $progress = $options->onProgress;
        if ($progress !== null) {
            $curl[\CURLOPT_NOPROGRESS] = false;
            $curl[\CURLOPT_XFERINFOFUNCTION] = function (CurlHandle $handle, int $total, int $done, int $upTotal, int $upDone) use ($progress): int {
                try {
                    $progress($done, $total, $upDone, $upTotal);
                    return 0;
                } catch (Throwable $e) {
                    if ($this->transfer !== null) {
                        $this->transfer->failure ??= $e;
                    }
                    return 1;
                }
            };
        }

        // Behind a proxy the connected address is the proxy, chosen by the administrator.
        $checkAddress = $options->proxy === null && $this->guard->mustCheckAddress($request->url);
        $reserved = [
            ...self::RESERVED_CURL_OPTIONS,
            ...(\defined('CURLOPT_PROTOCOLS_STR') ? [\CURLOPT_PROTOCOLS_STR] : []),
            ...(\defined('CURLOPT_PREREQFUNCTION') ? [\CURLOPT_PREREQFUNCTION] : ($checkAddress ? self::ADDRESS_CURL_OPTIONS : [])),
        ];
        if (\array_intersect(\array_keys($options->curl), $reserved) !== []) {
            throw new HttpClientException('These cURL options are managed by the HTTP client and cannot be overridden.');
        }

        return $options->curl + ($checkAddress ? $this->addressOptions() : []) + $curl;
    }

    /**
     * @return array<int, mixed>
     */
    private static function protocolOptions(): array
    {
        return \defined('CURLOPT_PROTOCOLS_STR') // Since libcurl 7.85
            ? [\CURLOPT_PROTOCOLS_STR => 'http,https']
            : [\CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS];
    }

    /**
     * Stops the request when its host turns out to have a private address.
     *
     * libcurl older than 7.80 cannot ask about the address before sending. There the name is resolved first (this waits
     * for DNS), and cURL gets the checked address, so another DNS answer cannot change the target any more.
     *
     * @return array<int, mixed>
     */
    private function addressOptions(): array
    {
        if (!\defined('CURLOPT_PREREQFUNCTION')) {
            $ip = $this->guard->resolve($this->request->url);

            return [\CURLOPT_CONNECT_TO => [\str_contains($ip, ':') ? "::[{$ip}]:" : "::{$ip}:"]];
        }

        return [\CURLOPT_PREREQFUNCTION => function (CurlHandle $handle, string $ip): int {
            try {
                $this->guard->checkAddress($this->request->url, $ip);
                return \CURL_PREREQFUNC_OK;
            } catch (Throwable $e) {
                if ($this->transfer !== null) {
                    $this->transfer->failure = $e;
                }
                return \CURL_PREREQFUNC_ABORT;
            }
        }];
    }

    /**
     * @return array<int, mixed>
     */
    private function methodOptions(): array
    {
        $method = $this->request->method;
        $body = $this->request->body;

        if (\is_resource($body)) {
            $seekable = \stream_get_meta_data($body)['seekable'];
            if ($seekable) {
                $this->uploadOffset ??= (int) \ftell($body);
                \fseek($body, $this->uploadOffset);
            }
            $size = \fstat($body)['size'] ?? 0;

            return [\CURLOPT_UPLOAD => true, \CURLOPT_CUSTOMREQUEST => $method, \CURLOPT_INFILE => $body]
                + ($seekable && $size > 0 ? [\CURLOPT_INFILESIZE => $size - (int) $this->uploadOffset] : []);
        }

        if ($method === 'HEAD') {
            return [\CURLOPT_NOBODY => true];
        }
        if ($method === 'POST') {
            return [\CURLOPT_POST => true, \CURLOPT_POSTFIELDS => $body ?? ''];
        }
        if ($body !== null) {
            return [\CURLOPT_POSTFIELDS => $body, \CURLOPT_CUSTOMREQUEST => $method];
        }

        return $method === 'GET' ? [\CURLOPT_HTTPGET => true] : [\CURLOPT_CUSTOMREQUEST => $method];
    }

    /**
     * @return array<int, mixed>
     */
    private function versionOptions(): array
    {
        $version = $this->request->options->httpVersion;
        if ($version === '3' && (Settings::of(\curl_version())->int('features') & HttpClient::CURL_FEATURE_HTTP3) === 0) {
            $version = 'auto'; // This cURL build has no QUIC
        }

        return match ($version) {
            '1.0' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_1_0],
            '1.1' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_1_1],
            '2-direct' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE, \CURLOPT_PIPEWAIT => true],
            '3' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_3, \CURLOPT_PIPEWAIT => true],
            // PIPEWAIT: wait for the first connection and share it instead of opening one per request.
            'auto', '2' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_2TLS]
                + (\str_starts_with($this->request->url, 'https:') ? [\CURLOPT_PIPEWAIT => true] : []),
            default => throw new HttpClientException("Unknown HTTP version '{$version}'."),
        };
    }
}
