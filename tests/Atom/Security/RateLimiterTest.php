<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Cache\InMemoryRedisAdapter;
use Atom\Exception\PayloadTooLargeException;
use Atom\Exception\TooManyRequestsException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Security\RateLimiter;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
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
}
