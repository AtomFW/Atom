<?php

declare(strict_types=1);

namespace Tests\Atom\Session;

use Atom\Cache\InMemoryRedisAdapter;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Session\Session;
use Atom\Session\Store\FileSessionStore;
use Atom\Session\Store\RedisSessionStore;
use Atom\Session\Store\SessionStoreInterface;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sessions of a persistent server, where one process serves many visitors.
 */
final class RequestSessionTest extends TestCase
{
    private const array CONFIG = ['sessionName' => 'ATOM-SESSID', 'lifetime' => 240, 'sidLength' => 48];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 3) . '/runtime/temp/request_session_' . \bin2hex(\random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->directory . '/*') ?: [] as $file) {
            \unlink($file);
        }
        if (\is_dir($this->directory)) {
            \rmdir($this->directory);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function drivers(): iterable
    {
        yield 'files' => ['file'];
        yield 'Redis' => ['redis'];
    }

    #[DataProvider('drivers')]
    public function testVisitorsDoNotShareValues(string $driver): void
    {
        $store = $this->store($driver);
        $loginAnswer = Response::createIsolated();
        $anna = Session::forRequest(self::CONFIG, $store, Request::create(), $loginAnswer);
        $anna->set('user', 42);
        $anna->set('since', new DateTimeImmutable('2026-12-24 10:00:00'));
        self::assertTrue($anna->save());

        $cookie = $this->cookieOf($loginAnswer);
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9]{48}$/', $cookie);
        self::assertSame($cookie, $anna->getId());
        self::assertSame('', $this->visit($store, null)->getId());

        $stranger = $this->visit($store, null);
        self::assertNull($stranger->get('user'));

        $anna = $this->visit($store, $cookie);
        self::assertSame(42, $anna->get('user'));
        self::assertEquals(new DateTimeImmutable('2026-12-24 10:00:00'), $anna->get('since'));
    }

    public function testPagesOfAVisitorWithASessionAreNotCached(): void
    {
        $store = $this->store('file');
        $loginAnswer = Response::createIsolated();
        $anna = Session::forRequest(self::CONFIG, $store, Request::create(), $loginAnswer);
        self::assertFalse($loginAnswer->hasHeader('Cache-Control'));
        $anna->set('user', 42);
        $anna->save();
        self::assertStringContainsString('no-store', (string) $loginAnswer->getHeaders()['Cache-Control']);

        $chosen = Response::createIsolated();
        $chosen->setHeader('Cache-Control', 'public, no-cache');
        $cookies = [self::CONFIG['sessionName'] => $this->cookieOf($loginAnswer)];
        $later = Session::forRequest(self::CONFIG, $store, Request::create(cookies: $cookies), $chosen);
        self::assertSame(42, $later->get('user'));
        self::assertSame('public, no-cache', $chosen->getHeaders()['Cache-Control']);
    }

    public function testVisitorWhoStoresNothingGetsNoSession(): void
    {
        $answer = Response::createIsolated();
        $session = Session::forRequest(self::CONFIG, $this->store('file'), Request::create(), $answer);

        self::assertNull($session->get('user'));
        self::assertFalse($session->getFlash('success'));
        $session->remove('user');
        self::assertTrue($session->save());
        self::assertSame([], $answer->getCookies());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    #[DataProvider('drivers')]
    public function testIdentifierChosenByAnotherPersonIsRefused(string $driver): void
    {
        $store = $this->store($driver);
        foreach ([\str_repeat('a', 48), '../../etc/passwd', '', \str_repeat('b', 5000)] as $planted) {
            $answer = Response::createIsolated();
            $session = Session::forRequest(
                self::CONFIG,
                $store,
                Request::create(cookies: ['ATOM-SESSID' => $planted]),
                $answer,
            );
            $session->set('user', 7);
            $session->save();

            self::assertNotSame($planted, $this->cookieOf($answer));
            self::assertNull($this->visit($store, $planted)->get('user'));
        }
    }

    #[DataProvider('drivers')]
    public function testNewIdentifierAfterLoginMakesTheOldOneUseless(string $driver): void
    {
        $store = $this->store($driver);
        $old = $this->start($store, ['cart' => 'book']);

        $answer = Response::createIsolated();
        $session = Session::forRequest(self::CONFIG, $store, Request::create(cookies: ['ATOM-SESSID' => $old]), $answer);
        $session->newSession();
        $session->set('user', 42);
        $session->save();
        $new = $this->cookieOf($answer);

        self::assertNotSame($old, $new);
        self::assertNull($this->visit($store, $old)->get('cart'));
        self::assertSame('book', $this->visit($store, $new)->get('cart'));
        self::assertSame(42, $this->visit($store, $new)->get('user'));
    }

    #[DataProvider('drivers')]
    public function testParallelRequestsOfOneVisitorKeepBothChanges(string $driver): void
    {
        $store = $this->store($driver);
        $id = $this->start($store, ['theme' => 'dark', 'draft' => 'x']);

        $first = $this->visit($store, $id);
        $second = $this->visit($store, $id);
        self::assertSame('dark', $first->get('theme'));
        self::assertSame('dark', $second->get('theme'));

        $first->set('user', 42);
        $first->remove('draft');
        $first->save();
        $second->set('theme', 'light');
        $second->save();

        $later = $this->visit($store, $id);
        self::assertSame(42, $later->get('user'));
        self::assertSame('light', $later->get('theme'));
        self::assertNull($later->get('draft'));
    }

    #[DataProvider('drivers')]
    public function testFlashMessageIsShownOnce(string $driver): void
    {
        $store = $this->store($driver);
        $answer = Response::createIsolated();
        $session = Session::forRequest(self::CONFIG, $store, Request::create(), $answer);
        $session->setFlash('success', 'Saved');
        $session->save();
        $id = $this->cookieOf($answer);

        $next = $this->visit($store, $id);
        self::assertSame(['Saved', 'Saved'], [$next->getFlash('success'), $next->getFlash('success')]);
        $next->save();

        self::assertFalse($this->visit($store, $id)->getFlash('success'));
    }

    public function testCookieFollowsConfiguration(): void
    {
        $answer = Response::createIsolated();
        $session = Session::forRequest(
            [...self::CONFIG, 'lifetime' => 10, 'path' => '/shop', 'domain' => 'shop.test', 'secure' => true, 'sameSite' => 'strict'],
            $this->store('file'),
            Request::create(),
            $answer,
        );
        $before = \time();
        $session->set('a', 1);

        $cookie = $answer->getCookies()[0];
        self::assertSame('ATOM-SESSID', $cookie['name']);
        self::assertEqualsWithDelta($before + 600, $cookie['expires'], 2, 'The lifetime is given in minutes.');
        self::assertSame('/shop', $cookie['path']);
        self::assertSame('shop.test', $cookie['domain']);
        self::assertTrue($cookie['secure']);
        self::assertTrue($cookie['httpOnly']);
        self::assertSame('Strict', $cookie['sameSite']);
    }

    public function testExpiredFilesAreIgnoredAndRemoved(): void
    {
        $store = $this->store('file');
        self::assertInstanceOf(FileSessionStore::class, $store);
        $store->write('active', ['a' => 1], [], 60);
        \file_put_contents($this->directory . '/sess_old', \serialize(['expires' => \time() - 1, 'values' => ['a' => 1]]));
        \file_put_contents($this->directory . '/sess_broken', 'not a session');

        self::assertNull($store->read('old'));
        self::assertNull($store->read('broken'));
        self::assertSame(2, $store->removeExpired());
        self::assertSame(['a' => 1], $store->read('active')?->values);
    }

    public function testStorageDoesNotRevealIdentifiers(): void
    {
        $id = $this->start($this->store('file'), ['user' => 42]);
        $files = \array_map(\basename(...), \glob($this->directory . '/*') ?: []);

        self::assertCount(1, $files);
        self::assertStringNotContainsString($id, $files[0]);
        self::assertStringNotContainsString($id, (string) \file_get_contents($this->directory . '/' . $files[0]));
    }

    private function store(string $driver): SessionStoreInterface
    {
        return $driver === 'redis'
            ? new RedisSessionStore(new InMemoryRedisAdapter())
            : new FileSessionStore($this->directory);
    }

    private function visit(SessionStoreInterface $store, ?string $id): Session
    {
        $request = Request::create(cookies: $id !== null ? ['ATOM-SESSID' => $id] : []);

        return Session::forRequest(self::CONFIG, $store, $request, Response::createIsolated());
    }

    /**
     * @param array<string, mixed> $values
     */
    private function start(SessionStoreInterface $store, array $values): string
    {
        $answer = Response::createIsolated();
        $session = Session::forRequest(self::CONFIG, $store, Request::create(), $answer);
        foreach ($values as $name => $value) {
            $session->set($name, $value);
        }
        $session->save();

        return $this->cookieOf($answer);
    }

    private function cookieOf(Response $response): string
    {
        $cookies = \array_filter($response->getCookies(), static fn(array $c): bool => $c['name'] === 'ATOM-SESSID');
        self::assertCount(1, $cookies);

        return \array_first($cookies)['value'];
    }

    public function testStoredDataCannotCreateObjects(): void
    {
        $planted = \serialize(['expires' => \time() + 60, 'values' => ['a' => new \ArrayObject(['x']), 'since' => new \DateTimeImmutable('2026-01-02')]]);
        $data = \Atom\Session\Store\StoredSessionData::decode($planted);

        self::assertNotNull($data);
        self::assertInstanceOf(\__PHP_Incomplete_Class::class, $data->values['a']);
        self::assertEquals(new \DateTimeImmutable('2026-01-02'), $data->values['since']);
    }

    public function testObjectThatCouldNotBeReadBackIsReported(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ArrayObject');
        new \Atom\Session\Store\StoredSessionData(['cart' => ['items' => new \ArrayObject()]], \time() + 60)->encode();
    }
}
