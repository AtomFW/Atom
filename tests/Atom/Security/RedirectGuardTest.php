<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Exception\HttpResponseException;
use Atom\Exception\UnsafeRedirectException;
use Atom\HttpFoundation\Response;
use Atom\Security\RedirectGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedirectGuardTest extends TestCase
{
    private const array CONFIG = [
        'uri' => 'https://shop.example/app',
        'security' => ['redirectHosts' => 'pay.example, Login.example:8443'],
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function ownAddresses(): iterable
    {
        yield 'path' => ['/cart?page=2#top'];
        yield 'relative path' => ['cart/5'];
        yield 'only a query' => ['?page=2'];
        yield 'empty' => [''];
        yield 'another address in the query' => ['/login?back=https://evil.example/&x=\\'];
        yield 'colon in a path' => ['/time/12:30'];
        yield 'application' => ['https://shop.example/app/cart'];
        yield 'application without a path' => ['https://shop.example?x=1'];
        yield 'space in a query' => ['https://shop.example/search?q=a b'];
        yield 'usual port' => ['https://SHOP.example:443/'];
        yield 'without a protocol' => ['//shop.example/cart'];
        yield 'allowed host' => ['https://pay.example/start'];
        yield 'allowed host with a port' => ['https://login.example:8443/'];
    }

    #[DataProvider('ownAddresses')]
    public function testOwnAddressIsAllowed(string $address): void
    {
        self::assertSame($address, RedirectGuard::fromConfig(self::CONFIG)->check($address));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignAddresses(): iterable
    {
        yield 'another site' => ['https://evil.example/'];
        yield 'without a protocol' => ['//evil.example'];
        yield 'three slashes' => ['///evil.example'];
        yield 'protocol with three slashes' => ['https:///evil.example'];
        yield 'protocol with one slash' => ['https:/evil.example'];
        yield 'protocol without slashes' => ['https:evil.example'];
        yield 'backslashes' => ['\\\\evil.example'];
        yield 'slash and backslash' => ['/\\evil.example'];
        yield 'backslash after the protocol' => ['https:\\\\evil.example'];
        yield 'backslash in the host' => ['https://evil.example\\@shop.example/'];
        yield 'tab between slashes' => ["/\t/evil.example"];
        yield 'line break between slashes' => ["/\r\n/evil.example"];
        yield 'space before' => [' //evil.example'];
        yield 'own host as a name of a person' => ['https://shop.example@evil.example/'];
        yield 'own host as a beginning' => ['https://shop.example.evil.example/'];
        yield 'own host as an end' => ['https://evilshop.example/'];
        yield 'own host in the query' => ['https://evil.example?https://shop.example/'];
        yield 'own host in the fragment' => ['https://evil.example#@shop.example/'];
        yield 'another port' => ['https://shop.example:8443/'];
        yield 'allowed host on another port' => ['https://login.example/'];
        yield 'script' => ['javascript:alert(1)'];
        yield 'script in capitals' => ['JaVaScRiPt:alert(1)'];
        yield 'data' => ['data:text/html,x'];
        yield 'another protocol' => ['ftp://shop.example/'];
    }

    #[DataProvider('foreignAddresses')]
    public function testForeignAddressIsRefused(string $address): void
    {
        $this->expectException(UnsafeRedirectException::class);
        $this->expectExceptionCode(400);
        RedirectGuard::fromConfig(self::CONFIG)->check($address);
    }

    public function testEmptyConfigurationAllowsOnlyPaths(): void
    {
        $guard = RedirectGuard::fromConfig([]);

        self::assertTrue($guard->allows('/cart'));
        self::assertFalse($guard->allows('https://shop.example/'));
        self::assertFalse($guard->allows('//'));
    }

    public function testRefusedRedirectSendsNothing(): void
    {
        $response = Response::createIsolated();
        try {
            $response->redirect('//evil.example');
            self::fail('The visitor was sent to another site.');
        } catch (UnsafeRedirectException $e) {
            self::assertSame('//evil.example', $e->address);
        }
        self::assertNull($response->getHeader('Location'));
        self::assertSame(200, $response->getStatusCode());

        $this->expectException(UnsafeRedirectException::class);
        HttpResponseException::redirect('//evil.example');
    }

    public function testApplicationMayChooseAnotherSite(): void
    {
        $response = Response::createIsolated();
        $response->redirectExternal("https://pay.other.example/start?id=5\r\nX: 1", 303);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('https://pay.other.example/start?id=5X: 1', $response->getHeader('Location'));
        self::assertSame(['Location' => 'https://pay.other.example/'], HttpResponseException::redirectExternal('https://pay.other.example/')->headers);

        $this->expectException(UnsafeRedirectException::class);
        $response->redirectExternal('javascript:alert(1)');
    }
}
