<?php

declare(strict_types=1);

namespace Tests\Atom\HttpFoundation;

use Atom\Atom;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\View;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SortDirection;

final class ExpandedRequestResponseTest extends TestCase
{
    protected function setUp(): void
    {
        Request::allowBearer(true);
    }

    protected function tearDown(): void
    {
        Request::allowBearer(false);
    }

    public function testRequestAuthContentNegotiationPaginationSortingAndSseHelpers(): void
    {
        $req = Request::create(
            query: ['page' => '3', 'per_page' => '500', 'order' => 'desc', 'active' => 'true'],
            post: [],
            server: [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/atpi/v1/orders?page=3',
                'HTTPS' => 'on',
                'HTTP_HOST' => 'api.atom.local',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer tok_live_998877',
                'HTTP_ACCEPT' => 'text/event-stream;q=0.9, application/json;q=0.8',
                'HTTP_LAST_EVENT_ID' => 'evt-42',
                'HTTP_X_CORRELATION_ID' => 'corr-abc-123',
                'CONTENT_LENGTH' => '28',
            ],
            rawBody: '{"item":"gpu","qty":4}',
        );

        self::assertTrue($req->isSecure());
        self::assertSame('/atpi/v1/orders', $req->getPath());
        self::assertSame('https://api.atom.local/atpi/v1/orders?page=3', $req->getFullUrl());
        self::assertSame('tok_live_998877', $req->getBearerToken());
        self::assertSame('evt-42', $req->getLastEventId());
        self::assertSame('corr-abc-123', $req->getCorrelationId());
        self::assertSame(28, $req->getContentLength());
        self::assertTrue($req->wantsJson());
        self::assertTrue($req->wantsEventStream());
        self::assertTrue($req->isAtpiRequest('/atpi'));
        self::assertSame(ResponseFormat::EventStream, $req->negotiateFormat());

        $pageInfo = $req->pagination(defaultPerPage: 20, maxPerPage: 50);
        self::assertSame(['page' => 3, 'perPage' => 50, 'offset' => 100], $pageInfo);
        self::assertSame(SortDirection::Descending, $req->sortDirection('order'));
        self::assertTrue($req->boolean('active'));
        self::assertSame(4, $req->integer('qty', 1, 1, 10));
        self::assertSame(['item' => 'gpu'], $req->only(['item']));
    }

    public function testResponseJsonProblemNdjsonEtagAndStrictFormatLockThrowsOnHtml(): void
    {
        $res = Response::createIsolated();

        $json = $res->created(['id' => 77], '/atpi/v1/items/77');
        self::assertSame(HttpStatus::Created, $res->getHttpStatus());
        self::assertSame('/atpi/v1/items/77', $res->getHeader('Location'));
        self::assertSame('{"id":77}', $json);

        $problem = $res->problem(HttpStatus::Conflict, 'Duplicate SKU', 'SKU already exists', extensions: ['sku' => 'A-1']);
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('application/problem+json', (string) $res->getHeader('Content-Type'));
        self::assertStringContainsString('"sku":"A-1"', $problem);

        $ndjson = $res->ndjson([['a' => 1], ['a' => 2]]);
        self::assertSame("{\"a\":1}\n{\"a\":2}\n", $ndjson);

        $res->withETag('rev-9');
        $conditionalReq = Request::create(server: ['HTTP_IF_NONE_MATCH' => '"rev-9"']);
        self::assertTrue($res->isNotModified($conditionalReq));
        self::assertSame(304, $res->getStatusCode());

        // Lock to strict JSON -> HTML methods, HTML Content-Type, HTML redirects, and raw HTML payloads MUST throw!
        $strictRes = Response::createIsolated()->lockFormat(ResponseFormat::Json, strict: true);

        try {
            $strictRes->html('<h1>Forbidden HTML</h1>');
            self::fail('Expected ResponseFormatViolationException on html()');
        } catch (ResponseFormatViolationException $e) {
            self::assertSame(ResponseFormat::Json, $e->expectedFormat);
        }

        try {
            $strictRes->setHeader('Content-Type', 'text/html');
            self::fail('Expected ResponseFormatViolationException on text/html header');
        } catch (ResponseFormatViolationException $e) {
            self::assertSame(406, $e->getCode());
        }

        try {
            $strictRes->assertPayloadConformsToFormat('<!DOCTYPE html><html><body>oops</body></html>');
            self::fail('Expected ResponseFormatViolationException on raw HTML payload');
        } catch (ResponseFormatViolationException $e) {
            self::assertStringContainsString('HTML rendering is strictly forbidden', $e->getMessage());
        }
    }

    public function testViewRenderThrowsImmediatelyWhenStrictJsonResponseLockIsActive(): void
    {
        $prevApp = Atom::$app ?? null;
        try {
            /** @var Atom $mockApp */
            $mockApp = (new ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
            $mockApp->response = Response::createIsolated()->lockFormat(ResponseFormat::Json, strict: true);
            $mockApp->view = new View();
            Atom::$app = $mockApp;

            $this->expectException(ResponseFormatViolationException::class);
            $mockApp->view->renderView('home');
        } finally {
            if ($prevApp instanceof Atom) {
                Atom::$app = $prevApp;
            }
        }
    }

    public function testListInsteadOfYesOrNoGivesTheDefault(): void
    {
        $request = Request::create(['active' => ['yes']], server: ['REQUEST_METHOD' => 'GET']);

        self::assertTrue($request->boolean('active', true));
        self::assertFalse($request->boolean('active'));
    }
}
