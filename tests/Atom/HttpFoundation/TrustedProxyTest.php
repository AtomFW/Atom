<?php

declare(strict_types=1);

namespace Tests\Atom\HttpFoundation;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\AccessGuard\AccessGuard;
use Atom\Modules\McpServer\McpServer;
use Atom\Modules\Updater\UpdaterCrypto;
use Atom\Security\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Anyone can send `X-Forwarded-*` headers, so they count only when a proxy from `APP_TRUSTED_PROXIES` sent them.
 */
final class TrustedProxyTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function connections(): iterable
    {
        $https = ['HTTP_X_FORWARDED_PROTO' => 'https'];
        yield 'no proxies configured' => ['', ['REMOTE_ADDR' => '203.0.113.5', ...$https], false];
        yield 'stranger' => ['10.0.0.0/8', ['REMOTE_ADDR' => '203.0.113.5', ...$https], false];
        yield 'proxy given as a range' => ['10.0.0.0/8', ['REMOTE_ADDR' => '10.1.2.3', ...$https], true];
        yield 'proxy given as an address' => ['192.0.2.1, 10.1.2.3', ['REMOTE_ADDR' => '10.1.2.3', ...$https], true];
        yield 'proxy with IPv6' => ['2001:db8::/32', ['REMOTE_ADDR' => '2001:db8::7', ...$https], true];
        yield 'proxy used by a client with HTTP' => ['10.0.0.0/8', ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'http'], false];
        yield 'unknown sender' => ['127.0.0.1', $https, false];
        yield 'own HTTPS' => ['', ['REMOTE_ADDR' => '203.0.113.5', 'HTTPS' => 'on'], true];
        yield 'own HTTPS port' => ['', ['REMOTE_ADDR' => '203.0.113.5', 'SERVER_PORT' => '443'], true];
        yield 'HTTPS switched off' => ['', ['REMOTE_ADDR' => '203.0.113.5', 'HTTPS' => 'off'], false];
    }

    /**
     * @param array<string, mixed> $server
     */
    #[DataProvider('connections')]
    public function testForwardedProtocolCountsOnlyFromTrustedProxy(string $proxies, array $server, bool $isSecure): void
    {
        Request::setTrustedProxies($proxies);
        $request = Request::create(server: ['HTTP_HOST' => 'shop.test', 'REQUEST_URI' => '/', ...$server]);

        self::assertSame($isSecure, $request->isSecure());
        self::assertSame(($isSecure ? 'https' : 'http') . '://shop.test/', $request->getFullUrl());
    }

    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function chains(): iterable
    {
        yield 'client behind a proxy' => ['10.0.0.1', '198.51.100.7', '198.51.100.7'];
        yield 'client behind two proxies' => ['10.0.0.1', '198.51.100.7, 10.0.0.2', '198.51.100.7'];
        yield 'address invented by the client' => ['10.0.0.1', '1.1.1.1, 198.51.100.7', '198.51.100.7'];
        yield 'invented trusted address' => ['10.0.0.1', '10.9.9.9, 198.51.100.7, 10.0.0.2', '198.51.100.7'];
        yield 'nonsense before the client' => ['10.0.0.1', '<script>, 198.51.100.7', '198.51.100.7'];
        yield 'nonsense only' => ['10.0.0.1', 'unknown', '10.0.0.1'];
        yield 'nonsense behind a proxy' => ['10.0.0.1', '1.1.1.1, unknown, 10.0.0.2', '10.0.0.2'];
        yield 'request made by a proxy' => ['10.0.0.1', '10.0.0.3, 10.0.0.2', '10.0.0.3'];
        yield 'no header' => ['10.0.0.1', null, '10.0.0.1'];
        yield 'header from a stranger' => ['203.0.113.5', '1.1.1.1', '203.0.113.5'];
    }

    #[DataProvider('chains')]
    public function testClientAddressIsTheLastOneNotAddedByTrustedProxy(string $remote, ?string $header, string $expected): void
    {
        Request::setTrustedProxies(['10.0.0.0/8']);
        $server = ['REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => $header];
        $request = Request::create(server: \array_filter($server, \is_string(...)));

        self::assertSame($expected, $request->getClientIp(trustProxy: true));
        self::assertSame($remote, $request->getClientIp());
    }

    public function testMissingAddressIsNeverTrusted(): void
    {
        Request::setTrustedProxies('127.0.0.1');
        $request = Request::create(server: ['HTTP_X_FORWARDED_FOR' => '1.1.1.1']);

        self::assertSame('127.0.0.1', $request->getClientIp(trustProxy: true));
    }

    public function testInventedAddressesDoNotBypassTheRateLimit(): void
    {
        Request::setTrustedProxies('10.0.0.0/8');
        $limiter = RateLimiter::fromConfig(['security' => [
            'trustedProxies' => '10.0.0.0/8',
            'rateLimiter' => ['on' => true, 'maxAttempts' => 2, 'enforceInCli' => true],
        ]]);
        $allowed = static function (string $remote, string $forwarded) use ($limiter): bool {
            $request = Request::create(server: ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => $forwarded]);

            return $limiter->checkRequest($request, nowEpoch: 1_700_000_010)->allowed;
        };

        // Every request pretends to come from somewhere else, directly and through the proxy.
        self::assertSame([true, true, false], [$allowed('203.0.113.5', '1.1.1.1'), $allowed('203.0.113.5', '1.1.1.2'), $allowed('203.0.113.5', '1.1.1.3')]);
        self::assertSame(
            [true, true, false],
            [$allowed('10.0.0.1', '2.2.2.1, 198.51.100.7'), $allowed('10.0.0.1', '2.2.2.2, 198.51.100.7'), $allowed('10.0.0.1', '2.2.2.3, 198.51.100.7')],
        );
        self::assertTrue($allowed('10.0.0.1', '198.51.100.8'), 'Another client of the same proxy has its own limit.');
    }

    public function testBlockedAddressIsRecognisedBehindProxy(): void
    {
        $guard = new AccessGuard(['on' => true, 'enforceInCli' => true, 'blockedIps' => '198.51.100.0/24']);
        $blocked = $this->throughProxy('198.51.100.7');

        self::assertFalse($guard->inspect($blocked)->blocked, 'Nobody is believed before the proxy is trusted.');

        Request::setTrustedProxies('10.0.0.1');
        $verdict = $guard->inspect($blocked);
        self::assertTrue($verdict->blocked);
        self::assertSame('198.51.100.7', $verdict->ip);
        self::assertFalse($guard->inspect($this->throughProxy('192.0.2.44'))->blocked, 'Other clients of the same proxy get in.');
    }

    public function testBlockedClientCannotPretendToBeAnotherOne(): void
    {
        Request::setTrustedProxies('10.0.0.1');
        $guard = new AccessGuard([
            'on' => true,
            'enforceInCli' => true,
            'allowedIps' => '192.0.2.44',
            'blockedIps' => '198.51.100.7',
        ]);

        self::assertTrue($guard->inspect($this->throughProxy('192.0.2.44, 198.51.100.7'))->blocked);
        self::assertTrue($guard->inspect($this->direct('198.51.100.7', '192.0.2.44'))->blocked);
    }

    public function testMcpServerChecksTheClientNotTheProxy(): void
    {
        $mcp = new McpServer(['on' => true, 'auth' => ['on' => false, 'allowedIps' => '198.51.100.7']]);

        self::assertFalse($mcp->isClientAuthorized($this->throughProxy('198.51.100.7')), 'The proxy is not trusted yet.');

        Request::setTrustedProxies('10.0.0.1');
        self::assertTrue($mcp->isClientAuthorized($this->throughProxy('198.51.100.7')));
        self::assertFalse($mcp->isClientAuthorized($this->throughProxy('198.51.100.8')));
        self::assertFalse($mcp->isClientAuthorized($this->direct('203.0.113.9', '198.51.100.7')));
    }

    public function testUpdaterEndpointChecksTheClientNotTheProxy(): void
    {
        Request::setTrustedProxies('10.0.0.1');
        $crypto = new UpdaterCrypto(secretKey: UpdaterCrypto::generateSecretKey(), allowedIps: ['198.51.100.7']);

        try {
            $crypto->assertAuthorizedRequest($this->throughProxy('198.51.100.8', 'POST'));
            self::fail('A client outside the list must be refused.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('Client IP is not permitted', $e->getMessage());
        }

        try {
            $crypto->assertAuthorizedRequest($this->throughProxy('198.51.100.7', 'POST'));
            self::fail('The request is not signed.');
        } catch (ForbiddenException $e) {
            self::assertStringNotContainsString('Client IP', $e->getMessage());
        }
    }

    private function throughProxy(string $forwardedFor, string $method = 'GET'): Request
    {
        return $this->direct('10.0.0.1', $forwardedFor, $method);
    }

    private function direct(string $remote, string $forwardedFor, string $method = 'GET'): Request
    {
        return Request::create(server: [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => '/',
            'REMOTE_ADDR' => $remote,
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
        ]);
    }
}
