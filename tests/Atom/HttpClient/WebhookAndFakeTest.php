<?php

declare(strict_types=1);

namespace Tests\Atom\HttpClient;

use Atom\Async\Async;
use Atom\Component\Cache\CacheWrapper;
use Atom\HttpClient\Exception\ConnectionException;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\WebhookException;
use Atom\HttpClient\HttpClient;
use Atom\HttpClient\HttpRequest;
use Atom\HttpClient\HttpResponse;
use Atom\HttpClient\Webhook\WebhookMessage;
use Atom\HttpClient\Webhook\WebhookReceiver;
use Atom\HttpFoundation\Request;
use Atom\Security\SharedCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class WebhookAndFakeTest extends TestCase
{
    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    private CacheWrapper $cache;
    private string $dir;

    /** @var list<callable(): mixed> */
    private array $deferred = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = \dirname(__DIR__, 3) . '/runtime/temp/webhook_test_' . \bin2hex(\random_bytes(6));
        $this->cache = new CacheWrapper();
        $this->cache->initFilesystemAdapter('webhook_test', 60, $this->dir);
        $this->cache->clear();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $dir = $this->dir;
        if (!\is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($dir);
    }

    /**
     * @param array<string, mixed> $source
     */
    private function client(array $source = ['scheme' => 'standard', 'secret' => self::SECRET]): HttpClient
    {
        return HttpClient::fromConfig(
            ['webhooks' => ['shop' => $source]],
            new Async(),
            $this->cache,
            defer: function (callable $task): mixed {
                $this->deferred[] = $task;
                return null;
            },
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private static function incoming(string $body, array $headers): Request
    {
        return Request::fromRequest('POST', '/hook', headers: $headers, rawBody: $body);
    }

    public function testAtomSendsWhatAtomAccepts(): void
    {
        $http = $this->client();
        $fake = $http->fake(['*' => [503, 200]]);
        self::assertSame(2, $http->sendWebhook('https://partner.example/hook', ['type' => 'order.paid', 'id' => 7], self::SECRET)->attempts);

        [$first, $second] = $fake->sent();
        self::assertSame($first->header('webhook-id'), $second->header('webhook-id'), 'A repeated delivery keeps its identifier.');

        $headers = \array_column($first->headers, 1, 0);
        $message = $http->webhooks('shop')->receive(self::incoming((string) $first->body, $headers));
        self::assertSame(['order.paid', 7, false], [$message->type, $message->json('id'), $message->duplicate]);
        self::assertTrue($http->webhooks('shop')->receive(self::incoming((string) $first->body, $headers))->duplicate);

        $this->expectException(WebhookException::class);
        $http->webhooks('shop')->receive(self::incoming($first->body . ' ', $headers));
    }

    public function testOfficialStandardWebhooksVector(): void
    {
        $signature = \Atom\HttpClient\Webhook\WebhookSigner::signature('msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}', self::SECRET);
        self::assertSame('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=', $signature);
    }

    public function testOldMessagesAndMissingSecretsAreRejected(): void
    {
        $time = \time() - 301;
        $headers = ['webhook-id' => 'm1', 'webhook-timestamp' => (string) $time, 'webhook-signature' => \Atom\HttpClient\Webhook\WebhookSigner::signature('m1', $time, '{}', self::SECRET)];
        try {
            $this->client()->webhooks('shop')->receive(self::incoming('{}', $headers));
            self::fail('Too old, but accepted.');
        } catch (WebhookException $e) {
            self::assertSame(401, $e->status());
        }

        $this->expectException(HttpClientException::class);
        $this->client(['scheme' => 'standard', 'secret' => ''])->webhooks('shop');
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, string> $headers
     */
    #[DataProvider('schemes')]
    public function testOtherSchemes(array $source, array $headers, bool $valid): void
    {
        if (!$valid) {
            $this->expectException(WebhookException::class);
        }
        $message = $this->client($source)->webhooks('shop')->receive(self::incoming('{"id":"evt_1","type":"ping"}', $headers));
        self::assertSame('ping', $message->type);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, string>, bool}>
     */
    public static function schemes(): array
    {
        $hex = \hash_hmac('sha256', '{"id":"evt_1","type":"ping"}', 'new');
        $now = \time();
        $stripe = \hash_hmac('sha256', $now . '.{"id":"evt_1","type":"ping"}', 'new');
        $github = ['scheme' => 'github', 'secret' => 'new'];

        return [
            'github' => [$github, ['X-Hub-Signature-256' => "sha256={$hex}"], true],
            'github, wrong' => [$github, ['X-Hub-Signature-256' => 'sha256=' . \strrev($hex)], false],
            'github, no signature' => [$github, [], false],
            'two secrets' => [['scheme' => 'github', 'secret' => ['old', 'new']], ['X-Hub-Signature-256' => "sha256={$hex}"], true],
            'stripe' => [['scheme' => 'stripe', 'secret' => 'new'], ['Stripe-Signature' => "t={$now},v1=bad,v1={$stripe}"], true],
            'stripe, changed time' => [['scheme' => 'stripe', 'secret' => 'new'], ['Stripe-Signature' => 't=' . ($now + 1) . ",v1={$stripe}"], false],
            'hmac hex' => [['scheme' => 'hmac', 'secret' => 'new', 'header' => 'X-Sign'], ['X-Sign' => \strtoupper($hex)], true],
            'hmac base64' => [['scheme' => 'hmac', 'secret' => 'new', 'header' => 'X-Sign'], ['X-Sign' => \base64_encode((string) \hex2bin($hex))], true],
        ];
    }

    public function testAcceptProcessesOnceAfterTheResponseAndAgainAfterAFailure(): void
    {
        $source = ['scheme' => 'github', 'secret' => 'k'];
        $request = self::incoming('{"a":1}', ['X-Hub-Signature-256' => 'sha256=' . \hash_hmac('sha256', '{"a":1}', 'k')]);
        $receiver = $this->client($source)->webhooks('shop');
        $handled = 0;

        $receiver->accept($request, static fn() => throw new \DomainException('database is down'));
        self::assertCount(1, $this->deferred);
        try {
            ($this->deferred[0])();
        } catch (\DomainException) {
        }

        $handler = static function (WebhookMessage $message) use (&$handled): void {
            $handled += $message->json('a');
        };
        $receiver->accept($request, $handler);
        $receiver->accept($request, $handler);
        self::assertSame(0, $handled);
        self::assertCount(2, $this->deferred, 'The third delivery is a duplicate.');
        ($this->deferred[1])();
        self::assertSame(1, $handled);
    }

    public function testFakeAnswersAndRecords(): void
    {
        $http = $this->client()->baseUrl('https://api.example/v2')->retry(2, 5.0);
        $fake = $http->fake([
            'GET https://api.example/v2/users/*' => ['name' => 'Anna'],
            'https://api.example/v2/busy' => [new ConnectionException('down'), 503, 'done'],
            'https://api.example/v2/lines' => "{\"a\":1}\n{\"a\":2}",
            '*' => static fn(HttpRequest $request): HttpResponse => HttpResponse::make($request->json(), 201),
        ]);

        $started = \hrtime(true);
        self::assertSame('Anna', $http->get('/users/7', ['full' => 1])->json('name'));
        self::assertSame(['done', 3], [$http->get('/busy')->body, $http->get('/busy')->attempts + 2]);
        self::assertSame(['x' => 1], $http->post('/other', ['x' => 1])->json());
        self::assertSame([['a' => 1], ['a' => 2]], \iterator_to_array($http->stream('GET', '/lines')->jsonLines(), false));
        self::assertTrue($http->pool(['/users/1', '/users/2'])->allOk());
        self::assertLessThan(1000, (\hrtime(true) - $started) / 1e6, 'Tests must not wait for retry pauses.');

        $fake->assertSent('GET https://api.example/v2/users/*', 3);
        $fake->assertSent(static fn(HttpRequest $request): bool => $request->json() === ['x' => 1]);
        $http->fake([]);
        $this->expectException(HttpClientException::class);
        $http->get('/unexpected');
    }

    public function testShippedConfigurationMatchesTheCode(): void
    {
        $config = require \dirname(__DIR__, 3) . '/config/http.php';
        self::assertFalse(HttpClient::fromConfig($config, new Async())->diagnostics()['persistentConnections']);

        // `HTTP_*` variables can be set by a visitor through request headers under CGI and FPM.
        \preg_match_all("/env\('([A-Z_]+)'/", (string) \file_get_contents(\dirname(__DIR__, 3) . '/config/http.php'), $names);
        foreach ($names[1] as $name) {
            self::assertStringStartsNotWith('HTTP_', $name);
        }
    }

    public function testMessageHandledByAnotherProcessIsADuplicate(): void
    {
        $body = '{"id":1}';
        $request = self::incoming($body, ['X-Signature' => \hash_hmac('sha256', $body, 'secret')]);
        $claims = new SharedCounter($this->dir . '/claims');
        $receiver = WebhookReceiver::fromConfig(
            'shop',
            ['scheme' => 'hmac', 'secret' => 'secret'],
            new Psr16Cache(new ArrayAdapter()),
            claims: $claims,
        );

        // Another process has checked the same message and is about to store it.
        $key = 'webhook.' . \hash('sha256', "shop\0" . \hash('sha256', $body));
        self::assertTrue($claims->addOnce($key, 10));
        self::assertTrue($receiver->receive($request)->duplicate);

        $claims->forget($key);
        self::assertFalse($receiver->receive($request)->duplicate);
        self::assertTrue($receiver->receive($request)->duplicate);
        self::assertSame(0, $claims->value($key), 'The claim must not outlive the check.');
    }
}
