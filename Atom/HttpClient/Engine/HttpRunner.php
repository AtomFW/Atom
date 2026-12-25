<?php

declare(strict_types=1);

namespace Atom\HttpClient\Engine;

use Atom\Async\Async;
use Atom\Async\Future;
use Atom\HttpClient\FakeHttp;
use Atom\HttpClient\HttpRequest;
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
    ) {}

    /**
     * @return Future<mixed> `HttpResponse`, or `HttpStream` when `$stream` is on
     */
    public function send(HttpRequest $request, bool $stream = false): Future
    {
        return new Flight($this, $this->engine(), $request, $stream)->start();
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
        $id = (int) $coroutine::getCid();

        if (!isset($this->coroutineEngines[$id])) {
            $this->coroutineEngines[$id] = \array_pop($this->pooledEngines) ?? new CurlEngine(
                $this->settings,
                null,
                static function () use ($coroutine): void {
                    $coroutine::sleep(0.001);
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
