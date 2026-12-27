<?php

declare(strict_types=1);

namespace Atom\Atpi;

use Atom\Atom;
use Atom\Atpi\Exception\AtpiException;
use Atom\Atpi\Exception\AtpiValidationException;
use Atom\Controller;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\Model;
use Override;
use Time\Duration;

/**
 * Base controller for Atom ATPI (API-only) endpoints.
 *
 * Strictly forbids HTML template rendering (`render()`) and provides fluent helpers
 * for standardized `AtpiEnvelope` JSON responses, pagination, RFC 9457 Problem Details,
 * typed `Model` binding/validation, authentication checks, and LiveData SSE streams.
 */
abstract class AtpiController extends Controller
{
    /**
     * HTML view rendering is strictly forbidden inside `AtpiController`.
     *
     * @param array<string, mixed> $params
     */
    #[Override]
    public function render(string $view, array $params = []): never
    {
        $expected = ResponseFormat::Json;
        if (isset(Atom::$app, Atom::$app->response) && Atom::$app->response->getEnforcedFormat()->isDataFormat()) {
            $expected = Atom::$app->response->getEnforcedFormat();
        } elseif (isset(Atom::$app, Atom::$app->atpi)) {
            $expected = Atom::$app->atpi->defaultFormat();
        }

        throw new ResponseFormatViolationException(
            $expected,
            "AtpiController::render('{$view}')",
            'HTML view rendering is strictly forbidden in AtpiController; return structured API data via ok(), created(), xml(), paginated(), or fail().',
        );
    }

    /**
     * Dynamically overrides the active ATPI output format for this action (e.g. `ResponseFormat::Xml`, `'json'`, `'text'`)
     * while keeping HTML/UI rendering strictly forbidden.
     */
    protected function withFormat(ResponseFormat|string $format): Response
    {
        $this->atpi()->overrideResponseFormat($this->response(), $format);
        return $this->response();
    }

    /**
     * @param array<string, mixed> $meta
     */
    protected function ok(mixed $data = null, ?string $message = null, array $meta = []): string
    {
        return $this->atpi()->sendEnvelope(
            $this->response(),
            AtpiEnvelope::success($data, HttpStatus::Ok, AtpiErrorCode::Ok, $message, $meta),
            $this->request(),
        );
    }

    /**
     * @param array<string, mixed> $meta
     */
    protected function created(
        mixed $data = null,
        ?string $location = null,
        ?string $message = null,
        array $meta = [],
    ): string {
        $res = $this->response();
        if ($location !== null && $location !== '') {
            $res->setHeader('Location', $location);
        }

        return $this->atpi()->sendEnvelope(
            $res,
            AtpiEnvelope::success($data, HttpStatus::Created, AtpiErrorCode::Created, $message, $meta),
            $this->request(),
        );
    }

    /**
     * @param array<string, mixed> $meta
     */
    protected function accepted(mixed $data = null, ?string $message = null, array $meta = []): string
    {
        return $this->atpi()->sendEnvelope(
            $this->response(),
            AtpiEnvelope::success($data, HttpStatus::Accepted, AtpiErrorCode::Accepted, $message, $meta),
            $this->request(),
        );
    }

    protected function noContent(): string
    {
        return $this->response()->noContent();
    }

    /**
     * @param iterable<mixed> $items
     * @param array<string, mixed> $extraMeta
     */
    protected function paginated(
        iterable $items,
        int $total,
        int $page = 1,
        int $perPage = 20,
        array $extraMeta = [],
    ): string {
        return $this->atpi()->sendEnvelope(
            $this->response(),
            AtpiEnvelope::paginated($items, $total, $page, $perPage, $extraMeta),
            $this->request(),
        );
    }

    /**
     * @param iterable<mixed> $items
     * @param array<string, mixed> $extraMeta
     */
    protected function cursorPaginated(
        iterable $items,
        ?string $nextCursor,
        ?string $prevCursor = null,
        int $perPage = 20,
        array $extraMeta = [],
    ): string {
        return $this->atpi()->sendEnvelope(
            $this->response(),
            AtpiEnvelope::cursorPaginated($items, $nextCursor, $prevCursor, $perPage, $extraMeta),
            $this->request(),
        );
    }

    /**
     * @param iterable<mixed> $records
     */
    protected function ndjson(iterable $records, int|HttpStatus $status = HttpStatus::Ok): string
    {
        $this->atpi()->overrideResponseFormat($this->response(), ResponseFormat::NdJson);
        return $this->response()->ndjson($records, $status);
    }

    /**
     * Emits an XML response (overriding the active ATPI format to `ResponseFormat::Xml` for this endpoint).
     */
    protected function xml(
        mixed $data,
        int|HttpStatus $status = HttpStatus::Ok,
        ?string $rootElement = null,
    ): string {
        $this->atpi()->overrideResponseFormat($this->response(), ResponseFormat::Xml);
        return $this->response()->xml($data, $status, $rootElement ?? $this->atpi()->xmlRootElement());
    }

    /**
     * Emits a plain-text response (overriding the active ATPI format to `ResponseFormat::Text` for this endpoint).
     */
    protected function text(string $content, int|HttpStatus $status = HttpStatus::Ok): string
    {
        $this->atpi()->overrideResponseFormat($this->response(), ResponseFormat::Text);
        return $this->response()->text($content, $status);
    }

    /**
     * @param array<string, mixed> $extensions
     */
    protected function problem(
        int|HttpStatus $status,
        string $title,
        string $detail = '',
        string $type = 'about:blank',
        array $extensions = [],
    ): string {
        $this->atpi()->overrideResponseFormat($this->response(), ResponseFormat::ProblemJson);
        return $this->response()->problem($status, $title, $detail, $type, $extensions);
    }

    /**
     * @param array<string, mixed>|null $errors
     */
    protected function fail(
        AtpiErrorCode|string $code,
        string $message,
        int|HttpStatus|null $status = null,
        ?array $errors = null,
    ): string {
        return $this->atpi()->sendEnvelope(
            $this->response(),
            AtpiEnvelope::error($code, $message, $status, $errors),
            $this->request(),
        );
    }

    /**
     * @param array<string, mixed>|null $errors
     */
    protected function badRequest(string $message = 'Bad request.', ?array $errors = null): string
    {
        return $this->fail(AtpiErrorCode::BadRequest, $message, HttpStatus::BadRequest, $errors);
    }

    protected function unauthorized(string $message = 'Unauthorized.'): string
    {
        return $this->fail(AtpiErrorCode::Unauthorized, $message, HttpStatus::Unauthorized);
    }

    protected function forbidden(string $message = 'Forbidden.'): string
    {
        return $this->fail(AtpiErrorCode::Forbidden, $message, HttpStatus::Forbidden);
    }

    protected function notFound(string $message = 'Resource not found.'): string
    {
        return $this->fail(AtpiErrorCode::NotFound, $message, HttpStatus::NotFound);
    }

    protected function conflict(string $message = 'Resource conflict.'): string
    {
        return $this->fail(AtpiErrorCode::Conflict, $message, HttpStatus::Conflict);
    }

    /**
     * @param Model|array<string, mixed> $errorsOrModel
     */
    protected function validationError(Model|array $errorsOrModel, string $message = 'Validation failed.'): string
    {
        $details = $errorsOrModel instanceof Model ? $errorsOrModel->errors : $errorsOrModel;
        return $this->fail(AtpiErrorCode::ValidationFailed, $message, HttpStatus::UnprocessableEntity, $details);
    }

    protected function tooManyRequests(int $retryAfterSeconds = 60, string $message = 'Too many requests.'): string
    {
        $this->response()->setHeader('Retry-After', (string) \max(1, $retryAfterSeconds));
        return $this->fail(AtpiErrorCode::RateLimited, $message, HttpStatus::TooManyRequests, [
            'retry_after_seconds' => \max(1, $retryAfterSeconds),
        ]);
    }

    /**
     * Asserts that `$request` carries `Content-Type: application/json` and returns decoded JSON array.
     *
     * @return array<string, mixed>
     */
    protected function requireJson(Request $request): array
    {
        if (!$request->isJson()) {
            throw new AtpiException(
                AtpiErrorCode::UnsupportedMediaType,
                'Expected Content-Type: application/json.',
                HttpStatus::UnsupportedMediaType,
            );
        }

        return $request->getBody();
    }

    /**
     * Extracts a required `Bearer` token or throws a `401 Unauthorized` `AtpiException`.
     */
    protected function requireBearerToken(Request $request): string
    {
        $token = $request->getBearerToken();
        if ($token === null) {
            throw new AtpiException(
                AtpiErrorCode::Unauthorized,
                'Missing or invalid Authorization Bearer token.',
                HttpStatus::Unauthorized,
            );
        }

        return $token;
    }

    /**
     * Binds incoming request data into `$model`, runs `$model->validate()`, and throws `AtpiValidationException` (`422`) on failure.
     *
     * @template T of Model
     * @param T $model
     * @return T
     */
    protected function requireValidModel(Request $request, Model $model): Model
    {
        $request->fillModel($model);
        if (!$model->validate()) {
            throw AtpiValidationException::fromModel($model);
        }

        return $model;
    }

    /**
     * Streams Server-Sent Events (`EventSource` / LiveData) directly from an endpoint.
     *
     * @param iterable<mixed>|callable(): iterable<mixed> $eventsOrProducer
     */
    protected function sse(
        Response $response,
        iterable|callable $eventsOrProducer,
        int|Duration|null $retry = null,
    ): string {
        $response->lockFormat(ResponseFormat::EventStream, strict: true);
        return Atom::$app->liveData->stream($response, $eventsOrProducer, $retry);
    }

    protected function request(): Request
    {
        return Atom::$app->currentRequest();
    }

    protected function response(): Response
    {
        return Atom::$app->currentResponse();
    }

    protected function atpi(): Atpi
    {
        return Atom::$app->atpi;
    }
}
