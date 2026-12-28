<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use Atom\Atom;
use Atom\Atpi\Atpi;
use Atom\Atpi\AtpiEnvelope;
use Atom\Atpi\AtpiErrorCode;
use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Log\LogTraceEvent;
use Atom\Log\T4LOG;
use Atom\Router;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * What a visitor and the log get for a right address, a wrong method and an unknown address.
 */
final class RoutingAnswersTest extends TestCase
{
    private string $logDirectory;
    private Atom $app;
    private ?Atom $previousApp = null;

    protected function setUp(): void
    {
        $this->logDirectory = \dirname(__DIR__, 3) . '/runtime/temp/routing_' . \bin2hex(\random_bytes(4));
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;

        /** @var Atom $app */
        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->log = new T4LOG(['logRootDir' => $this->logDirectory . '/']);
        $app->router = new Router(Request::create(), Response::createIsolated());
        $app->atpi = new Atpi($app->router, null, null, null, ['on' => true, 'prefix' => 'atpi']);
        $this->app = CompleteApplication::of($app);
        Atom::$app = $app;
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
        \array_map(\unlink(...), \glob($this->logDirectory . '/{,dev/}*.*', \GLOB_BRACE) ?: []);
        foreach ([$this->logDirectory . '/dev', $this->logDirectory] as $directory) {
            if (\is_dir($directory)) {
                \rmdir($directory);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function identifiers(): iterable
    {
        yield 'number' => ['15'];
        yield 'UUID' => ['0198c0de-7a11-7f00-8000-00000000abcd'];
        yield 'name in an address' => ['nowa-oferta_2026'];
    }

    #[DataProvider('identifiers')]
    public function testParameterWithoutAPatternAcceptsEveryUsualIdentifier(string $id): void
    {
        $this->app->router->get('/offer/{id}/edit', static fn(Request $request): string => 'offer ' . $request->getRouteParam('id'));

        self::assertSame('offer ' . $id, $this->send('GET', "/offer/{$id}/edit")[0]);
        self::assertSame(404, $this->send('GET', "/offer/{$id}/x/edit")[1]->getStatusCode());
    }

    public function testKnownAddressWithAnotherMethodIsNotAMissingPage(): void
    {
        $this->app->router->get('/offer/{id}', static fn(): string => 'shown');
        $this->app->router->put('/offer/{id}', static fn(): string => 'changed');

        [, $response] = $this->send('DELETE', '/offer/5');
        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, PUT, HEAD', $response->getHeader('Allow'));

        [, $unknown] = $this->send('DELETE', '/other/5');
        self::assertSame(404, $unknown->getStatusCode());
        self::assertNull($unknown->getHeader('Allow'));
    }

    public function testWrongMethodInAtpiHasItsOwnCode(): void
    {
        $this->app->atpi->get('/v1/offers', static fn(): array => []);

        [$body, $response] = $this->send('POST', '/atpi/v1/offers');
        self::assertSame(405, $response->getStatusCode());
        self::assertSame('METHOD_NOT_ALLOWED', \json_decode($body, true)['error']['code'] ?? \json_decode($body, true)['code'] ?? null);
    }

    public function testHeadIsAnsweredByTheGetRouteWithoutContent(): void
    {
        $this->app->router->get('/report/{id}', static function (Request $request, Response $response): string {
            $response->setHeader('X-Report', (string) $request->getRouteParam('id'));
            return 'long content';
        });
        $this->app->atpi->get('/v1/file', static fn(): AtpiEnvelope => AtpiEnvelope::error(AtpiErrorCode::NotFound, 'No such file.', 404));

        [$body, $response] = $this->send('HEAD', '/report/7');
        self::assertSame(['', 200, '7'], [$body, $response->getStatusCode(), $response->getHeader('X-Report')]);

        [$body, $response] = $this->send('HEAD', '/atpi/v1/file');
        self::assertSame(['', 404], [$body, $response->getStatusCode()]);
    }

    public function testRefusalsDoNotFillTheLogWithErrors(): void
    {
        $priorities = [];
        $this->app->log->onLogTrace('test', static function (LogTraceEvent $event) use (&$priorities): void {
            $priorities[] = $event->priority;
        });
        $this->app->router->get('/library', static fn(): never => throw new RuntimeException('Taken from another server', 404));
        $this->app->router->get('/broken', static fn(): never => throw new RuntimeException('Broken'));
        $this->app->router->get('/hidden', static fn(): never => throw new NotFoundException());

        foreach (['/none', '/hidden', '/library', '/broken'] as $address) {
            $this->send('GET', $address);
        }

        self::assertSame(
            [T4LOG::PRIORITY_NOTICE, T4LOG::PRIORITY_NOTICE, T4LOG::PRIORITY_WARNING, T4LOG::PRIORITY_ERR],
            $priorities,
        );
    }

    /**
     * @return array{string, Response}
     */
    private function send(string $method, string $address): array
    {
        $response = Response::createIsolated();

        return [$this->app->handle(Request::fromRequest($method, $address), $response), $response];
    }

    public function testOtherSitesMayCallAtpiOnlyWhenTheyAreAllowed(): void
    {
        foreach ([[[], null], [['allowCredentials' => true], null], [['allowOrigin' => '*'], '*'], [['allowOrigin' => 'https://a.test'], 'https://a.test'], [['on' => false, 'allowOrigin' => '*'], null]] as [$cors, $expected]) {
            $response = Response::createIsolated();
            $atpi = new Atpi($this->app->router, null, null, null, ['on' => true, 'cors' => $cors]);
            $atpi->applyCorsHeaders($response);

            self::assertSame($expected, $response->getHeader('Access-Control-Allow-Origin'));
            self::assertSame($expected ?? '', $atpi->corsOrigin());
            self::assertFalse($atpi->corsAllowsCredentials());
            self::assertSame($expected !== null, $response->hasHeader('Access-Control-Allow-Methods'));
        }
    }

    public function testListOfOriginsIsRefusedInsteadOfLettingEverySiteIn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Atpi($this->app->router, null, null, null, ['on' => true, 'cors' => ['allowOrigin' => ['https://a.test']]]);
    }

    public function testRouteWithoutTheNameOfAMethodIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->app->router->get('/broken', [Atom::class]);
        $this->app->router->review();
    }
}
