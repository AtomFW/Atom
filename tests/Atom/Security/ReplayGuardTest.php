<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Atom;
use Atom\Atpi\Atpi;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\AtomExchange\AtomExchange;
use Atom\Modules\LogStream\LogStreamAuth;
use Atom\Modules\Updater\UpdaterCrypto;
use Atom\Router;
use Atom\Security\ReplayGuard;
use Atom\Security\SharedCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Every object created here stands for a separate PHP process, which remembers nothing from the previous request.
 */
final class ReplayGuardTest extends TestCase
{
    private const string SECRET = 'a-shared-secret-of-the-applications';

    private string $root = '';
    private string $previousRoot = '';

    protected function setUp(): void
    {
        $this->root = \dirname(__DIR__, 3) . '/runtime/temp/replay_' . \bin2hex(\random_bytes(6));
        \mkdir($this->root, 0777, true);
        $this->previousRoot = Atom::$ROOT_DIR;
        Atom::$ROOT_DIR = $this->root . '/';
    }

    protected function tearDown(): void
    {
        Atom::$ROOT_DIR = $this->previousRoot;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? \rmdir($item->getPathname()) : \unlink($item->getPathname());
        }
        \rmdir($this->root);
    }

    public function testMessageIsAcceptedOnceByAllProcesses(): void
    {
        self::assertTrue(ReplayGuard::shared('test')->accept('message-1', 60));
        self::assertFalse(ReplayGuard::shared('test')->accept('message-1', 60));
        self::assertTrue(ReplayGuard::shared('test')->accept('message-2', 60));
        self::assertTrue(ReplayGuard::shared('other')->accept('message-1', 60));
    }

    public function testObjectWithoutAStoreRemembersOnlyTheLastMessages(): void
    {
        $guard = new ReplayGuard(maxInMemory: 2);

        self::assertTrue($guard->accept('a', 60));
        self::assertFalse($guard->accept('a', 60));
        self::assertTrue($guard->accept('b', 60));
        self::assertTrue($guard->accept('c', 60));
        self::assertFalse($guard->accept('b', 60));
        self::assertFalse($guard->accept('c', 60));
        self::assertTrue($guard->accept('a', 60), 'The oldest message is forgotten when there is no more room.');
    }

    public function testAtpiRequestIsAcceptedOnce(): void
    {
        $headers = $this->atpi()->signPayload('POST', '/atpi/v1/orders?status=new', '{"id":1}');
        $request = self::atpiRequest($headers, 'status=new', '{"id":1}');

        $receiver = $this->atpi();
        self::assertTrue($receiver->verifySignedRequest($request));
        self::assertTrue($receiver->verifySignedRequest($request), 'Code may verify the same request again.');
        self::assertFalse($this->atpi()->verifySignedRequest(self::atpiRequest($headers, 'status=new', '{"id":1}')));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function changedRequests(): iterable
    {
        yield 'changed query string' => ['POST', 'status=all', '{"id":1}'];
        yield 'removed query string' => ['POST', '', '{"id":1}'];
        yield 'changed body' => ['POST', 'status=new', '{"id":2}'];
        yield 'changed method' => ['PUT', 'status=new', '{"id":1}'];
    }

    #[DataProvider('changedRequests')]
    public function testAtpiSignatureCoversTheWholeRequest(string $method, string $query, string $body): void
    {
        $headers = $this->atpi()->signPayload('POST', '/atpi/v1/orders?status=new', '{"id":1}');

        self::assertFalse($this->atpi()->verifySignedRequest(self::atpiRequest($headers, $query, $body, $method)));
        self::assertTrue(
            $this->atpi()->verifySignedRequest(self::atpiRequest($headers, 'status=new', '{"id":1}')),
            'A forged request must not use up the original one.',
        );
    }

    public function testOlderAtpiSignatureNeedsConsent(): void
    {
        $time = \time();
        $headers = [
            'X-ATPI-Timestamp' => (string) $time,
            'X-ATPI-Signature' => \hash_hmac('sha256', $time . '.POST./atpi/v1/orders.{}', self::SECRET),
        ];

        self::assertFalse($this->atpi()->verifySignedRequest(self::atpiRequest($headers, '', '{}')));
        self::assertTrue($this->atpi(['acceptLegacySignature' => true])->verifySignedRequest(self::atpiRequest($headers, '', '{}')));
        self::assertFalse($this->atpi(['acceptLegacySignature' => true])->verifySignedRequest(self::atpiRequest($headers, '', '{}')));
    }

    public function testUpdaterRequestIsAcceptedOnce(): void
    {
        $headers = UpdaterCrypto::createSignedHeaders('POST', '/_atom/updater', '{}', self::SECRET);
        $receive = static function () use ($headers): void {
            new UpdaterCrypto(secretKey: self::SECRET, replayGuard: ReplayGuard::shared('updater-replay'))
                ->assertAuthorizedRequest(self::request('POST', '/_atom/updater', $headers, body: '{}'));
        };

        $receive();
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Duplicate');
        $receive();
    }

    public function testLogStreamRequestIsAcceptedOnce(): void
    {
        $headers = LogStreamAuth::createSignedHeadersHmac('GET', '/_atom/logs/stream', '', self::SECRET);
        $receive = static function () use ($headers): void {
            new LogStreamAuth(authMode: 'hmac', cryptoKey: self::SECRET, replayGuard: ReplayGuard::shared('log-stream-replay'))
                ->assertAuthorizedReadRequest(self::request('GET', '/_atom/logs/stream', $headers));
        };

        $receive();
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Duplicate');
        $receive();
    }

    public function testExchangeFrameIsAcceptedOnceByEveryNode(): void
    {
        $node = static fn(string $id): AtomExchange => new AtomExchange([
            'nodeId' => $id,
            'encryption' => ['on' => true, 'sharedSecret' => self::SECRET],
        ]);
        $frame = $node('sender')->sealFrame('*', 'news', ['a' => 1]);

        self::assertSame(['a' => 1], $node('first')->openFrame($frame)->payload);
        self::assertSame(['a' => 1], $node('second')->openFrame($frame)->payload);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate');
        $node('first')->openFrame($frame);
    }

    public function testMessagesAreKeptOnlyAsHashes(): void
    {
        ReplayGuard::shared('test')->accept('secret-identifier', 60);

        $files = \glob($this->root . '/runtime/state/test/*.json') ?: [];
        self::assertCount(1, $files);
        self::assertStringNotContainsString('secret-identifier', (string) \file_get_contents($files[0]));
        self::assertSame(1, SharedCounter::inRuntime('test')->value('secret-identifier'));
    }

    /**
     * @param array<string, mixed> $auth
     */
    private function atpi(array $auth = []): Atpi
    {
        return new Atpi(
            new Router(Request::create(), Response::createIsolated()),
            config: ['auth' => ['hmacSecret' => self::SECRET, ...$auth]],
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private static function atpiRequest(array $headers, string $query, string $body, string $method = 'POST'): Request
    {
        return self::request($method, '/atpi/v1/orders', $headers, $query, $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function request(string $method, string $path, array $headers, string $query = '', string $body = ''): Request
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path . ($query !== '' ? '?' . $query : ''),
            'QUERY_STRING' => $query,
        ];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . \strtoupper(\str_replace('-', '_', $name))] = $value;
        }

        return Request::create(server: $server, rawBody: $body);
    }
}
