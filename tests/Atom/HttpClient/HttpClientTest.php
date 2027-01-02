<?php

declare(strict_types=1);

namespace Tests\Atom\HttpClient;

use Atom\Component\Cache\CacheWrapper;
use Atom\HttpClient\CookieJar;
use Atom\HttpClient\Exception\BlockedUrlException;
use Atom\HttpClient\Exception\ConnectionException;
use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\RequestException;
use Atom\HttpClient\Exception\ResponseTooLargeException;
use Atom\HttpClient\Exception\TimeoutException;
use Atom\HttpClient\Exception\TooManyRedirectsException;
use Atom\HttpClient\HttpClient;
use Atom\HttpClient\HttpRequest;
use Atom\HttpClient\HttpResponse;
use Atom\HttpClient\RetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

final class HttpClientTest extends HttpServerTestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function echoed(HttpResponse $response): array
    {
        $data = $response->json();
        $data['body'] = \base64_decode($data['body']);

        return $data;
    }

    public function testMethodsBodiesAndHeaders(): void
    {
        $get = self::echoed($this->http->withQuery(['lang' => 'pl'])->get('/echo?a=1', ['b' => 'ż ó']));
        self::assertSame(['a' => '1', 'lang' => 'pl', 'b' => 'ż ó'], $get['query']);

        foreach (['post' => 'POST', 'put' => 'PUT', 'patch' => 'PATCH', 'delete' => 'DELETE'] as $call => $method) {
            $sent = self::echoed($this->http->{$call}('/echo', ['name' => 'Żółw', 'price' => 1.0]));
            self::assertSame($method, $sent['method']);
            self::assertSame('{"name":"Żółw","price":1.0}', $sent['body']);
            self::assertSame('application/json', $sent['headers']['content-type']);
            self::assertArrayNotHasKey('expect', $sent['headers']);
        }

        $form = self::echoed($this->http->asForm()->post('/echo', ['a' => ['x' => 1], 'b' => '&']));
        self::assertSame('a%5Bx%5D=1&b=%26', $form['body']);
        self::assertSame('application/x-www-form-urlencoded', $form['headers']['content-type']);

        $raw = self::echoed($this->http->withHeader('X-Raw', '1')->post('/echo', "\0raw"));
        self::assertSame("\0raw", $raw['body']);
        self::assertArrayNotHasKey('content-type', $raw['headers']);
        self::assertSame('1', $raw['headers']['x-raw']);

        self::assertSame('0', self::echoed($this->http->post('/echo'))['headers']['content-length']);
        self::assertSame('', $this->http->head('/echo')->body);
        $timings = $this->http->get('/slow?s=0.1')->timings;
        self::assertGreaterThan(80, $timings['firstByte']);
        self::assertLessThan(5000, $timings['total']);
        self::assertSame('PURGE', self::echoed($this->http->send('PURGE', '/echo'))['method']);
    }

    public function testMultipartWithFilesAndNestedFields(): void
    {
        \file_put_contents($this->dir . '/photo.txt', 'photo-bytes');
        $sent = self::echoed(
            $this->http->attachFile('photo', $this->dir . '/photo.txt')->attach('note', 'inline', 'note.md', 'text/markdown')
                ->post('/echo', ['user' => ['name' => '@/etc/passwd', 'active' => true]]),
        );

        self::assertStringStartsWith('multipart/form-data; boundary=', $sent['headers']['content-type']);
        foreach (['name="user[name]"', '@/etc/passwd', 'name="user[active]"', 'filename="photo.txt"', 'photo-bytes', 'filename="note.md"', 'inline'] as $part) {
            self::assertStringContainsString($part, $sent['body']);
        }
    }

    public function testClientsAreImmutableAndShareConnections(): void
    {
        $token = $this->http->withToken('secret');
        self::assertArrayNotHasKey('authorization', self::echoed($this->http->get('/echo'))['headers']);
        $first = self::echoed($token->get('/echo'));
        self::assertSame('Bearer secret', $first['headers']['authorization']);
        self::assertSame($first['connection'], self::echoed($this->http->get('/echo'))['connection']);

        $basic = self::echoed($this->http->get(\str_replace('http://', 'http://us%40r:p%3Aw@', self::$url) . '/echo'));
        self::assertSame('Basic ' . \base64_encode('us@r:p:w'), $basic['headers']['authorization']);
        self::assertSame('welcome', $this->http->withDigestAuth('u:ser', 'pass')->get('/digest')->body);
    }

    public function testInvalidInputIsRejectedBeforeSending(): void
    {
        $cases = [
            fn() => $this->http->withHeader('X-A', "1\r\nX-B: 2"),
            fn() => $this->http->withHeader("X\r\n", '1'),
            fn() => $this->http->withCookies(['a' => "1\r\nX: 1"])->get('/echo'),
            fn() => $this->http->send("GET\r\nX", '/echo'),
            fn() => $this->http->get('ftp://example.com/file'),
            fn() => $this->http->get('file:///etc/passwd'),
            fn() => $this->http->baseUrl('')->get('/relative'),
            fn() => $this->http->withCurlOptions([\CURLOPT_URL => 'http://other.example'])->get('/echo'),
            fn() => $this->http->httpVersion('9')->get('/echo'),
        ];
        foreach ($cases as $i => $case) {
            try {
                $case();
                self::fail("Case {$i} was accepted.");
            } catch (HttpClientException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStatusesAndErrors(): void
    {
        $missing = $this->http->get('/status?code=404&token=hidden');
        self::assertTrue($missing->failed() && $missing->isNotFound() && $missing->isClientError() && !$missing->ok());

        try {
            $this->http->throwOnError()->get('/status?code=500&token=hidden');
            self::fail('No exception.');
        } catch (RequestException $e) {
            self::assertSame(500, $e->getCode());
            self::assertSame('status', $e->response->json('error'));
            self::assertStringNotContainsString('hidden', $e->getMessage());
        }

        $started = \hrtime(true);
        try {
            $this->http->timeout(0.15)->get('/slow?s=3&token=hidden');
            self::fail('No timeout.');
        } catch (TimeoutException $e) {
            self::assertLessThan(1500, self::ms($started));
            self::assertStringNotContainsString('hidden', $e->getMessage());
        }

        $this->expectException(ConnectionException::class);
        $this->http->get('http://127.0.0.1:1/');
    }

    public function testRetriesOnlyWhatIsSafe(): void
    {
        $http = $this->http->retry(3, 0.01);

        $response = $http->get('/flaky?n=2&key=r1');
        self::assertSame(['done ', 3], [$response->body, $response->attempts]);
        // cURL itself opens a new connection when a reused one turns out to be dead, hence two drops for one retry.
        self::assertSame(2, $http->get('/drop?n=2&key=r2')->attempts);

        self::assertSame(503, $http->post('/flaky?n=1&key=r3')->status);
        self::assertSame('done x', $http->withIdempotencyKey('k')->post('/flaky?n=1&key=r4', 'x')->body);
        self::assertSame('done x', $http->retry(3, 0.01, anyMethod: true)->post('/flaky?n=1&key=r5', 'x')->body);

        $started = \hrtime(true);
        self::assertSame(200, $http->get('/flaky?n=1&key=r6&after=1')->status);
        self::assertGreaterThan(950, self::ms($started), 'Retry-After has to be respected.');
        self::assertSame(503, $http->get('/flaky?n=1&key=r7&after=3600')->status);
        self::assertSame(503, $this->http->get('/flaky?n=1&key=r8')->status, 'Retries are off by default.');
    }

    public function testHttp2AndHttp3ErrorsAreRetriedOnlyWhenSafe(): void
    {
        $policy = new RetryPolicy(retries: 1);
        $get = $this->http->request('GET', '/echo');
        $post = $this->http->request('POST', '/echo');

        // 16 and 92: HTTP/2, 95: a broken HTTP/3 stream. The server may already have executed the request.
        foreach ([16, 92, 95] as $errno) {
            self::assertNotNull($policy->delayAfter($get, 1, $errno, null));
            self::assertNull($policy->delayAfter($post, 1, $errno, null));
        }
        // 96: no QUIC connection, so nothing has been sent.
        self::assertNotNull($policy->delayAfter($post, 1, 96, null));
        self::assertNull($policy->delayAfter($get, 1, 60, null), 'A rejected certificate is final.');
    }

    public function testRedirects(): void
    {
        $response = $this->http->post('/redirect?to=/echo', ['a' => 1]);
        self::assertSame(['GET', ''], [self::echoed($response)['method'], self::echoed($response)['body']]);
        self::assertSame(self::$url . '/echo', $response->url);
        self::assertCount(1, $response->redirects);

        $kept = self::echoed($this->http->post('/redirect?code=307&to=/echo', ['a' => 1]));
        self::assertSame(['POST', '{"a":1}'], [$kept['method'], $kept['body']]);
        self::assertSame(302, $this->http->withoutRedirects()->get('/redirect?to=/echo')->status);

        $this->expectException(TooManyRedirectsException::class);
        $this->http->maxRedirects(3)->get('/loop');
    }

    public function testCredentialsDoNotFollowARedirectToAnotherSite(): void
    {
        $other = \str_replace('127.0.0.1', 'localhost', self::$url);
        $headers = self::echoed(
            $this->http->withToken('secret')->withHeaders(['X-Api-Key' => 'secret', 'X-Trace' => 'ok'])->withCookies(['s' => 'secret'])
                ->get('/redirect?to=' . \rawurlencode($other . '/echo')),
        )['headers'];

        self::assertSame('ok', $headers['x-trace']);
        self::assertStringNotContainsString('secret', (string) \json_encode($headers));
    }

    public function testPrivateNetworkIsBlockedByDefault(): void
    {
        $safe = HttpClient::fromConfig([], $this->async);
        $port = \substr((string) \strrchr(self::$url, ':'), 1);
        $urls = ["http://127.0.0.1:{$port}/", "http://2130706433:{$port}/", "http://0x7f.1:{$port}/", "http://localhost:{$port}/", "http://[::1]:{$port}/", "http://[::ffff:127.0.0.1]:{$port}/", 'http://169.254.169.254/latest', 'http://10.0.0.1/', 'http://192.168.0.1/'];
        foreach ($safe->pool($urls)->errors() as $error) {
            self::assertInstanceOf(BlockedUrlException::class, $error);
        }
        self::assertCount(\count($urls), $safe->pool($urls)->errors());

        self::assertSame(200, $safe->allowPrivateNetwork('127.0.0.0/8')->get(self::$url . '/echo')->status);
        $this->expectException(BlockedUrlException::class);
        $safe->allowPrivateNetwork('127.0.0.1')->onlyPublicNetwork()->get(self::$url . '/echo');
    }

    public function testNamePointingToAPrivateAddressAndRedirectsAreBlocked(): void
    {
        $safe = HttpClient::fromConfig([], $this->async);
        $port = \substr((string) \strrchr(self::$url, ':'), 1);
        $before = $this->stats()['counters'];

        // The name looks public, only the resolved address reveals the target.
        $error = $safe->withCurlOptions([\CURLOPT_RESOLVE => ["public.example:{$port}:127.0.0.1"]])
            ->pool(["http://public.example:{$port}/flaky?key=ssrf"])->errors()[0] ?? null;
        self::assertInstanceOf(BlockedUrlException::class, $error);
        self::assertSame($before, $this->stats()['counters'], 'The request must not reach the server.');

        $error = $safe->allowPrivateNetwork('127.0.0.1')
            ->pool([self::$url . '/redirect?to=' . \rawurlencode('http://192.168.0.1/')])->errors()[0] ?? null;
        self::assertInstanceOf(BlockedUrlException::class, $error);
    }

    /**
     * libcurl older than 7.85 has no `CURLOPT_PROTOCOLS_STR`, and older than 7.80 also no `CURLOPT_PREREQFUNCTION`.
     * Without the second one the client connects only to an address it has resolved and checked itself.
     */
    #[DataProvider('oldLibcurl')]
    public function testOldLibcurlWorksAndStillBlocksPrivateNetwork(string $missingConstants, string $ownTarget): void
    {
        $process = \proc_open(
            [\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/old_libcurl.php', $missingConstants, self::$url],
            [['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['pipe', 'w'], ['file', $this->dir . '/errors.txt', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        \proc_close($process);

        self::assertSame([
            'allowed' => 200,
            'redirect' => 200,
            'address allowed by range' => 200,
            'private address' => 'BlockedUrlException',
            'local name' => 'BlockedUrlException',
            'name with a private address' => 'BlockedUrlException',
            'redirect inside' => 'BlockedUrlException',
            'own target of the connection' => $ownTarget,
            'blocked requests received' => 0,
        ], \json_decode($output, true), $output . \file_get_contents($this->dir . '/errors.txt'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function oldLibcurl(): iterable
    {
        yield '7.80-7.84' => ['CURLOPT_PROTOCOLS_STR', 'BlockedUrlException'];
        yield 'older than 7.80' => ['CURLOPT_PROTOCOLS_STR,CURLOPT_PREREQFUNCTION', 'HttpClientException'];
    }

    public function testCompressionAndSizeLimit(): void
    {
        self::assertSame(\str_repeat('a', 5000), $this->http->get('/gzip?bytes=5000')->body);

        $this->expectException(ResponseTooLargeException::class);
        $this->http->maxResponseBytes(100_000)->get('/gzip?bytes=5000000');
    }

    public function testCookieJar(): void
    {
        $jar = new CookieJar();
        $http = $this->http->withCookieJar($jar);
        self::assertSame(['session' => 'abc 1', 'theme' => 'dark', 'evil' => '1'], $http->get('/set-cookie')->cookies());

        self::assertSame('session=abc%201; theme=dark', self::echoed($http->get('/echo'))['headers']['cookie']);
        self::assertSame(['session' => 'abc%201'], $jar->for(self::$url . '/other'));
        self::assertSame([], $jar->for('http://example.com/'), 'A site cannot set cookies for a foreign domain.');
        self::assertEquals($jar, CookieJar::fromArray($jar->toArray()));
        self::assertArrayNotHasKey('cookie', self::echoed($this->http->get('/echo'))['headers']);
    }

    public function testHooksAndCache(): void
    {
        $cache = new CacheWrapper();
        $cache->initFilesystemAdapter('http_test', 60, $this->dir . '_cache');
        $http = HttpClient::fromConfig([], $this->async, $cache)->allowPrivateNetwork()->baseUrl(self::$url)
            ->beforeSending(static fn(HttpRequest $request): HttpRequest => $request->withHeader('X-Signed', \md5($request->url)))
            ->afterResponse(static fn(HttpResponse $response): HttpResponse => $response->with(['body' => $response->body . '!']));
        self::assertSame('done !', $http->get('/flaky?n=0&key=c0')->body);

        $cached = $http->cache(60);
        self::assertSame([1, false], [$cached->get('/job?key=c1')->attempts, $cached->get('/job?key=c2')->fromCache]);
        self::assertTrue($cached->get('/job?key=c1')->fromCache);
        self::assertSame(1, $this->stats()['counters']['c1']);
        self::assertFalse($cached->withToken('other-user')->get('/job?key=c1')->fromCache);
        $cache->clear();
        $this->removeTree($this->dir . '_cache');
    }

    public function testDownloadUploadAndProgress(): void
    {
        $bytes = 3_000_000 - (3_000_000 % 16);
        $progress = [];
        $response = $this->http->onProgress(static function (int $done, int $total) use (&$progress): void {
            $progress = [$done, $total];
        })->download("/big?bytes={$bytes}", $this->dir . '/big.bin');

        self::assertSame($this->dir . '/big.bin', $response->savedTo);
        self::assertSame($bytes, \filesize($this->dir . '/big.bin'));
        self::assertSame([$bytes, $bytes], $progress);

        $many = $this->http->downloadMany([$this->dir . '/1' => '/big?bytes=160', $this->dir . '/2' => '/status?code=404']);
        self::assertSame(160, \filesize($this->dir . '/1'));
        self::assertInstanceOf(RequestException::class, $many->errors()[$this->dir . '/2']);
        self::assertSame(['1', 'big.bin'], \array_map(\basename(...), \glob($this->dir . '/*') ?: []), 'No partial files.');

        $sent = self::echoed($this->http->upload('/echo', $this->dir . '/1'));
        self::assertSame(['PUT', 160], [$sent['method'], \strlen($sent['body'])]);
        self::assertSame('application/octet-stream', $sent['headers']['content-type']);
    }

    public function testExceptionInACallbackReachesTheCaller(): void
    {
        $this->expectExceptionObject(new \DomainException('stop'));
        $this->http->onProgress(static fn() => throw new \DomainException('stop'))->get('/big?bytes=1600');
    }

    #[DataProvider('responses')]
    public function testResponseHelpers(\Closure $check): void
    {
        self::assertTrue($check());
    }

    /**
     * @return array<string, array{\Closure(): bool}>
     */
    public static function responses(): array
    {
        $json = HttpResponse::make(['user' => ['name' => 'Anna', 'tags' => ['a', 'b']], 'list' => [['x' => 1, 'y' => 2, 'extra' => 3]]]);
        $links = HttpResponse::make('', 200, ['Link' => '<https://a.example/?page=2>; rel="next", <https://a.example/?page=9>; title="x"; rel=last']);

        return [
            'dots' => [static fn(): bool => $json->json('user.tags.1') === 'b' && $json->json('user.age', 5) === 5],
            'objects' => [static fn(): bool => $json->intoList(Point::class, 'list')[0]->y === 2],
            'links' => [static fn(): bool => $links->links() === ['next' => 'https://a.example/?page=2', 'last' => 'https://a.example/?page=9']],
            'retry number' => [static fn(): bool => HttpResponse::make('', 429, ['Retry-After' => '7'])->retryAfter() === 7.0],
            'retry date' => [static fn(): bool => \abs((HttpResponse::make('', 429, ['Retry-After' => \gmdate('D, d M Y H:i:s', \time() + 60) . ' GMT'])->retryAfter() ?? 0) - 60) <= 1],
            'xml' => [static fn(): bool => (string) HttpResponse::make('<a><b>1</b></a>')->xml()->b === '1'],
            'type' => [static fn(): bool => HttpResponse::make([])->contentType() === 'application/json'],
        ];
    }

    private function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($dir);
    }
}

final readonly class Point
{
    public function __construct(public int $x, public int $y) {}
}
