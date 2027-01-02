<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Atom\Async\Async;
use Atom\Async\Future;
use Atom\Config\Settings;
use Atom\HttpClient\Engine\EngineSettings;
use Atom\HttpClient\Engine\HttpRunner;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\TimeoutException;
use Atom\HttpClient\Webhook\WebhookReceiver;
use Atom\HttpClient\Webhook\WebhookSigner;
use Atom\Security\SharedCounter;
use Atom\Support\RuntimeProbeInterface;
use Closure;
use CURLFile;
use CURLStringFile;
use Generator;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;
use SplQueue;
use Throwable;
use Time\Duration;

/**
 * Native asynchronous HTTP client (`Atom::$app->http`).
 *
 * Every client is immutable: `baseUrl()`, `withToken()`, `timeout()` and the other settings return a new client,
 * so a configured one can be kept and reused safely. All of them share open connections.
 *
 * - `get()`, `post()`… wait for the response (inside a fiber only that fiber waits);
 * - `getAsync()`, `postAsync()`… return a `Future` at once;
 * - `pool()`, `each()`, `race()`, `asCompleted()` run many requests at the same time.
 *
 * Responses with a 4xx or 5xx status are returned like any other, unless `throwOnError()` is on.
 * A missing response (no connection, timeout, blocked address) is always an exception.
 */
final readonly class HttpClient
{
    /** `CURL_VERSION_HTTP3`, which PHP does not define with libcurl older than 7.66 */
    public const int CURL_FEATURE_HTTP3 = 1 << 25;

    /**
     * @param array<string, mixed> $webhookSources `webhooks` section of `config/http.php`
     * @param (Closure(callable(): mixed): mixed)|null $defer Runs a task after the response has been sent
     */
    private function __construct(
        private HttpRunner $runner,
        private HttpOptions $options,
        #[SensitiveParameter]
        private array $webhookSources = [],
        private ?Closure $defer = null,
    ) {
    }

    /**
     * @param array<string, mixed> $config `config/http.php`
     * @param (Closure(): ?RuntimeProbeInterface)|null $probe
     * @param (Closure(callable(): mixed): mixed)|null $defer
     */
    public static function fromConfig(
        #[SensitiveParameter]
        array $config = [],
        ?Async $async = null,
        ?CacheInterface $cache = null,
        ?Closure $probe = null,
        ?Closure $defer = null,
    ): self {
        $connections = Settings::of($config)->section('connections');
        $persistent = $connections->all()['persistent'] ?? 'auto';
        $settings = new EngineSettings(
            maxConcurrent: $connections->int('maxConcurrent', 256),
            maxPerHost: $connections->int('maxPerHost', 64),
            maxIdleConnections: $connections->int('maxIdle', 128),
            persistent: \is_bool($persistent) ? $persistent : $connections->string('persistent', 'auto'),
        );

        return new self(
            new HttpRunner($async ?? new Async(), $settings, $cache, $probe),
            HttpOptions::fromConfig($config),
            Settings::of($config)->section('webhooks')->all(),
            $defer,
        );
    }

    // ---------------------------------------------------------------- Requests

    /**
     * @param array<string, mixed> $query
     */
    public function get(string $url, array $query = []): HttpResponse
    {
        return $this->getAsync($url, $query)->await();
    }

    /**
     * @param mixed $data Array (JSON by default, see `asForm()`), raw string, or stream resource
     */
    public function post(string $url, #[SensitiveParameter] mixed $data = null): HttpResponse
    {
        return $this->postAsync($url, $data)->await();
    }

    public function put(string $url, #[SensitiveParameter] mixed $data = null): HttpResponse
    {
        return $this->putAsync($url, $data)->await();
    }

    public function patch(string $url, #[SensitiveParameter] mixed $data = null): HttpResponse
    {
        return $this->patchAsync($url, $data)->await();
    }

    public function delete(string $url, #[SensitiveParameter] mixed $data = null): HttpResponse
    {
        return $this->deleteAsync($url, $data)->await();
    }

    /**
     * @param array<string, mixed> $query
     */
    public function head(string $url, array $query = []): HttpResponse
    {
        return $this->sendAsync($this->request('HEAD', $url, null, $query))->await();
    }

    public function options(string $url): HttpResponse
    {
        return $this->sendAsync($this->request('OPTIONS', $url))->await();
    }

    /**
     * Sends a prepared request, or any method: `send('PURGE', '/cache')`.
     */
    public function send(HttpRequest|string $request, string $url = '', #[SensitiveParameter] mixed $data = null): HttpResponse
    {
        return $this->sendAsync($request, $url, $data)->await();
    }

    /**
     * Prepares a request without sending it, for `pool()`, `race()`, and the other methods taking many requests.
     *
     * @param array<string, mixed> $query
     */
    public function request(string $method, string $url, #[SensitiveParameter] mixed $data = null, array $query = []): HttpRequest
    {
        return HttpRequest::build($method, $url, $query, $data, $this->options);
    }

    // ---------------------------------------------------------------- Asynchronous requests

    /**
     * @param array<string, mixed> $query
     * @return Future<HttpResponse>
     */
    public function getAsync(string $url, array $query = []): Future
    {
        return $this->sendAsync($this->request('GET', $url, null, $query));
    }

    /**
     * @return Future<HttpResponse>
     */
    public function postAsync(string $url, #[SensitiveParameter] mixed $data = null): Future
    {
        return $this->sendAsync('POST', $url, $data);
    }

    /**
     * @return Future<HttpResponse>
     */
    public function putAsync(string $url, #[SensitiveParameter] mixed $data = null): Future
    {
        return $this->sendAsync('PUT', $url, $data);
    }

    /**
     * @return Future<HttpResponse>
     */
    public function patchAsync(string $url, #[SensitiveParameter] mixed $data = null): Future
    {
        return $this->sendAsync('PATCH', $url, $data);
    }

    /**
     * @return Future<HttpResponse>
     */
    public function deleteAsync(string $url, #[SensitiveParameter] mixed $data = null): Future
    {
        return $this->sendAsync('DELETE', $url, $data);
    }

    /**
     * Starts a request and returns at once. The request travels while the caller does something else,
     * and is completed by `await()`, by waiting for any other request, or by the running event loop.
     *
     * @return Future<HttpResponse>
     */
    public function sendAsync(HttpRequest|string $request, string $url = '', #[SensitiveParameter] mixed $data = null): Future
    {
        $future = $this->launch(\is_string($request) ? $this->request($request, $url, $data) : $request);
        $this->runner->engine()->kick();

        return $future;
    }

    // ---------------------------------------------------------------- Many requests at once

    /**
     * Sends many requests at the same time and waits for all of them. A failed one does not stop the others.
     *
     * ```php
     * $results = $http->pool([
     *     'user'  => 'https://api.example/user/7',
     *     'order' => $http->request('POST', 'https://api.example/orders', ['id' => 7]),
     * ]);
     * $results['user']->json('name');
     * ```
     *
     * @param iterable<array-key, HttpRequest|string> $requests Requests or GET addresses; a generator is read gradually
     * @param int $concurrency Limit of simultaneous requests (`0` = limits from the configuration only)
     */
    public function pool(iterable $requests, int $concurrency = 0): HttpResults
    {
        $results = [];
        $order = [];
        $tracked = (static function () use ($requests, &$order): Generator {
            foreach ($requests as $key => $request) {
                $order[$key] = true;
                yield $key => $request;
            }
        })();

        foreach ($this->asCompleted($tracked, $concurrency) as $key => $result) {
            $results[$key] = $result;
        }

        // Results come in the order of completion; give them back in the order of the requests.
        $sorted = [];
        foreach (\array_keys($order) as $key) {
            if (isset($results[$key])) {
                $sorted[$key] = $results[$key];
            }
        }

        return new HttpResults($sorted);
    }

    /**
     * Runs the callback for every result as soon as it arrives. Results are not kept, so it suits very long lists.
     *
     * @param iterable<array-key, HttpRequest|string> $requests
     * @param callable(HttpResponse|Throwable, array-key): mixed $callback Returning `false` cancels the remaining requests
     * @return int Number of results processed
     */
    public function each(iterable $requests, callable $callback, int $concurrency = 0): int
    {
        $processed = 0;
        foreach ($this->asCompleted($requests, $concurrency) as $key => $result) {
            $processed++;
            if ($callback($result, $key) === false) {
                break;
            }
        }

        return $processed;
    }

    /**
     * Yields results in the order they arrive: the fastest server first.
     * Leaving the loop early cancels the remaining requests.
     *
     * @param iterable<array-key, HttpRequest|string> $requests
     * @return Generator<array-key, HttpResponse|Throwable>
     */
    public function asCompleted(iterable $requests, int $concurrency = 0): Generator
    {
        // Twice the engine limit keeps its queue filled without reading an endless generator into memory.
        $limit = $concurrency > 0 ? $concurrency : $this->runner->maxConcurrent() * 2;
        $source = (static fn(): Generator => yield from $requests)();
        $engine = $this->runner->engine();

        /** @var SplQueue<array{0: array-key, 1: HttpResponse|Throwable, 2: int}> $done */
        $done = new SplQueue();

        /** @var \ArrayObject<string, mixed> $state */
        $state = new \ArrayObject(['waiter' => null]);

        /** @var array<int, Future<mixed>> $pending */
        $pending = [];

        try {
            while (true) {
                while (\count($pending) < $limit && $source->valid()) {
                    $key = $source->key();
                    $request = $source->current();
                    try {
                        $future = $this->launch(\is_string($request) ? $this->request('GET', $request) : $request);
                    } catch (HttpClientException $e) {
                        $future = Future::rejected($e);
                    }

                    $id = \spl_object_id($future);
                    $pending[$id] = $future;
                    $future->onSettle(static function (Future $settled) use ($key, $id, $done, $state): void {
                        $done->enqueue([$key, $settled->getError() ?? $settled->await(), $id]);
                        $waiter = $state['waiter'];
                        $state['waiter'] = null;
                        if ($waiter instanceof Future) {
                            $waiter->resolve(true);
                        }
                    });
                    $source->next();
                }

                if ($pending === []) {
                    return;
                }

                if ($done->isEmpty()) {
                    $arrival = $engine->createFuture();
                    $state['waiter'] = $arrival;
                    $arrival->await();
                }

                while (!$done->isEmpty()) {
                    [$key, $result, $id] = $done->dequeue();
                    unset($pending[$id]);
                    yield $key => $result;
                }
            }
        } finally {
            foreach ($pending as $future) {
                $future->cancel('The remaining requests are no longer needed.');
            }
        }
    }

    /**
     * Sends all requests at once, returns the first successful (2xx) response, and cancels the rest.
     * Useful for mirrors and for the fastest of several equivalent sources.
     *
     * @param iterable<array-key, HttpRequest|string> $requests
     */
    public function race(iterable $requests): HttpResponse
    {
        $last = null;
        foreach ($this->asCompleted($requests) as $result) {
            if ($result instanceof HttpResponse && $result->ok()) {
                return $result;
            }
            $last = $result;
        }

        if ($last instanceof HttpResponse) {
            $last->throw();
        }

        throw $last instanceof Throwable
            ? $last
            : new HttpClientException('None of the requests returned a successful response.');
    }

    /**
     * Waits for requests started earlier with `getAsync()`, `postAsync()`…
     *
     * @param array<array-key, Future<HttpResponse>> $futures
     */
    public function awaitAll(array $futures): HttpResults
    {
        $results = [];
        foreach ($futures as $key => $future) {
            try {
                $results[$key] = $future->await();
            } catch (Throwable $e) {
                $results[$key] = $e;
            }
        }

        return new HttpResults($results);
    }

    // ---------------------------------------------------------------- Waiting for a condition

    /**
     * Repeats a request until the condition is met, for example until a remote job is finished.
     *
     * @param callable(HttpResponse): bool $until
     * @throws TimeoutException When the condition is not met in time
     */
    public function waitFor(
        HttpRequest|string $request,
        callable $until,
        Duration|int|float $interval = 1.0,
        Duration|int|float $timeout = 60.0,
    ): HttpResponse {
        return $this->waitForAsync($request, $until, $interval, $timeout)->await();
    }

    /**
     * Asynchronous `waitFor()`: any number of conditions can be awaited at the same time.
     *
     * @param callable(HttpResponse): bool $until
     * @return Future<HttpResponse>
     */
    public function waitForAsync(
        HttpRequest|string $request,
        callable $until,
        Duration|int|float $interval = 1.0,
        Duration|int|float $timeout = 60.0,
    ): Future {
        $prepared = \is_string($request) ? $this->request('GET', $request) : $request;
        $pause = \max(0.01, HttpOptions::seconds($interval));
        $engine = $this->runner->engine();
        /** @var Future<HttpResponse> $result */
        $result = $engine->createFuture();

        /** @var \ArrayObject<string, mixed> $state */
        $state = new \ArrayObject(['request' => null, 'timer' => null, 'ask' => null]);

        $deadline = $engine->delay(HttpOptions::seconds($timeout), static function () use ($result, $prepared): void {
            $result->reject(new TimeoutException("The awaited condition of {$prepared->safeUrl()} was not met in time."));
        });

        $ask = function () use ($prepared, $until, $pause, $engine, $result, $state): void {
            $asked = $this->launch($prepared);
            $state['request'] = $asked;
            $asked->onSettle(static function (Future $settled) use ($until, $pause, $engine, $result, $state): void {
                if ($result->isSettled()) {
                    return;
                }
                try {
                    $response = $settled->await();
                    if ($until($response)) {
                        $result->resolve($response);
                        return;
                    }
                } catch (Throwable $e) {
                    $result->reject($e);
                    return;
                }
                $askAgain = $state['ask'];
                if ($askAgain instanceof Closure) {
                    $state['timer'] = $engine->delay(\max($pause, $response->retryAfter() ?? 0.0), static function () use ($askAgain): void {
                        $askAgain();
                    });
                }
            });
        };
        $state['ask'] = $ask;

        $result->onSettle(static function () use ($engine, $deadline, $state): void {
            $engine->cancelDelay($deadline);
            if (\is_int($state['timer'])) {
                $engine->cancelDelay($state['timer']);
            }
            $state['ask'] = null;
            if ($state['request'] instanceof Future) {
                $state['request']->cancel('The awaited condition is settled.');
            }
        });

        $ask();
        $engine->kick();

        return $result;
    }

    // ---------------------------------------------------------------- Streams and files

    /**
     * Opens a response to be read while it arrives: `foreach ($http->stream('GET', $url)->lines() as $line)`.
     */
    public function stream(string $method, string $url, #[SensitiveParameter] mixed $data = null): HttpStream
    {
        return $this->streamAsync($method, $url, $data)->await();
    }

    /**
     * @return Future<HttpStream>
     */
    public function streamAsync(string $method, string $url, #[SensitiveParameter] mixed $data = null): Future
    {
        $future = $this->runner->open($this->request($method, $url, $data));
        $this->runner->engine()->kick();

        return $future;
    }

    /**
     * Listens to Server-Sent Events. After a lost connection it reconnects and asks for the events missed since
     * (`Last-Event-ID`). Leave the loop to stop listening.
     *
     * @param int $maxReconnects Consecutive failed reconnections after which the error is thrown
     * @return Generator<int, ServerSentEvent>
     */
    public function events(string $url, int $maxReconnects = 10): Generator
    {
        $lastId = '';
        $pause = 3.0;
        $failures = 0;

        while (true) {
            $client = $this->accept('text/event-stream')->withHeader('Cache-Control', 'no-cache');
            $client = $lastId !== '' ? $client->withHeader('Last-Event-ID', $lastId) : $client;

            try {
                $stream = $client->stream('GET', $url);
                if ($stream->status() === 204) {
                    return; // The server asks to stop
                }
                if ($stream->response->isClientError()) {
                    $stream->throw();
                }
                if ($stream->ok()) {
                    foreach ($stream->events() as $event) {
                        $failures = 0;
                        $lastId = $event->id;
                        $pause = $event->retryMs !== null ? \min($event->retryMs / 1000, 60.0) : $pause;
                        yield $event;
                    }
                }
                $error = new HttpClientException("The event stream of {$stream->response->safeUrl()} keeps closing.");
            } catch (Exception\ConnectionException $e) {
                $error = $e;
            }

            if (++$failures > $maxReconnects) {
                throw $error;
            }
            $this->pause($pause);
        }
    }

    /**
     * Downloads straight to a file with constant memory use. The file appears only when it is complete.
     */
    public function download(string $url, string $path): HttpResponse
    {
        return $this->downloadAsync($url, $path)->await();
    }

    /**
     * @return Future<HttpResponse>
     */
    public function downloadAsync(string $url, string $path): Future
    {
        return $this->saveTo($path)->throwOnError()->withoutTotalTimeout()->getAsync($url);
    }

    /**
     * Downloads many files at the same time.
     *
     * @param iterable<string, string> $files Destination path => URL
     */
    public function downloadMany(iterable $files, int $concurrency = 16): HttpResults
    {
        $requests = (function () use ($files): Generator {
            foreach ($files as $path => $url) {
                yield $path => $this->saveTo((string) $path)->throwOnError()->withoutTotalTimeout()->request('GET', $url);
            }
        })();

        return $this->pool($requests, $concurrency);
    }

    /**
     * Sends a file as the raw request body, read from disk gradually.
     */
    public function upload(string $url, string $path, string $method = 'PUT', string $contentType = 'application/octet-stream'): HttpResponse
    {
        $file = \is_file($path) ? \fopen($path, 'rb') : false;
        if ($file === false) {
            throw new HttpClientException('The file to upload could not be read.');
        }

        try {
            return $this->withHeader('Content-Type', $contentType)->withoutTotalTimeout()->send($method, $url, $file);
        } finally {
            \fclose($file);
        }
    }

    // ---------------------------------------------------------------- Client settings

    /**
     * Relative addresses are resolved below this URL, including its path.
     */
    public function baseUrl(string $url): self
    {
        return $this->with(['baseUrl' => \trim($url)]);
    }

    public function withHeader(string $name, #[SensitiveParameter] string $value): self
    {
        return $this->derive($this->options->withHeader($name, $value));
    }

    /**
     * @param array<string, string> $headers
     */
    public function withHeaders(#[SensitiveParameter] array $headers): self
    {
        $options = $this->options;
        foreach ($headers as $name => $value) {
            $options = $options->withHeader($name, $value);
        }

        return $this->derive($options);
    }

    public function withoutHeader(string $name): self
    {
        $headers = $this->options->headers;
        unset($headers[\strtolower($name)]);

        return $this->with(['headers' => $headers]);
    }

    public function userAgent(string $agent): self
    {
        return $this->withHeader('User-Agent', $agent);
    }

    public function accept(string $contentType): self
    {
        return $this->withHeader('Accept', $contentType);
    }

    public function acceptJson(): self
    {
        return $this->accept('application/json');
    }

    /**
     * Bearer token by default: `withToken($token)`, or another scheme: `withToken($key, 'ApiKey')`.
     */
    public function withToken(#[SensitiveParameter] string $token, string $type = 'Bearer'): self
    {
        return $this->withHeader('Authorization', \trim($type . ' ' . $token));
    }

    public function withBasicAuth(string $user, #[SensitiveParameter] string $password): self
    {
        return $this->withHeader('Authorization', 'Basic ' . \base64_encode($user . ':' . $password));
    }

    public function withDigestAuth(string $user, #[SensitiveParameter] string $password): self
    {
        return $this->with(['auth' => ['type' => 'digest', 'user' => $user, 'password' => $password]]);
    }

    /**
     * Marks the request so that the server executes it only once, which also makes retrying a POST safe.
     */
    public function withIdempotencyKey(#[SensitiveParameter] string $key): self
    {
        return $this->withHeader('Idempotency-Key', $key);
    }

    /**
     * Parameters added to every URL.
     *
     * @param array<string, mixed> $query
     */
    public function withQuery(#[SensitiveParameter] array $query): self
    {
        return $this->with(['query' => [...$this->options->query, ...$query]]);
    }

    /**
     * @param array<string, string> $cookies
     */
    public function withCookies(#[SensitiveParameter] array $cookies): self
    {
        return $this->with(['cookies' => [...$this->options->cookies, ...$cookies]]);
    }

    /**
     * Keeps cookies between requests, for example after logging in to another site.
     */
    public function withCookieJar(CookieJar $jar): self
    {
        return $this->with(['cookieJar' => $jar]);
    }

    /**
     * Array data is sent as JSON (default).
     */
    public function asJson(): self
    {
        return $this->with(['bodyFormat' => 'json']);
    }

    /**
     * Array data is sent like a regular HTML form.
     */
    public function asForm(): self
    {
        return $this->with(['bodyFormat' => 'form']);
    }

    public function asMultipart(): self
    {
        return $this->with(['bodyFormat' => 'multipart']);
    }

    /**
     * Adds a file from disk to the form.
     */
    public function attachFile(string $field, string $path, ?string $fileName = null, ?string $mimeType = null): self
    {
        if (!\is_file($path)) {
            throw new HttpClientException("The file attached as '{$field}' does not exist.");
        }

        return $this->withAttachment($field, new CURLFile($path, $mimeType ?? 'application/octet-stream', $fileName ?? \basename($path)));
    }

    /**
     * Adds a file with the given contents to the form.
     */
    public function attach(string $field, #[SensitiveParameter] string $contents, string $fileName, string $mimeType = 'application/octet-stream'): self
    {
        return $this->withAttachment($field, new CURLStringFile($contents, $fileName, $mimeType));
    }

    /**
     * Longest time of one attempt including redirects.
     */
    public function timeout(Duration|int|float $total, Duration|int|float|null $connect = null): self
    {
        return $this->with(['timeout' => HttpOptions::seconds($total)]
            + ($connect !== null ? ['connectTimeout' => HttpOptions::seconds($connect)] : []));
    }

    /**
     * Longest silence of a streamed response.
     */
    public function idleTimeout(Duration|int|float $timeout): self
    {
        return $this->with(['idleTimeout' => HttpOptions::seconds($timeout)]);
    }

    /**
     * Repeats failed requests: broken connections and statuses 408, 425, 429, 500, 502, 503, 504.
     * Pauses grow exponentially and respect `Retry-After`.
     *
     * @param int $times Additional attempts
     * @param bool $anyMethod Also repeat POST and PATCH, which the server may already have executed
     */
    public function retry(
        int $times = 3,
        Duration|int|float $baseDelay = 0.1,
        Duration|int|float $maxDelay = 10.0,
        bool $anyMethod = false,
    ): self {
        return $this->with(['retry' => new RetryPolicy(
            retries: \clamp($times, 0, 100),
            baseDelay: HttpOptions::seconds($baseDelay),
            maxDelay: HttpOptions::seconds($maxDelay),
            anyMethod: $anyMethod,
        )]);
    }

    public function withoutRetry(): self
    {
        return $this->with(['retry' => new RetryPolicy()]);
    }

    public function maxRedirects(int $count): self
    {
        return $this->with(['maxRedirects' => \clamp($count, 0, 50)]);
    }

    /**
     * Returns 3xx responses instead of following them.
     */
    public function withoutRedirects(): self
    {
        return $this->maxRedirects(0);
    }

    /**
     * Limit of a (decompressed) response kept in memory (`0` = unlimited).
     */
    public function maxResponseBytes(int $bytes): self
    {
        return $this->with(['maxResponseBytes' => \max(0, $bytes)]);
    }

    /**
     * 4xx and 5xx responses are thrown as `RequestException`.
     */
    public function throwOnError(bool $throw = true): self
    {
        return $this->with(['throw' => $throw]);
    }

    /**
     * Keeps successful GET responses for the given time. Requests differing in address, headers, or cookies are separate.
     */
    public function cache(Duration|int|float $ttl): self
    {
        return $this->with(['cacheTtl' => HttpOptions::seconds($ttl)]);
    }

    /**
     * Writes a successful body to a file path or an open stream instead of memory.
     *
     * @param resource|string $target
     */
    public function saveTo(mixed $target): self
    {
        if (!\is_resource($target) && (!\is_string($target) || $target === '')) {
            throw new HttpClientException('A file path or an open stream is required.');
        }

        return $this->with(['sink' => $target]);
    }

    /**
     * @param callable(int $downloaded, int $downloadTotal, int $uploaded, int $uploadTotal): mixed $callback Bytes; totals are 0 when unknown
     */
    public function onProgress(callable $callback): self
    {
        return $this->with(['onProgress' => $callback(...)]);
    }

    /**
     * Runs before sending. The callback may return a changed request, for example one with a signature header.
     *
     * @param callable(HttpRequest): (HttpRequest|null) $callback
     */
    public function beforeSending(callable $callback): self
    {
        return $this->with(['beforeSending' => [...$this->options->beforeSending, $callback(...)]]);
    }

    /**
     * Runs after every response. The callback may return a changed response.
     *
     * @param callable(HttpResponse, HttpRequest): mixed $callback
     */
    public function afterResponse(callable $callback): self
    {
        return $this->with(['afterResponse' => [...$this->options->afterResponse, $callback(...)]]);
    }

    /**
     * `auto` (HTTP/2 when the server supports it), `1.0`, `1.1`, `2`, `3`, or `2-direct` (HTTP/2 without TLS).
     * HTTP/3 falls back to `auto` when the installed cURL does not support it.
     */
    public function httpVersion(string $version): self
    {
        return $this->with(['httpVersion' => \strtolower(\trim($version))]);
    }

    public function withProxy(#[SensitiveParameter] string $url, string $except = ''): self
    {
        return $this->with(['proxy' => $url !== '' ? $url : null, 'noProxy' => $except]);
    }

    /**
     * Client certificate (mTLS) as PEM files.
     */
    public function withClientCertificate(string $certificate, ?string $key = null, #[SensitiveParameter] ?string $password = null): self
    {
        return $this->with(['clientCertificate' => $certificate, 'clientKey' => $key, 'clientKeyPassword' => $password]);
    }

    /**
     * Trusts the certificate authorities from this file, for example a private company CA.
     */
    public function withCaFile(string $path): self
    {
        return $this->with(['verify' => $path]);
    }

    /**
     * Accepts only a server with this public key (`sha256//…`).
     */
    public function withPinnedPublicKey(string $pin): self
    {
        return $this->with(['pinnedPublicKey' => $pin]);
    }

    /**
     * Switches TLS verification off. Anyone on the way can then read and change the data: local tests only.
     */
    public function withoutTlsVerification(): self
    {
        return $this->with(['verify' => false]);
    }

    /**
     * Allows addresses in private networks: all of them, or only the listed hosts, `*.suffix` patterns, and CIDR ranges.
     */
    public function allowPrivateNetwork(string ...$hosts): self
    {
        if ($hosts === []) {
            return $this->with(['blockPrivateNetworks' => false]);
        }

        $hosts = \array_map(\strtolower(...), \array_values($hosts));

        return $this->with(['allowedPrivateHosts' => [...$this->options->allowedPrivateHosts, ...$hosts]]);
    }

    /**
     * Only public addresses, regardless of the configuration. Use it whenever the URL comes from a user.
     */
    public function onlyPublicNetwork(): self
    {
        return $this->with(['blockPrivateNetworks' => true, 'allowedPrivateHosts' => []]);
    }

    /**
     * Additional cURL options, for cases without a dedicated method.
     *
     * @param array<int, mixed> $options
     */
    public function withCurlOptions(#[SensitiveParameter] array $options): self
    {
        return $this->with(['curl' => $options + $this->options->curl]);
    }

    /**
     * Runs the callback only when the condition is true: `->when($token !== '', fn($http) => $http->withToken($token))`.
     *
     * @param callable(self): self $callback
     */
    public function when(bool $condition, callable $callback): self
    {
        return $condition ? $callback($this) : $this;
    }

    // ---------------------------------------------------------------- Webhooks

    /**
     * Receiver of webhooks from another site, configured under `webhooks` in `config/http.php`.
     */
    public function webhooks(string $source = 'default'): WebhookReceiver
    {
        $config = $this->webhookSources[$source] ?? null;
        if (!\is_array($config)) {
            throw new HttpClientException("There is no webhook source '{$source}' in config/http.php.");
        }

        return WebhookReceiver::fromConfig($source, Settings::of($config)->all(), $this->runner->cache, $this->defer, SharedCounter::inRuntime('webhooks'));
    }

    /**
     * Sends a signed webhook (Standard Webhooks). It is retried, because its identifier lets the receiver skip duplicates.
     */
    public function sendWebhook(string $url, mixed $payload, #[SensitiveParameter] string $secret, ?string $id = null): HttpResponse
    {
        return $this->sendWebhookAsync($url, $payload, $secret, $id)->await();
    }

    /**
     * @return Future<HttpResponse>
     */
    public function sendWebhookAsync(string $url, mixed $payload, #[SensitiveParameter] string $secret, ?string $id = null): Future
    {
        $client = $this->options->retry->retries > 0 ? $this : $this->retry(3, 0.5);

        // Signed before sending rather than here, because the signature covers the final body.
        return $client->with(['retry' => $client->options->retry->forAnyMethod()])
            ->beforeSending(static fn(HttpRequest $request): HttpRequest => WebhookSigner::sign($request, $secret, $id))
            ->postAsync($url, $payload);
    }

    // ---------------------------------------------------------------- Tests and diagnostics

    /**
     * Replaces the network with prepared responses for this client and all clients sharing its connections.
     *
     * ```php
     * $fake = $http->fake([
     *     'GET https://api.example/users/*' => ['name' => 'Anna'],   // JSON
     *     'https://api.example/busy'        => [503, 503, 'done'],   // successive answers
     *     '*'                               => 404,
     * ]);
     * ```
     *
     * @param array<string, mixed>|callable(HttpRequest): mixed $responses
     */
    public function fake(array|callable $responses = ['*' => 200]): FakeHttp
    {
        $fake = new FakeHttp(\is_callable($responses) ? $responses(...) : $responses);
        $this->runner->useFake($fake);

        return $fake;
    }

    public function stopFaking(): void
    {
        $this->runner->useFake(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function diagnostics(): array
    {
        $version = Settings::of(\curl_version());
        $features = $version->int('features');

        return [
            ...$this->runner->engine()->stats(),
            'curl' => $version->string('version'),
            'tls' => $version->string('ssl_version'),
            'http2' => ($features & \CURL_VERSION_HTTP2) !== 0,
            'http3' => ($features & self::CURL_FEATURE_HTTP3) !== 0,
            'faked' => $this->runner->fake !== null,
        ];
    }

    /**
     * @return Future<HttpResponse>
     */
    private function launch(HttpRequest $request): Future
    {
        return $this->runner->send($request);
    }

    private function pause(float $seconds): void
    {
        $future = $this->runner->engine()->createFuture();
        $this->runner->engine()->delay($seconds, static fn() => $future->resolve(true));
        $future->await();
    }

    private function withAttachment(string $field, CURLFile|CURLStringFile $file): self
    {
        return $this->with(['attachments' => [...$this->options->attachments, ['name' => $field, 'file' => $file]]]);
    }

    private function withoutTotalTimeout(): self
    {
        // A large file may take long, but a transfer slower than 1 B/s for the idle time is considered dead.
        return $this->with([
            'timeout' => 0.0,
            'curl' => $this->options->curl + [
                \CURLOPT_LOW_SPEED_LIMIT => 1,
                \CURLOPT_LOW_SPEED_TIME => (int) \ceil($this->options->idleTimeout),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function with(#[SensitiveParameter] array $changes): self
    {
        return $this->derive($this->options->with($changes));
    }

    private function derive(HttpOptions $options): self
    {
        return clone($this, ['options' => $options]);
    }
}
