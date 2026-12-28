<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Security\BrowserProtection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BrowserProtectionTest extends TestCase
{
    private const array CONFIG = [
        'uri' => 'https://shop.example/app',
        'forceHttps' => true,
        'security' => [
            'on' => true,
            'hsts' => 'max-age=31536000',
            'frameOptions' => 'SAMEORIGIN',
            'contentTypeOptions' => 'nosniff',
            'referrerPolicy' => 'strict-origin-when-cross-origin',
            'permissionsPolicy' => 'camera=()',
            'csp' => "default-src 'self'",
        ],
    ];

    public function testHeadersFromTheConfigurationAreSent(): void
    {
        $response = Response::createIsolated();
        BrowserProtection::fromConfig(self::CONFIG)->addHeaders(self::request(['HTTPS' => 'on']), $response);

        self::assertSame('SAMEORIGIN', $response->getHeader('X-Frame-Options'));
        self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->getHeader('Referrer-Policy'));
        self::assertSame('camera=()', $response->getHeader('Permissions-Policy'));
        self::assertSame('max-age=31536000', $response->getHeader('Strict-Transport-Security'));
        self::assertSame("default-src 'self'", $response->getHeader('Content-Security-Policy'));
        self::assertNull($response->getHeader('Content-Security-Policy-Report-Only'));
    }

    public function testStricterPolicyMayBeTriedWithoutBlocking(): void
    {
        $response = Response::createIsolated();
        BrowserProtection::fromConfig(['security' => ['on' => true, 'csp' => '', 'cspReportOnly' => "script-src 'self'"]])
            ->addHeaders(self::request([]), $response);

        self::assertNull($response->getHeader('Content-Security-Policy'));
        self::assertSame("script-src 'self'", $response->getHeader('Content-Security-Policy-Report-Only'));
    }

    public function testDefaultPolicyStopsForeignContent(): void
    {
        $config = require \dirname(__DIR__, 3) . '/config/app.php';
        $response = Response::createIsolated();
        BrowserProtection::fromConfig($config)->addHeaders(self::request([]), $response);
        $policy = [];
        foreach (\explode(';', (string) $response->getHeader('Content-Security-Policy')) as $part) {
            [$name, $sources] = [...\explode(' ', \trim($part), 2), ''];
            $policy[$name] = \explode(' ', $sources);
        }

        self::assertSame(["'self'"], $policy['default-src']);
        self::assertSame(["'none'"], $policy['object-src']);
        self::assertSame(["'self'"], $policy['base-uri']);
        self::assertSame(["'self'"], $policy['form-action']);
        foreach (['*', 'http:', 'https:', 'data:', "'unsafe-eval'"] as $source) {
            self::assertNotContains($source, $policy['script-src']);
        }
    }

    public function testTurnedOffHeadersAreNotSent(): void
    {
        $response = Response::createIsolated();
        BrowserProtection::fromConfig(['security' => ['on' => false, 'frameOptions' => 'DENY', 'hsts' => 'max-age=1']])
            ->addHeaders(self::request(['HTTPS' => 'on']), $response);

        self::assertNull($response->getHeader('X-Frame-Options'));
        self::assertNull($response->getHeader('Strict-Transport-Security'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function requestsWithoutHsts(): iterable
    {
        yield 'plain HTTP' => [[]];
        yield 'computer of a developer' => [['HTTPS' => 'on', 'HTTP_HOST' => 'localhost:8443']];
        yield 'Laragon' => [['HTTPS' => 'on', 'HTTP_HOST' => 'shop.test']];
        yield 'address in the local network' => [['HTTPS' => 'on', 'HTTP_HOST' => '192.168.0.10']];
        yield 'IPv6' => [['HTTPS' => 'on', 'HTTP_HOST' => '[::1]:443']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('requestsWithoutHsts')]
    public function testHstsIsNotSentWhereItWouldDoHarm(array $server): void
    {
        $response = Response::createIsolated();
        BrowserProtection::fromConfig(self::CONFIG)->addHeaders(self::request($server), $response);

        self::assertNull($response->getHeader('Strict-Transport-Security'));
    }

    /**
     * @return iterable<string, array{?string, array<string, string>, 2?: string}>
     */
    public static function visits(): iterable
    {
        yield 'page opened over HTTP' => ['https://shop.example/list?page=2', ['REQUEST_URI' => '/list?page=2']];
        yield 'port of HTTP is not kept' => ['https://shop.example/', ['HTTP_HOST' => 'shop.example:80']];
        yield 'page opened over HTTPS' => [null, ['HTTPS' => 'on']];
        yield 'another host, for example in the local network' => [null, ['HTTP_HOST' => 'timonix']];
        yield 'sent form' => [null, ['REQUEST_METHOD' => 'POST']];
        yield 'application configured for HTTP' => [null, [], 'http://shop.example'];
        yield 'computer of a developer' => [null, ['HTTP_HOST' => 'localhost'], 'https://localhost'];
        yield 'address without a leading slash' => [null, ['REQUEST_URI' => '@evil.example/']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('visits')]
    public function testVisitorIsMovedToHttps(?string $expected, array $server, string $appUrl = 'https://shop.example/app'): void
    {
        $protection = BrowserProtection::fromConfig([...self::CONFIG, 'uri' => $appUrl]);

        self::assertSame($expected, $protection->httpsAddress(self::request($server)));
        self::assertNull(BrowserProtection::fromConfig([...self::CONFIG, 'forceHttps' => 'false'])->httpsAddress(self::request($server)));
    }

    public function testRedirectDoesNotRepeatForeverBehindAProxy(): void
    {
        $protection = BrowserProtection::fromConfig(self::CONFIG);
        self::assertFalse($protection->isHttpsHiddenByProxy(self::request([])));
        self::assertTrue($protection->isHttpsHiddenByProxy(self::request(['HTTP_X_FORWARDED_PROTO' => 'https'])));

        $response = Response::createIsolated();
        $protection->redirect($response, 'https://shop.example/');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('https://shop.example/', $response->getHeader('Location'));

        $cookie = $response->getCookies()[0];
        self::assertTrue($protection->isHttpsHiddenByProxy(self::request([], [$cookie['name'] => $cookie['value']])));
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $cookies
     */
    private static function request(array $server, array $cookies = []): Request
    {
        return Request::create(
            server: [...['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'shop.example', 'SERVER_PORT' => '80'], ...$server],
            cookies: $cookies,
        );
    }
}
