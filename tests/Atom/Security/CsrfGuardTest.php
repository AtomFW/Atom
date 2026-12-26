<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\Security\CsrfGuard;
use Atom\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsrfGuardTest extends TestCase
{
    private const string COOKIE = 'ATOM-SESSID';

    protected function setUp(): void
    {
        Request::allowBearer(true);
    }

    protected function tearDown(): void
    {
        Request::allowBearer(false);
        Request::setTrustedProxies('');
    }

    /**
     * @return iterable<string, array{0: bool, 1: array<string, string>, 2?: bool, 3?: string, 4?: string, 5?: bool}>
     */
    public static function requests(): iterable
    {
        yield 'form of the same site' => [true, ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://shop.example']];
        yield 'address typed by the visitor' => [true, ['Sec-Fetch-Site' => 'none']];
        yield 'form of another site' => [false, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example']];
        yield 'form of another site without a session (forced sign-in)' => [false, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example'], false];
        yield 'another subdomain' => [false, ['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://blog.shop.example']];
        yield 'older browser, the same site' => [true, ['Origin' => 'https://shop.example']];
        yield 'older browser, another site' => [false, ['Origin' => 'https://evil.example']];
        yield 'older browser, another port' => [false, ['Origin' => 'http://shop.example:8080']];
        yield 'similar host' => [false, ['Origin' => 'https://shop.example.evil.example']];
        yield 'hidden origin' => [false, ['Origin' => 'null']];
        yield 'hidden origin without a session' => [false, ['Origin' => 'null'], false];
        yield 'only the address of the previous page' => [true, ['Referer' => 'https://shop.example/form?x=1']];
        yield 'only the address of a foreign page' => [false, ['Referer' => 'https://evil.example/shop.example']];
        yield 'program without a session' => [true, [], false];
        yield 'session without any information about the source' => [false, []];
        yield 'Bearer token' => [true, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example', 'Authorization' => 'Bearer abc']];
        yield 'API key' => [true, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example', 'X-API-Key' => 'abc']];
        yield 'password remembered by the browser' => [false, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example', 'Authorization' => 'Basic YTpi']];
        yield 'trusted site' => [true, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://panel.example']];
        yield 'public address behind a proxy' => [true, ['Origin' => 'https://public.example']];
        yield 'page excepted in the configuration' => [true, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://bank.example'], true, '/payment/return/15'];
        yield 'path that only contains the excepted one' => [false, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://bank.example'], true, '/x/payment/return/15'];
        yield 'public API without cookies' => [true, ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'cors', 'Origin' => 'https://any.example'], false, '/atpi/x', '*'];
        yield 'public API with the session of the visitor' => [false, ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'cors', 'Origin' => 'https://any.example'], true, '/atpi/x', '*'];
        yield 'form sent to a public API' => [false, ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate', 'Origin' => 'https://any.example'], false, '/atpi/x', '*'];
        yield 'API for one site with cookies' => [true, ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'cors', 'Origin' => 'https://app.example'], true, '/atpi/x', 'https://app.example', true];
        yield 'API for one site called by another' => [false, ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'cors', 'Origin' => 'https://any.example'], false, '/atpi/x', 'https://app.example', true];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('requests')]
    public function testOnlyRequestsOfThisSiteChangeAnything(
        bool $isAllowed,
        array $headers,
        bool $hasSession = true,
        string $path = '/profile',
        string $corsOrigin = '',
        bool $corsCredentials = false,
    ): void {
        $guard = new CsrfGuard(
            trustedOrigins: ['https://panel.example'],
            exceptPaths: ['/payment/return/*'],
            appUrl: 'https://public.example/shop',
            sessionCookie: self::COOKIE,
        );

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $request = self::request($method, $headers, $hasSession, $path);
            self::assertSame($isAllowed, self::isAccepted($guard, $request, new Session(), $corsOrigin, $corsCredentials), $method);
        }
        self::assertTrue(self::isAccepted($guard, self::request('GET', $headers, $hasSession, $path), new Session()));
    }

    public function testTokenOfTheVisitorIsAcceptedInTheFieldAndInTheHeader(): void
    {
        $guard = new CsrfGuard(sessionCookie: self::COOKIE);
        $session = new Session();
        $token = $guard->token($session);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertSame($token, $guard->token($session), 'Pages opened in several tabs must keep working.');

        $hidden = ['Origin' => 'null'];
        self::assertTrue(self::isAccepted($guard, self::request('POST', $hidden, post: [CsrfGuard::FIELD => $token]), $session));
        self::assertTrue(self::isAccepted($guard, self::request('POST', [...$hidden, CsrfGuard::HEADER => $token]), $session));
        self::assertFalse(self::isAccepted($guard, self::request('POST', $hidden, post: [CsrfGuard::FIELD => \str_repeat('0', 64)]), $session));
        self::assertFalse(self::isAccepted($guard, self::request('POST', $hidden, post: [CsrfGuard::FIELD => [$token]]), $session));
        self::assertFalse(self::isAccepted($guard, self::request('POST', $hidden, post: [CsrfGuard::FIELD => $token]), new Session()));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $guard = new CsrfGuard(ttlSeconds: 0, sessionCookie: self::COOKIE);
        $session = new Session();

        self::assertFalse(self::isAccepted(
            $guard,
            self::request('POST', ['Origin' => 'null'], post: [CsrfGuard::FIELD => $guard->token($session)]),
            $session,
        ));
    }

    public function testHostGivenByAProxyCountsOnlyWhenTheProxyIsTrusted(): void
    {
        $guard = new CsrfGuard(sessionCookie: self::COOKIE);
        $request = self::request('POST', ['Origin' => 'https://front.example', 'X-Forwarded-Host' => 'front.example']);
        self::assertFalse(self::isAccepted($guard, $request, new Session()));

        Request::setTrustedProxies('10.0.0.1');
        self::assertTrue(self::isAccepted($guard, $request, new Session()));
        self::assertTrue(self::isAccepted($guard, self::request('POST', ['Origin' => 'https://shop.example:8443']), new Session()));
    }

    public function testTurnedOffProtectionAcceptsEverything(): void
    {
        $guard = CsrfGuard::fromConfig(['security' => ['csrf' => ['on' => false]]]);

        self::assertTrue(self::isAccepted($guard, self::request('POST', ['Origin' => 'https://evil.example']), new Session()));
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $post
     */
    private static function request(string $method, array $headers, bool $hasSession = true, string $path = '/profile', array $post = []): Request
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'HTTP_HOST' => 'shop.example', 'REMOTE_ADDR' => '10.0.0.1'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . \strtoupper(\str_replace('-', '_', $name))] = $value;
        }

        return Request::create(post: $post, server: $server, cookies: $hasSession ? [self::COOKIE => 'abc'] : []);
    }

    private static function isAccepted(CsrfGuard $guard, Request $request, Session $session, string $corsOrigin = '', bool $corsCredentials = false): bool
    {
        try {
            $guard->enforce($request, $session, $corsOrigin, $corsCredentials);
        } catch (ForbiddenException $e) {
            self::assertSame(403, $e->getCode());

            return false;
        }

        return true;
    }
}
