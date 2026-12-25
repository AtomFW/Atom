<?php

declare(strict_types=1);

namespace Tests\Atom\Component\WebPush;

use App\Controllers\SiteController;
use Atom\Atom;
use Atom\Component\WebPush\PushSubscriptionStore;
use Atom\Exception\ForbiddenException;
use Atom\Modules\UserAuth\Account;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PushSubscriptionStoreTest extends TestCase
{
    private string $directory;
    private string $file;

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 4) . '/runtime/temp/push_store_' . \bin2hex(\random_bytes(6));
        $this->file = $this->directory . '/subscriptions.json';
    }

    protected function tearDown(): void
    {
        if (\is_file($this->file)) {
            \unlink($this->file);
        }
        if (\is_dir($this->directory)) {
            \rmdir($this->directory);
        }
    }

    public function testEveryUserGetsOnlyTheirOwnBrowsers(): void
    {
        $store = new PushSubscriptionStore($this->file);
        $store->add('1', self::subscription('https://push.example.com/a'));
        $store->add('2', self::subscription('https://push.example.com/b'));
        $store->add('1', self::subscription('https://push.example.com/a'));

        self::assertSame(['https://push.example.com/a'], \array_column($store->ofOwner('1'), 'endpoint'));
        self::assertSame(['https://push.example.com/b'], \array_column($store->ofOwner('2'), 'endpoint'));
        self::assertSame([], $store->ofOwner(''));

        $store->removeEndpoint('https://push.example.com/a');
        self::assertSame([], $store->ofOwner('1'));
    }

    public function testNumberOfEntriesIsLimited(): void
    {
        $store = new PushSubscriptionStore($this->file, maxPerOwner: 2, maxTotal: 3);
        foreach (['a', 'b', 'c'] as $name) {
            $store->add('1', self::subscription("https://push.example.com/{$name}"));
        }
        self::assertSame(
            ['https://push.example.com/b', 'https://push.example.com/c'],
            \array_column($store->ofOwner('1'), 'endpoint'),
        );

        $store->add('2', self::subscription('https://push.example.com/d'));
        $this->expectException(InvalidArgumentException::class);
        $store->add('3', self::subscription('https://push.example.com/e'));
    }

    /**
     * @param array<array-key, mixed> $subscription
     */
    #[DataProvider('unusableSubscriptions')]
    public function testUnsafeOrBrokenSubscriptionIsRefused(array $subscription): void
    {
        $store = new PushSubscriptionStore($this->file);

        try {
            $store->add('1', $subscription);
            self::fail('The subscription should be refused.');
        } catch (InvalidArgumentException) {
            self::assertFileDoesNotExist($this->file);
        }
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function unusableSubscriptions(): iterable
    {
        yield 'metadata of the cloud' => [self::subscription('https://169.254.169.254/latest/meta-data')];
        yield 'loopback' => [self::subscription('https://127.0.0.1/x')];
        yield 'loopback written as a number' => [self::subscription('https://2130706433/x')];
        yield 'internal network' => [self::subscription('https://192.168.0.1/x')];
        yield 'plain http' => [self::subscription('http://push.example.com/x')];
        yield 'other scheme' => [self::subscription('file:///etc/passwd')];
        yield 'login in the address' => [self::subscription('https://user@push.example.com/x')];
        yield 'too long' => [self::subscription('https://push.example.com/' . \str_repeat('a', 3000))];
        yield 'no keys' => [['endpoint' => 'https://push.example.com/x']];
        yield 'wrong keys' => [['endpoint' => 'https://push.example.com/x', 'keys' => ['p256dh' => 'AAAA', 'auth' => 'AAAA']]];
        yield 'arrays instead of text' => [['endpoint' => ['x'], 'keys' => ['p256dh' => [], 'auth' => []]]];
    }

    #[DataProvider('protectedActions')]
    public function testGuestCannotReachUploadsAndNotifications(string $action): void
    {
        $previousApp = isset(Atom::$app) ? Atom::$app : null;
        $controller = new SiteController();
        $controller->action = $action;
        Atom::$app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        Atom::$app->controller = $controller;

        $this->expectException(ForbiddenException::class);
        try {
            self::assertTrue(Account::isGuest());
            foreach ($controller->getMiddlewares() as $middleware) {
                $middleware->execute();
            }
        } finally {
            Atom::$app = $previousApp ?? Atom::$app;
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedActions(): iterable
    {
        foreach (['profile', 'uploads', 'uploadsMulti', 'upload', 'uploadMulti', 'webPush', 'subscribe', 'push'] as $action) {
            yield $action => [$action];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function subscription(string $endpoint): array
    {
        return ['endpoint' => $endpoint, 'expirationTime' => null, 'keys' => [
            'p256dh' => \rtrim(\strtr(\base64_encode("\x04" . \str_repeat('k', 64)), '+/', '-_'), '='),
            'auth' => \rtrim(\strtr(\base64_encode(\str_repeat('a', 16)), '+/', '-_'), '='),
        ]];
    }
}
