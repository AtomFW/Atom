<?php

declare(strict_types=1);

namespace Tests\Atom\HttpClient;

use Atom\Async\Exception\AsyncTimeoutException;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\TimeoutException;
use Atom\HttpClient\HttpResponse;
use Atom\HttpClient\ServerSentEvent;

final class HttpConcurrencyTest extends HttpServerTestCase
{
    public function testPoolRunsInParallelAndKeepsOrderAndKeys(): void
    {
        $this->stats();
        $started = \hrtime(true);
        $results = $this->http->pool([
            'slow' => '/slow?s=0.4',
            'fast' => '/slow?s=0.1',
            'post' => $this->http->request('POST', '/echo', ['a' => 1]),
            'bad' => 'http://127.0.0.1:1/',
            ...\array_fill(0, 26, '/slow?s=0.3'),
        ]);

        self::assertLessThan(1500, self::ms($started), 'One after another it would take over 8 seconds.');
        self::assertGreaterThanOrEqual(28, $this->stats()['peak']);
        self::assertSame(['slow', 'fast', 'post', 'bad', 0], \array_slice(\array_keys(\iterator_to_array($results)), 0, 5));
        self::assertSame('0.4', $results['slow']->json('s'));
        self::assertSame(['bad'], \array_keys($results->errors()));
        self::assertCount(30, $results);
        self::assertFalse($results->allOk());

        $this->expectException(HttpClientException::class);
        $results['bad'];
    }

    public function testConcurrencyLimitsAreKept(): void
    {
        $this->stats();
        $this->http->pool(\array_fill(0, 12, '/slow?s=0.05'), concurrency: 3);
        self::assertSame(3, $this->stats()['peak']);

        $limited = $this->client(['connections' => ['maxPerHost' => 4]]);
        self::assertTrue($limited->pool(\array_fill(0, 12, '/slow?s=0.05'))->allOk());
        self::assertSame(4, $this->stats()['peak']);
    }

    public function testAsCompletedYieldsTheFastestFirstAndReadsGeneratorsGradually(): void
    {
        $order = [];
        foreach ($this->http->asCompleted(['c' => '/slow?s=0.3', 'a' => '/slow?s=0.05', 'b' => '/slow?s=0.15']) as $key => $response) {
            $order[] = $key;
        }
        self::assertSame(['a', 'b', 'c'], $order);

        $produced = 0;
        $endless = (static function () use (&$produced): \Generator {
            while (true) {
                $produced++;
                yield '/echo';
            }
        })();
        $handled = $this->http->each($endless, static function (HttpResponse $response) use (&$seen): bool {
            return ++$seen < 20;
        }, concurrency: 5);
        self::assertSame(20, $handled);
        self::assertLessThan(40, $produced);
        self::assertSame(0, $this->http->diagnostics()['active'], 'Leaving the loop cancels the rest.');
    }

    public function testRaceReturnsTheFirstSuccessAndCancelsTheRest(): void
    {
        $started = \hrtime(true);
        $winner = $this->http->race(['/status?code=500', '/slow?s=5', '/slow?s=0.1', 'http://127.0.0.1:1/']);
        self::assertSame('0.1', $winner->json('s'));
        self::assertLessThan(2500, self::ms($started));

        $this->expectException(HttpClientException::class);
        $this->http->race(['/status?code=500', '/status?code=503']);
    }

    public function testRequestsTravelWhileFibersAndTimersWork(): void
    {
        $started = \hrtime(true);
        $log = [];
        $this->async->run(function () use (&$log): void {
            $tasks = [
                $this->async->spawn(function () use (&$log): void {
                    $log[] = 'http ' . $this->http->get('/slow?s=0.3')->json('s');
                }),
                $this->async->spawn(function () use (&$log): void {
                    foreach ([1, 2] as $i) {
                        $this->async->sleep(0.1);
                        $log[] = "tick {$i}";
                    }
                }),
                $this->async->spawn(function () use (&$log): void {
                    $log[] = 'pool ' . \count($this->http->pool(['/slow?s=0.05', '/slow?s=0.05'])->successful());
                }),
            ];
            $this->async->awaitAll($tasks);
        });

        self::assertSame(['pool 2', 'tick 1', 'tick 2', 'http 0.3'], $log);
        self::assertLessThan(1000, self::ms($started));
    }

    public function testFiberResultDoesNotWaitForAnUnrelatedSlowRequest(): void
    {
        $slow = $this->http->getAsync('/slow?s=3');
        $started = \hrtime(true);
        self::assertSame(7, $this->async->spawn(static fn(): int => 7)->await());
        self::assertLessThan(500, self::ms($started));
        self::assertTrue($slow->cancel());
        self::assertSame(0, $this->http->diagnostics()['active']);
    }

    public function testManyMoreRequestsThanFibersAllowed(): void
    {
        $results = $this->http->pool(\array_fill(0, 3000, '/echo'));
        self::assertCount(3000, $results->successful());
    }

    public function testFutureChainingNestedRequestsAndAwaitTimeout(): void
    {
        $name = $this->http->getAsync('/slow?s=0.05')
            ->then(fn(HttpResponse $first): string => $first->json('s') . $this->http->get('/slow?s=0.02')->json('s'));
        self::assertSame('0.050.02', $name->await());

        $results = $this->http->awaitAll(['a' => $this->http->getAsync('/echo'), 'b' => $this->http->postAsync('/echo', [])]);
        self::assertTrue($results->allOk());

        $pending = $this->http->getAsync('/slow?s=5');
        try {
            $this->async->await($pending, 0.1);
            self::fail('No timeout.');
        } catch (AsyncTimeoutException) {
            self::assertSame(0, $this->http->diagnostics()['active'], 'The abandoned transfer is stopped.');
        }
    }

    public function testManyConditionsAwaitedAtOnce(): void
    {
        $ready = static fn(HttpResponse $response): bool => $response->json('ready') === true;
        $waits = [];
        for ($i = 0; $i < 10; $i++) {
            $waits[$i] = $this->http->waitForAsync("/job?n=3&key=w{$i}", $ready, interval: 0.05, timeout: 5);
        }
        $started = \hrtime(true);
        self::assertSame(\array_fill(0, 10, 4), $this->http->awaitAll($waits)->json('asked'));
        self::assertLessThan(1500, self::ms($started));

        $this->expectException(TimeoutException::class);
        $this->http->waitFor('/job?n=1000&key=never', $ready, interval: 0.02, timeout: 0.2);
    }

    public function testStreamsLinesAndEvents(): void
    {
        $stream = $this->http->stream('GET', '/lines');
        self::assertSame('application/x-ndjson', $stream->header('Content-Type'));
        self::assertSame([['a' => 1], ['a' => 2]], \iterator_to_array($stream->jsonLines(), false));

        $received = [];
        foreach ($this->http->events('/sse') as $event) {
            self::assertInstanceOf(ServerSentEvent::class, $event);
            self::assertSame('tick', $event->event);
            $received[] = [$event->id, $event->json()['n']];
            if (\count($received) === 5) {
                break;
            }
        }
        // The server ends after two events, so reaching the fifth proves reconnection with Last-Event-ID.
        self::assertSame([['1', 1], ['2', 2], ['3', 3], ['4', 4], ['5', 5]], $received);
    }

    public function testStreamPausesForASlowReaderAndEndsWhenDropped(): void
    {
        $bytes = 48_000_000;
        $before = \memory_get_usage();
        $read = 0;
        $peak = 0;
        foreach ($this->http->stream('GET', "/big?bytes={$bytes}") as $chunk) {
            $read += \strlen($chunk);
            $peak = \max($peak, \memory_get_usage() - $before);
            if ($read < 8_000_000) {
                $this->async->sleep(0.005);
            }
        }
        self::assertSame($bytes, $read);
        self::assertLessThan(6_000_000, $peak);

        $stream = $this->http->stream('GET', '/stall');
        self::assertSame('start', $stream->read());
        self::assertSame(1, $this->http->diagnostics()['active']);
        unset($stream);
        self::assertSame(0, $this->http->diagnostics()['active']);

        $this->expectException(TimeoutException::class);
        $this->http->idleTimeout(0.1)->stream('GET', '/stall')->body();
    }

    public function testLongRunningProcessDoesNotLeak(): void
    {
        $round = fn() => $this->http->retry(1, 0.001)->pool(['/echo', '/status?code=500', '/redirect?to=/echo', '/gzip?bytes=1000']);
        for ($i = 0; $i < 30; $i++) {
            $round();
        }
        \gc_collect_cycles();
        \gc_disable();
        try {
            $before = \memory_get_usage();
            for ($i = 0; $i < 100; $i++) {
                $round();
            }
            self::assertLessThan(50_000, \memory_get_usage() - $before, 'Finished requests must free their memory without the cycle collector.');
        } finally {
            \gc_enable();
        }
    }
}
