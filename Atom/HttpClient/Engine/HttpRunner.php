<?php

declare(strict_types=1);

namespace Atom\HttpClient\Engine;

use Atom\Async\Async;
use Atom\Async\Future;
use Atom\HttpClient\FakeHttp;
use Atom\HttpClient\HttpRequest;
use Atom\HttpClient\HttpResponse;
use Atom\HttpClient\HttpStream;
use Atom\Support\RuntimeProbeInterface;
use Closure;
use Psr\SimpleCache\CacheInterface;

/**
 * Shared by all clients created from one root client: owns the engines and turns requests into futures.
 *
 * @internal
 */
final class HttpRunner
{
    private const int MAX_POOLED_ENGINES = 32;

    public private(set) ?FakeHttp $fake = null;
    private ?CurlEngine $engine = null;

    /** @var array<int, CurlEngine> Engine of each running Swoole coroutine */
    private array $coroutineEngines = [];

    /** @var list<CurlEngine> Engines of finished coroutines, kept with their open connections */
    private array $pooledEngines = [];

    /**
     * @param (Closure(): ?RuntimeProbeInterface)|null $probe
     */
    public function __construct(
        private readonly Async $async,
        private readonly EngineSettings $settings,
        public readonly ?CacheInterface $cache = null,
        private readonly ?Closure $probe = null,
    ) {
    }

    /**
     * @return Future<HttpResponse>
     */
    public function send(HttpRequest $request): Future
    {
        $engine = $this->engine();
        /** @var Future<HttpResponse> $answer */
        $answer = $engine->createFuture();
        new Flight($this, $engine, $request, $answer, streaming: false)->start();

        return $answer;
    }

    /**
     * Gives a response to be read while it arrives.
     *
     * @return Future<HttpStream>
     */
    public function open(HttpRequest $request): Future
    {
        $engine = $this->engine();
        /** @var Future<HttpStream> $answer */
        $answer = $engine->createFuture();
        new Flight($this, $engine, $request, $answer, streaming: true)->start();

        return $answer;
    }

    public function useFake(?FakeHttp $fake): void
    {
        $this->fake = $fake;
    }

    public function probe(): ?RuntimeProbeInterface
    {
        return $this->probe !== null ? ($this->probe)() : null;
    }

    public function engine(): CurlEngine
    {
        if (Async::isInSwooleCoroutine()) {
            return $this->coroutineEngine();
        }

        return $this->engine ??= new CurlEngine($this->settings, $this->async->scheduler());
    }

    public function maxConcurrent(): int
    {
        return $this->settings->maxConcurrent;
    }

    /**
     * A cURL multi handle belongs to one Swoole coroutine at a time, so each coroutine borrows an engine
     * and returns it (with its open connections) when it ends.
     */
    private function coroutineEngine(): CurlEngine
    {
        $coroutine = (string) Async::resolveSwooleCoroutineClass();
        $current = $coroutine::getCid();
        $id = \is_int($current) ? $current : 0;

        if (!isset($this->coroutineEngines[$id])) {
            $this->coroutineEngines[$id] = \array_pop($this->pooledEngines) ?? new CurlEngine(
                $this->settings,
                null,
                static function () use ($coroutine): void {
                    Async::pauseCoroutine($coroutine, 0.001);
                },
            );
            $coroutine::defer(function () use ($id): void {
                $engine = $this->coroutineEngines[$id];
                unset($this->coroutineEngines[$id]);
                if (!$engine->hasPending() && \count($this->pooledEngines) < self::MAX_POOLED_ENGINES) {
                    $this->pooledEngines[] = $engine;
                }
            });
        }

        return $this->coroutineEngines[$id];
    }
}
