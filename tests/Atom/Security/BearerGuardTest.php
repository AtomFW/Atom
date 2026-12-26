<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\Modules\McpServer\McpServer;
use Atom\Security\BearerGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BearerGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::allowBearer(false);
        unset($_ENV['APP_SECURITY_ALLOW_BEARER']);
    }

    /**
     * @return iterable<string, array{bool, array<string, string>}>
     */
    public static function headers(): iterable
    {
        yield 'no headers' => [false, []];
        yield 'usual' => [true, ['HTTP_AUTHORIZATION' => 'Bearer abc']];
        yield 'small letters' => [true, ['HTTP_AUTHORIZATION' => 'bearer abc']];
        yield 'spaces and a tabulator' => [true, ['HTTP_AUTHORIZATION' => "  BEARER\tabc"]];
        yield 'without a token' => [true, ['HTTP_AUTHORIZATION' => 'Bearer']];
        yield 'second credential' => [true, ['HTTP_AUTHORIZATION' => 'Basic YTpi, Bearer abc']];
        yield 'moved by Apache' => [true, ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc']];
        yield 'moved by Apache twice' => [true, ['REDIRECT_REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc']];
        yield 'header chosen in a module' => [true, ['HTTP_X_MCP_AUTH' => 'Bearer abc']];
        yield 'Basic' => [false, ['HTTP_AUTHORIZATION' => 'Basic YTpi']];
        yield 'API key' => [false, ['HTTP_X_API_KEY' => 'abc']];
        yield 'similar word' => [false, ['HTTP_AUTHORIZATION' => 'BearerX abc']];
        yield 'word inside a text' => [false, ['HTTP_USER_AGENT' => 'Example Bearer 1.0']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('headers')]
    public function testBearerIsRefusedByDefaultAndAcceptedWithTheFlag(bool $isBearer, array $server): void
    {
        $request = Request::create(server: $server);
        self::assertSame($isBearer, $request->hasBearerHeader());
        self::assertNull($request->getBearerToken());

        new BearerGuard(true)->enforce($request);
        if ($isBearer) {
            $this->expectException(ForbiddenException::class);
            $this->expectExceptionCode(403);
        }
        BearerGuard::fromConfig([])->enforce($request);
    }

    /**
     * @return iterable<string, array{bool, array<string, mixed>}>
     */
    public static function settings(): iterable
    {
        yield 'nothing is set' => [false, []];
        yield 'switched on' => [true, ['security' => ['allowBearer' => true]]];
        yield 'switched off' => [false, ['security' => ['allowBearer' => false]]];
        yield 'configuration without this setting' => [false, ['security' => ['on' => true]]];
        yield 'text' => [true, ['security' => ['allowBearer' => 'true']]];
        yield 'the word off' => [false, ['security' => ['allowBearer' => 'off']]];
        yield 'a typing mistake' => [false, ['security' => ['allowBearer' => 'treu']]];
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    #[DataProvider('settings')]
    public function testOnlyAClearConsentAllowsBearer(bool $expected, array $appConfig): void
    {
        self::assertSame($expected, BearerGuard::fromConfig($appConfig)->isAllowed());
    }

    public function testConfigurationReadsTheFlagFromEnv(): void
    {
        foreach ([[null, false], ['false', false], ['true', true]] as [$value, $expected]) {
            if ($value !== null) {
                $_ENV['APP_SECURITY_ALLOW_BEARER'] = $value;
            }
            $appConfig = require \dirname(__DIR__, 3) . '/config/app.php';

            self::assertSame($expected, BearerGuard::fromConfig($appConfig)->isAllowed());
        }
    }

    public function testTokenIsReadOnlyWhenAllowed(): void
    {
        $request = Request::create(server: ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc']);
        self::assertSame('Bearer abc', $request->getHeader('authorization'));
        self::assertSame('Bearer abc', $request->getHeaders()['Authorization']);
        self::assertNull($request->getBearerToken());

        Request::allowBearer(true);
        self::assertSame('abc', $request->getBearerToken());
    }

    public function testMcpAcceptsOnlyTheKeyItselfWhileBearerIsBlocked(): void
    {
        $mcp = new McpServer(['on' => true, 'auth' => ['on' => true, 'apiKey' => 'key-1', 'allowedIps' => '*']]);
        $request = static fn(string $value): Request => Request::create(server: ['HTTP_AUTHORIZATION' => $value]);

        self::assertFalse($mcp->isClientAuthorized($request('Bearer key-1')));
        self::assertTrue($mcp->isClientAuthorized($request('key-1')));

        Request::allowBearer(true);
        self::assertTrue($mcp->isClientAuthorized($request('Bearer key-1')));
    }
}
