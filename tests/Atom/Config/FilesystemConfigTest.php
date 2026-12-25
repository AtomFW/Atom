<?php

declare(strict_types=1);

namespace Tests\Atom\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilesystemConfigTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previousEnv;

    protected function setUp(): void
    {
        $this->previousEnv = $_ENV;
        unset($_ENV['APP_URL'], $_ENV['FILESYSTEM_PUBLIC_URL']);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->previousEnv;
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function publicUrls(): iterable
    {
        yield 'no APP_URL' => [[], 'http://localhost/storage'];
        yield 'APP_URL' => [['APP_URL' => 'https://shop.test/'], 'https://shop.test/storage'];
        yield 'own address without APP_URL' => [['FILESYSTEM_PUBLIC_URL' => 'https://cdn.test'], 'https://cdn.test'];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('publicUrls')]
    public function testPublicUrlNeedsNoAppUrl(array $env, string $expected): void
    {
        $_ENV = [...$_ENV, ...$env];
        $config = require \dirname(__DIR__, 3) . '/config/filesystem.php';

        self::assertSame($expected, $config['choices']['local']['public']['url']);
    }
}
