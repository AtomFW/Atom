<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Atom;
use Atom\Cache\InMemoryRedisAdapter;
use Atom\Exception\PayloadTooLargeException;
use Atom\Exception\TooManyRequestsException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\T4LOG;
use Atom\Security\RateLimiter;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        Request::allowBearer(true);
    }

    protected function tearDown(): void
    {
        Request::allowBearer(false);
    }

    public function testMissingRedisIsWrittenToTheLog(): void
    {
        $previous = isset(Atom::$app) ? Atom::$app : null;
        $log = $this->createMock(T4LOG::class);
        $log->expects(self::once())->method('warning')->with(self::stringContains('Redis does not answer'));
        $app = new \ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = $log;
        Atom::$app = $app;

        try {
            RateLimiter::fromConfig(
                ['security' => ['rateLimiter' => ['driver' => 'redis']]],
                ['choices' => ['redis' => ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.05]]],
            );
        } finally {
            if ($previous !== null) {
                Atom::$app = $previous;
            }
        }
    }

    public function testServerStartedFromTheCommandLineCountsRequests(): void
    {
        $limiter = RateLimiter::fromConfig(['security' => [
            'trustedProxies' => ['10.0.0.1'],
            'rateLimiter' => ['maxAttempts' => 1, 'driver' => 'memory'],
        ]]);
        $address = '198.51.100.' . \random_int(1, 254);
        $request = Request::create(server: ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => $address]);

        self::assertSame('bypass', $limiter->checkRequest($request)->bucketKey);

        $limiter->enforceForServer();
        $now = \time() + \random_int(86_400, 8_640_000);
        self::assertTrue($limiter->checkRequest($request, nowEpoch: $now)->allowed);
        self::assertFalse($limiter->checkRequest($request, nowEpoch: $now)->allowed);
        $limiter->reset('ip:' . $address, nowEpoch: $now);
    }

    public function testEnforcesQuotaEmitsHeadersExemptsTrustedIpsAndBlocksOversizedPayloads(): void
    {
        $limiter = new RateLimiter(
            enabled: true,
            defaultMaxAttempts: 2,
            defaultDecay: 60,
            redis: new InMemoryRedisAdapter(),
            exemptIps: ['10.0.0.99'],
            enforceInCli: true,
            maxBodyBytes: 128,
        );

        $req = Request::create(server: ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.5'], rawBody: '{"a":1}');
        $res = Response::createIsolated();
        $now = 1_700_000_010;

        $d1 = $limiter->enforceRequest($req, $res, 'global', $now);
        self::assertTrue($d1->allowed);
        self::assertSame(1, $d1->remaining);
        self::assertSame('2', $res->getHeader('X-RateLimit-Limit'));
        self::assertSame('1', $res->getHeader('X-RateLimit-Remaining'));

        $d2 = $limiter->enforceRequest($req, $res, 'global', $now);
        self::assertTrue($d2->allowed);
        self::assertSame(0, $d2->remaining);

        // 3rd request within the same window MUST throw TooManyRequestsException (HTTP 429)
        try {
            $limiter->enforceRequest($req, $res, 'global', $now);
            self::fail('Expected TooManyRequestsException on 3rd attempt');
        } catch (TooManyRequestsException $e) {
            self::assertSame(429, $e->getCode());
            self::assertGreaterThan(0, $e->retryAfterSeconds());
            self::assertNotNull($res->getHeader('Retry-After'));
        }

        // Exempt internal IP passes without quota exhaustion
        $exemptReq = Request::create(server: ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '10.0.0.99']);
        self::assertTrue($limiter->enforceRequest($exemptReq, Response::createIsolated(), 'global', $now)->allowed);

        // Resetting client bucket restores quota immediately
        $limiter->reset('ip:203.0.113.5', 'global', $now);
        self::assertTrue($limiter->enforceRequest($req, Response::createIsolated(), 'global', $now)->allowed);

        // Oversized payload triggers HTTP 413 before body parsing
        $hugeReq = Request::create(
            server: ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.8', 'CONTENT_LENGTH' => '4096'],
        );
        $this->expectException(PayloadTooLargeException::class);
        $limiter->enforceRequest($hugeReq, Response::createIsolated(), 'global', $now);
    }

    public function testInventedTokensDoNotGiveANewQuota(): void
    {
        $limiter = self::limiter(5);

        foreach (['HTTP_AUTHORIZATION' => 'Bearer %s', 'HTTP_X_API_KEY' => '%s'] as $header => $format) {
            $allowed = 0;
            for ($i = 0; $i < 100; $i++) {
                $request = Request::create(server: [
                    'REQUEST_METHOD' => 'GET',
                    'REMOTE_ADDR' => '203.0.113.5',
                    $header => \sprintf($format, \bin2hex(\random_bytes(8))),
                ]);
                $allowed += (int) $limiter->checkRequest($request, nowEpoch: 1_700_000_010)->allowed;
            }
            self::assertSame($header === 'HTTP_AUTHORIZATION' ? 5 : 0, $allowed, $header);
        }
    }

    public function testPathWithItsOwnLimitIsNotStoppedByOtherRequests(): void
    {
        $limiter = self::limiter(5)->limitPathSeparately('/_atom/keys', 'keys', 3, 60);
        $isAllowed = static function (string $path) use ($limiter): bool {
            $request = Request::create(server: ['REQUEST_URI' => $path, 'REMOTE_ADDR' => '203.0.113.5']);
            try {
                return $limiter->enforceRequest($request, Response::createIsolated(), nowEpoch: 1_700_000_010)->allowed;
            } catch (TooManyRequestsException) {
                return false;
            }
        };

        self::assertSame([true, true, true, true, true, false], \array_map($isAllowed, \array_fill(0, 6, '/shop')));
        self::assertSame([true, true, true, false], \array_map($isAllowed, \array_fill(0, 4, '/_atom/keys')));
    }

    public function testOneTokenHasOneQuotaOnManyAddresses(): void
    {
        $limiter = self::limiter(5);
        $allowed = 0;
        for ($i = 0; $i < 20; $i++) {
            $request = Request::create(server: ['REMOTE_ADDR' => "203.0.113.{$i}", 'HTTP_AUTHORIZATION' => 'Bearer same']);
            $allowed += (int) $limiter->checkRequest($request, nowEpoch: 1_700_000_010)->allowed;
        }

        self::assertSame(5, $allowed);
    }

    public function testAddressesOfOneIpv6NetworkShareTheQuota(): void
    {
        self::assertSame('192.0.2.1', RateLimiter::networkOf('192.0.2.1'));
        self::assertSame('192.0.2.1', RateLimiter::networkOf('::ffff:192.0.2.1'));
        self::assertSame('2001:db8:1:2::/64', RateLimiter::networkOf('2001:db8:1:2:aaaa::1'));
        self::assertSame('unknown', RateLimiter::networkOf('unknown'));

        $limiter = self::limiter(5);
        $allowed = 0;
        for ($i = 1; $i <= 20; $i++) {
            $request = Request::create(server: ['REMOTE_ADDR' => \sprintf('2001:db8:1:2::%x', $i)]);
            $allowed += (int) $limiter->checkRequest($request, nowEpoch: 1_700_000_010)->allowed;
        }
        self::assertSame(5, $allowed);
    }

    public function testBodyLargerThanDeclaredIsRefused(): void
    {
        $limiter = new RateLimiter(enforceInCli: true, maxBodyBytes: 128);
        $request = Request::create(
            server: ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.8', 'CONTENT_LENGTH' => '1'],
            rawBody: \str_repeat('a', 129),
        );

        $this->expectException(PayloadTooLargeException::class);
        $limiter->enforceRequest($request, Response::createIsolated());
    }

    public function testOnlyTheLongestUnusedAddedPoliciesAreForgotten(): void
    {
        $limiter = self::limiter(1000);
        $limiter->registerPolicy('kept', 7, 60, isPermanent: true);
        $request = Request::create(server: ['REMOTE_ADDR' => '203.0.113.9']);
        $limitOf = static fn(string $policy): int => $limiter->checkRequest($request, $policy)->limit;

        foreach (\range(1, 128) as $number) {
            $limiter->registerPolicy("added-{$number}", $number, 60);
        }
        self::assertSame([1, 2, 128], [$limitOf('added-1'), $limitOf('added-2'), $limitOf('added-128')]);

        $limiter->registerPolicy('added-129', 129, 60);
        $limiter->registerPolicy('added-130', 130, 60);

        self::assertSame([1, 2, 129, 130], \array_map($limitOf, ['added-1', 'added-2', 'added-129', 'added-130']));
        self::assertSame([1000, 1000, 5], \array_map($limitOf, ['added-3', 'added-4', 'added-5']), 'Forgotten ones have the common limit.');
        self::assertSame([7, 1000], \array_map($limitOf, ['kept', 'global']));
    }

    private static function limiter(int $attempts): RateLimiter
    {
        return new RateLimiter(defaultMaxAttempts: $attempts, defaultDecay: 60, enforceInCli: true);
    }
}
