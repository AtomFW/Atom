<?php

declare(strict_types=1);

namespace Atom\Atpi;

use Atom\Atom;
use Atom\Atpi\Exception\AtpiException;
use Atom\Atpi\Exception\AtpiValidationException;
use Atom\Controller;
use Atom\Exception\ForbiddenException;
use Atom\Exception\NotFoundException;
use Atom\Exception\PayloadTooLargeException;
use Atom\Exception\TooManyRequestsException;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\LiveData\LiveData;
use Atom\Model;
use Atom\Router;
use Atom\Security\RateLimiter;
use Atom\Uuid\UidFactory;
use Closure;
use JsonSerializable;
use SensitiveParameter;
use Throwable;
use Time\Duration;

/**
 * Core ATPI (Atom API) subsystem (`Atom::$app->atpi`).
 *
 * Provides pure-data API routing (`get`, `post`, `put`, `patch`, `delete`, `group`, `versionGroup`, `resource`, `sse`),
 * zero-HTML overhead execution, strict output format enforcement (`ResponseFormat::Json`), automatic DTO/Model/array
 * envelope serialization, CORS preflight handling, per-API rate limiting, and HMAC-SHA256 inter-Atom request signing.
 */
final class Atpi
{
    public const string VERSION = '1.0.0';

    private bool $enabled;
    private string $prefix;
    private string $apiVersion;
    private ResponseFormat $defaultFormat;
    private bool $strictFormat;
    private bool $enforceOnPrefix;

    private bool $wrapAutoData;
    private bool $includeMeta;
    private bool $includeRequestId;
    private bool $includeDurationMs;

    private bool $corsEnabled;
    private string $corsAllowOrigin;
    /** @var list<string> */
    private array $corsAllowMethods;
    /** @var list<string> */
    private array $corsAllowHeaders;
    private int $corsMaxAgeSeconds;
    private bool $corsAllowCredentials;

    private string $apiKeyHeader;
    private string $hmacSecret;
    private string $signatureHeader;
    private string $timestampHeader;
    private int $maxSignatureSkewSeconds;

    private bool $rateLimitEnabled;
    private string $currentGroupPrefix = '';

    public function __construct(
        private readonly Router $router,
        private readonly ?RateLimiter $rateLimiter = null,
        private readonly ?UidFactory $uidFactory = null,
        private readonly ?LiveData $liveData = null,
        #[SensitiveParameter]
        array $config = [],
    ) {
        $this->enabled = (bool) ($config['on'] ?? true);
        $rawPrefix = \trim((string) ($config['prefix'] ?? '/atpi'));
        $this->prefix = $rawPrefix === '' || $rawPrefix === '/' ? '' : ('/' . \trim($rawPrefix, '/'));
        $this->apiVersion = (string) ($config['version'] ?? 'v1');
        $this->defaultFormat = ResponseFormat::fromName((string) ($config['defaultFormat'] ?? 'json'));
        if ($this->defaultFormat === ResponseFormat::Any) {
            $this->defaultFormat = ResponseFormat::Json;
        }
        $this->strictFormat = (bool) ($config['strictFormat'] ?? true);
        $this->enforceOnPrefix = (bool) ($config['enforceOnPrefix'] ?? false);

        $envCfg = \is_array($config['envelope'] ?? null) ? $config['envelope'] : [];
        $this->wrapAutoData = (bool) ($envCfg['wrapAutoData'] ?? true);
        $this->includeMeta = (bool) ($envCfg['includeMeta'] ?? true);
        $this->includeRequestId = (bool) ($envCfg['includeRequestId'] ?? true);
        $this->includeDurationMs = (bool) ($envCfg['includeDurationMs'] ?? true);

        $corsCfg = \is_array($config['cors'] ?? null) ? $config['cors'] : [];
        $this->corsEnabled = (bool) ($corsCfg['on'] ?? true);
        $this->corsAllowOrigin = (string) ($corsCfg['allowOrigin'] ?? '*');
        $this->corsAllowMethods = \is_array($corsCfg['allowMethods'] ?? null)
            ? \array_values(\array_map(\strval(...), $corsCfg['allowMethods']))
            : ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
        $this->corsAllowHeaders = \is_array($corsCfg['allowHeaders'] ?? null)
            ? \array_values(\array_map(\strval(...), $corsCfg['allowHeaders']))
            : ['Content-Type', 'Authorization', 'X-API-Key', 'X-Correlation-ID', 'Idempotency-Key', 'X-ATPI-Signature', 'X-ATPI-Timestamp', 'Last-Event-ID'];
        $this->corsMaxAgeSeconds = (int) ($corsCfg['maxAgeSeconds'] ?? 86400);
        $this->corsAllowCredentials = (bool) ($corsCfg['allowCredentials'] ?? false);

        $authCfg = \is_array($config['auth'] ?? null) ? $config['auth'] : [];
        $this->apiKeyHeader = (string) ($authCfg['apiKeyHeader'] ?? 'X-API-Key');
        $this->hmacSecret = (string) ($authCfg['hmacSecret'] ?? '');
        $this->signatureHeader = (string) ($authCfg['signatureHeader'] ?? 'X-ATPI-Signature');
        $this->timestampHeader = (string) ($authCfg['timestampHeader'] ?? 'X-ATPI-Timestamp');
        $this->maxSignatureSkewSeconds = \clamp((int) ($authCfg['maxSignatureSkewSeconds'] ?? 300), 5, 86_400);

        $rlCfg = \is_array($config['rateLimit'] ?? null) ? $config['rateLimit'] : [];
        $this->rateLimitEnabled = (bool) ($rlCfg['on'] ?? true);
        if ($this->rateLimitEnabled && $this->rateLimiter !== null) {
            $this->rateLimiter->registerPolicy(
                'atpi',
                (int) ($rlCfg['maxAttempts'] ?? 300),
                (int) ($rlCfg['decaySeconds'] ?? 60),
            );
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function defaultFormat(): ResponseFormat
    {
        return $this->defaultFormat;
    }

    public function isStrictFormat(): bool
    {
        return $this->strictFormat;
    }

    public function shouldEnforceForRequest(Request $request, bool $isDedicatedAtpiKernel = false): bool
    {
        if (!$this->enabled) {
            return false;
        }
        if ($isDedicatedAtpiKernel) {
            return true;
        }
        if ($request->getHeader('X-Atom-Atpi') === '1') {
            return true;
        }
        if ($this->enforceOnPrefix && $this->prefix !== '' && $request->isAtpiRequest($this->prefix)) {
            return true;
        }

        return false;
    }

    /**
     * Registers an ATPI `GET` endpoint (prefixed with `$this->prefix` + active group prefix).
     *
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    public function get(string $path, callable|array $handler): self
    {
        return $this->registerRoute(['get'], $path, $handler);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    public function post(string $path, callable|array $handler): self
    {
        return $this->registerRoute(['post'], $path, $handler);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    public function put(string $path, callable|array $handler): self
    {
        return $this->registerRoute(['put'], $path, $handler);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    public function patch(string $path, callable|array $handler): self
    {
        return $this->registerRoute(['patch'], $path, $handler);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    public function delete(string $path, callable|array $handler): self
    {
        return $this->registerRoute(['delete'], $path, $handler);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    public function head(string $path, callable|array $handler): self
    {
        return $this->registerRoute(['head'], $path, $handler);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    public function any(string $path, callable|array $handler): self
    {
        return $this->registerRoute(['get', 'post', 'put', 'patch', 'delete', 'head'], $path, $handler);
    }

    /**
     * Registers a real-time Server-Sent Events (`EventSource` / LiveData) endpoint under the ATPI router.
     *
     * @param callable(Request, Response, LiveData): (iterable<mixed>|string) $producer
     */
    public function sse(string $path, callable $producer, int|Duration|null $retry = null): self
    {
        $fullUrl = $this->buildRoutePath($path);
        $liveRef = $this->liveData;

        $this->router->options($fullUrl, function (Request $req, Response $res): string {
            $this->applyCorsHeaders($res);
            return $res->noContent();
        });

        $this->router->get($fullUrl, function (Request $req, Response $res) use ($producer, $retry, $liveRef): string {
            $this->applyCorsHeaders($res);
            if ($this->rateLimitEnabled && $this->rateLimiter !== null) {
                $this->rateLimiter->enforceRequest($req, $res, 'atpi');
            }

            $res->lockFormat(ResponseFormat::EventStream, strict: true);
            $engine = $liveRef ?? (isset(Atom::$app) ? Atom::$app->liveData : new LiveData());
            $out = $producer($req, $res, $engine);

            if ($res->hasStream()) {
                return \is_string($out) ? $out : '';
            }

            if (\is_iterable($out)) {
                return $engine->stream($res, $out, $retry);
            }

            return (string) $out;
        });

        return $this;
    }

    /**
     * Groups multiple ATPI routes under a shared sub-prefix (e.g. `$app->atpi->group('/admin', fn(Atpi $api) => ...)`).
     *
     * @param callable(self): void $registrar
     */
    public function group(string $subPrefix, callable $registrar): self
    {
        $previous = $this->currentGroupPrefix;
        $cleanSub = '/' . \trim($subPrefix, '/');
        $this->currentGroupPrefix = \rtrim($previous, '/') . ($cleanSub === '/' ? '' : $cleanSub);

        try {
            $registrar($this);
        } finally {
            $this->currentGroupPrefix = $previous;
        }

        return $this;
    }

    /**
     * Groups ATPI routes under a version segment (e.g. `/atpi/v1/...`).
     *
     * @param callable(self): void $registrar
     */
    public function versionGroup(?string $version, callable $registrar): self
    {
        $ver = $version !== null && \trim($version) !== '' ? \trim($version, '/') : $this->apiVersion;
        return $this->group('/' . $ver, $registrar);
    }

    /**
     * Registers standard RESTful ATPI endpoints (`index`, `store`, `show`, `update`, `destroy`) for `$controllerClass`.
     *
     * @param class-string<Controller> $controllerClass
     */
    public function resource(string $resourcePath, string $controllerClass, string $idPattern = '\\w+'): self
    {
        $base = '/' . \trim($resourcePath, '/');
        $itemPath = $base . '/{id:' . $idPattern . '}';

        if (\method_exists($controllerClass, 'index')) {
            $this->get($base, [$controllerClass, 'index']);
        }
        if (\method_exists($controllerClass, 'store')) {
            $this->post($base, [$controllerClass, 'store']);
        }
        if (\method_exists($controllerClass, 'show')) {
            $this->get($itemPath, [$controllerClass, 'show']);
        }
        if (\method_exists($controllerClass, 'update')) {
            $this->put($itemPath, [$controllerClass, 'update']);
            $this->patch($itemPath, [$controllerClass, 'update']);
        }
        if (\method_exists($controllerClass, 'destroy')) {
            $this->delete($itemPath, [$controllerClass, 'destroy']);
        }

        return $this;
    }

    /**
     * Prepares `$response` for ATPI execution (CORS, correlation `X-Request-ID`, format lock, rate limiting).
     * Returns an immediate preflight body string (`''` with `204`) if `$request` is an `OPTIONS` preflight, or `null` to continue.
     */
    public function prepareRequest(Request $request, Response $response, bool $enforceRateLimit = true): ?string
    {
        $this->applyCorsHeaders($response);

        $requestId = $this->resolveOrCreateRequestId($request, $response);
        if ($this->includeRequestId && $requestId !== '') {
            $response->setHeader('X-Request-ID', $requestId);
        }

        if ($request->isOptions()) {
            return $response->noContent();
        }

        if ($enforceRateLimit && $this->rateLimitEnabled && $this->rateLimiter !== null) {
            $this->rateLimiter->enforceRequest($request, $response, 'atpi');
        }

        if (!$request->wantsEventStream()) {
            $response->lockFormat($this->defaultFormat, $this->strictFormat);
        }

        return null;
    }

    /**
     * Serializes an `AtpiEnvelope` onto `$response` with standard metadata (`version`, `request_id`, `timestamp`, `duration_ms`).
     */
    public function sendEnvelope(
        Response $response,
        AtpiEnvelope $envelope,
        ?Request $request = null,
        ?float $durationMs = null,
    ): string {
        $enriched = $this->includeMeta
            ? $envelope->withMeta($this->buildMeta($request, $response, $durationMs))
            : $envelope;

        $response->assertFormatAllowed(ResponseFormat::Json, 'Atpi::sendEnvelope()');
        $response->statusCode($enriched->status);
        $response->setHeader('Content-Type', ResponseFormat::Json->contentType());

        return $enriched->toJson();
    }

    /**
     * Normalizes any route/controller return value (`array`, `Model`, `AtpiEnvelope`, `JsonSerializable`, scalar, or `string`)
     * into a strict ATPI response string!
     */
    public function normalizeReturnValue(
        mixed $value,
        Request $request,
        Response $response,
        ?float $durationMs = null,
    ): string {
        if ($response->hasStream()) {
            return \is_string($value) ? $value : '';
        }

        if ($response->getHttpStatus()?->isEmptyBody() === true || $request->isHead()) {
            return '';
        }

        if ($value instanceof AtpiEnvelope) {
            return $this->sendEnvelope($response, $value, $request, $durationMs);
        }

        if (\is_string($value)) {
            $response->assertPayloadConformsToFormat($value);
            return $value;
        }

        $normalizedData = self::extractSerializableData($value);

        if ($this->wrapAutoData) {
            $status = $response->getStatusCode();
            $isOk = $status >= 200 && $status < 400;
            $envelope = $isOk
                ? AtpiEnvelope::success($normalizedData, $status)
                : AtpiEnvelope::error(AtpiErrorCode::BadRequest, $response->getStatusReason(), $status, \is_array($normalizedData) ? $normalizedData : null);

            return $this->sendEnvelope($response, $envelope, $request, $durationMs);
        }

        return $response->json($normalizedData, $response->getStatusCode());
    }

    /**
     * Renders any `Throwable` strictly as a redacted JSON `AtpiEnvelope` (never HTML!).
     */
    public function renderThrowable(
        Throwable $throwable,
        Request $request,
        Response $response,
        bool $debug = false,
        ?float $durationMs = null,
    ): string {
        $this->applyCorsHeaders($response);

        // Unlock conflicting format if e.g. a format violation occurred so JSON error envelope can be emitted cleanly
        if ($response->getEnforcedFormat() !== ResponseFormat::Any && !$response->getEnforcedFormat()->isCompatibleWith(ResponseFormat::Json)) {
            $response->unlockFormat();
        }

        [$code, $status, $message, $details] = $this->classifyThrowable($throwable, $response, $debug);

        if ($throwable instanceof TooManyRequestsException) {
            $response->setHeader('Retry-After', (string) $throwable->retryAfterSeconds());
        }

        $envelope = AtpiEnvelope::error(
            code: $code,
            message: $message,
            status: $status,
            errors: $details,
        );

        return $this->sendEnvelope($response, $envelope, $request, $durationMs);
    }

    /**
     * Computes an HMAC-SHA256 signature (`timestamp.method.path.body`) for secure inter-Atom `atpi` calls.
     */
    public function signPayload(
        string $method,
        string $path,
        string $rawBody = '',
        ?int $timestamp = null,
        #[SensitiveParameter]
        ?string $secretOverride = null,
    ): array {
        $secret = $secretOverride ?? $this->hmacSecret;
        if ($secret === '') {
            throw new AtpiException(AtpiErrorCode::InternalError, 'ATPI HMAC secret is not configured.');
        }

        $ts = $timestamp ?? \time();
        $canonical = $ts . '.' . \strtoupper(\trim($method)) . '.' . $path . '.' . $rawBody;
        $signature = \hash_hmac('sha256', $canonical, $secret);

        return [
            $this->timestampHeader => (string) $ts,
            $this->signatureHeader => $signature,
        ];
    }

    /**
     * Verifies an incoming HMAC-SHA256 signed inter-Atom `Request` using constant-time `hash_equals()` and anti-replay skew checks.
     */
    public function verifySignedRequest(
        Request $request,
        #[SensitiveParameter]
        ?string $secretOverride = null,
        ?int $nowEpoch = null,
    ): bool {
        $secret = $secretOverride ?? $this->hmacSecret;
        if ($secret === '') {
            return false;
        }

        $providedSig = $request->getHeader($this->signatureHeader);
        $rawTs = $request->getHeader($this->timestampHeader);
        if ($providedSig === null || $rawTs === null || !\ctype_digit(\trim($rawTs))) {
            return false;
        }

        $ts = (int) \trim($rawTs);
        $now = $nowEpoch ?? \time();
        if (\abs($now - $ts) > $this->maxSignatureSkewSeconds) {
            return false;
        }

        $canonical = $ts . '.' . \strtoupper($request->getMethod()) . '.' . $request->getUrl() . '.' . $request->getRawBody();
        $expectedSig = \hash_hmac('sha256', $canonical, $secret);

        return \hash_equals($expectedSig, \trim($providedSig));
    }

    /**
     * Constant-time verification of an API key (from `X-API-Key` or `Bearer`) against one or more valid secrets.
     *
     * @param string|list<string> $validKeys
     */
    public function verifyApiKey(
        Request $request,
        #[SensitiveParameter]
        string|array $validKeys,
    ): bool {
        $candidate = $request->getApiKey($this->apiKeyHeader) ?? $request->getBearerToken();
        if ($candidate === null || $candidate === '') {
            return false;
        }

        $keys = \is_array($validKeys) ? $validKeys : [$validKeys];
        foreach ($keys as $valid) {
            if ($valid !== '' && \hash_equals($valid, $candidate)) {
                return true;
            }
        }

        return false;
    }

    public function applyCorsHeaders(Response $response): void
    {
        if (!$this->corsEnabled) {
            return;
        }

        $response->withCors(
            allowOrigin: $this->corsAllowOrigin,
            methods: $this->corsAllowMethods,
            headers: $this->corsAllowHeaders,
            maxAgeSeconds: $this->corsMaxAgeSeconds,
            allowCredentials: $this->corsAllowCredentials,
        );
    }

    /**
     * @param list<string> $methods
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    private function registerRoute(array $methods, string $path, callable|array $handler): self
    {
        $fullUrl = $this->buildRoutePath($path);

        $this->router->options($fullUrl, function (Request $req, Response $res): string {
            $this->applyCorsHeaders($res);
            return $res->noContent();
        });

        $wrapped = function (Request $req, Response $res) use ($handler): string {
            $startedNs = \hrtime(true);
            $preflight = $this->prepareRequest($req, $res);
            if ($preflight !== null) {
                return $preflight;
            }

            $rawResult = $this->invokeRouteTarget($handler, $req, $res);
            $durationMs = \round((\hrtime(true) - $startedNs) / 1_000_000, 3);

            return $this->normalizeReturnValue($rawResult, $req, $res, $durationMs);
        };

        foreach ($methods as $method) {
            $m = \strtolower($method);
            match ($m) {
                'get' => $this->router->get($fullUrl, $wrapped),
                'post' => $this->router->post($fullUrl, $wrapped),
                'put' => $this->router->put($fullUrl, $wrapped),
                'patch' => $this->router->patch($fullUrl, $wrapped),
                'delete' => $this->router->delete($fullUrl, $wrapped),
                'head' => $this->router->head($fullUrl, $wrapped),
                default => null,
            };
        }

        return $this;
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     */
    private function invokeRouteTarget(callable|array $handler, Request $req, Response $res): mixed
    {
        if (\is_array($handler) && isset($handler[0], $handler[1])) {
            $ctrlOrCls = $handler[0];
            /** @var Controller $controller */
            $controller = \is_string($ctrlOrCls) ? new $ctrlOrCls() : $ctrlOrCls;
            $action = (string) $handler[1];
            $controller->action = $action;
            if (isset(Atom::$app)) {
                Atom::$app->controller = $controller;
            }

            foreach ($controller->getMiddlewares() as $middleware) {
                $middleware->execute();
            }

            return $controller->{$action}($req, $res);
        }

        /** @var Closure|callable $handler */
        return $handler($req, $res);
    }

    private function buildRoutePath(string $path): string
    {
        $cleanPath = '/' . \trim($path, '/');
        $combined = $this->prefix . $this->currentGroupPrefix . ($cleanPath === '/' ? '' : $cleanPath);

        return $combined === '' ? '/' : $combined;
    }

    private function resolveOrCreateRequestId(Request $request, Response $response): string
    {
        $existingHeader = $response->getHeader('X-Request-ID');
        if ($existingHeader !== null && $existingHeader !== '') {
            return $existingHeader;
        }

        $incoming = $request->getCorrelationId('X-Correlation-ID') ?? $request->getCorrelationId('X-Request-ID');
        if ($incoming !== null) {
            return $incoming;
        }

        if ($this->uidFactory !== null) {
            return (string) $this->uidFactory->generate();
        }

        return \bin2hex(\random_bytes(8));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMeta(?Request $request, Response $response, ?float $durationMs): array
    {
        $meta = [
            'atpi' => self::VERSION,
            'version' => $this->apiVersion,
            'timestamp' => \gmdate(\DATE_ATOM),
        ];

        if ($this->includeRequestId) {
            $reqId = $request !== null ? $this->resolveOrCreateRequestId($request, $response) : $response->getHeader('X-Request-ID');
            if ($reqId !== null && $reqId !== '') {
                $meta['request_id'] = $reqId;
            }
        }

        if ($this->includeDurationMs && $durationMs !== null) {
            $meta['duration_ms'] = \round(\max(0.0, $durationMs), 3);
        }

        return $meta;
    }

    /**
     * @return array{0: AtpiErrorCode, 1: HttpStatus, 2: string, 3: array<string, mixed>|null}
     */
    private function classifyThrowable(Throwable $e, Response $response, bool $debug): array
    {
        if ($e instanceof AtpiValidationException) {
            return [AtpiErrorCode::ValidationFailed, HttpStatus::UnprocessableEntity, $e->getMessage(), $e->details];
        }

        if ($e instanceof AtpiException) {
            return [$e->errorCode, $e->httpStatus, $e->getMessage(), $e->details];
        }

        if ($e instanceof TooManyRequestsException) {
            return [
                AtpiErrorCode::RateLimited,
                HttpStatus::TooManyRequests,
                $e->getMessage(),
                $e->decision->toArray(),
            ];
        }

        if ($e instanceof PayloadTooLargeException) {
            return [
                AtpiErrorCode::PayloadTooLarge,
                HttpStatus::PayloadTooLarge,
                $e->getMessage(),
                ['actual_bytes' => $e->actualBytes, 'max_allowed_bytes' => $e->maxAllowedBytes],
            ];
        }

        if ($e instanceof ResponseFormatViolationException) {
            return [
                AtpiErrorCode::FormatViolation,
                HttpStatus::NotAcceptable,
                $e->getMessage(),
                ['expected_format' => $e->expectedFormat->value, 'attempted' => $e->attemptedDescription],
            ];
        }

        if ($e instanceof NotFoundException) {
            return [AtpiErrorCode::NotFound, HttpStatus::NotFound, $e->getMessage() ?: 'Endpoint not found.', null];
        }

        if ($e instanceof ForbiddenException) {
            return [AtpiErrorCode::Forbidden, HttpStatus::Forbidden, $e->getMessage() ?: 'Forbidden.', null];
        }

        $rawCode = (int) $e->getCode();
        $httpStatus = ($rawCode >= 400 && $rawCode <= 599)
            ? (HttpStatus::tryFrom($rawCode) ?? HttpStatus::InternalServerError)
            : HttpStatus::InternalServerError;

        $atpiCode = match ($httpStatus) {
            HttpStatus::BadRequest => AtpiErrorCode::BadRequest,
            HttpStatus::Unauthorized => AtpiErrorCode::Unauthorized,
            HttpStatus::Forbidden => AtpiErrorCode::Forbidden,
            HttpStatus::NotFound => AtpiErrorCode::NotFound,
            HttpStatus::MethodNotAllowed => AtpiErrorCode::MethodNotAllowed,
            HttpStatus::Conflict => AtpiErrorCode::Conflict,
            HttpStatus::UnprocessableEntity => AtpiErrorCode::ValidationFailed,
            HttpStatus::TooManyRequests => AtpiErrorCode::RateLimited,
            HttpStatus::ServiceUnavailable => AtpiErrorCode::ServiceUnavailable,
            default => AtpiErrorCode::InternalError,
        };

        $safeMessage = ($debug || $httpStatus->isClientError())
            ? ($e->getMessage() ?: $httpStatus->reasonPhrase())
            : 'Internal server error.';

        $debugDetails = $debug
            ? [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]
            : null;

        return [$atpiCode, $httpStatus, $safeMessage, $debugDetails];
    }

    private static function extractSerializableData(mixed $value): mixed
    {
        if ($value === null || \is_scalar($value) || $value instanceof JsonSerializable) {
            return $value;
        }

        if ($value instanceof Model) {
            $vars = \get_object_vars($value);
            unset($vars['errors']);
            return $vars;
        }

        if (\is_array($value)) {
            $mapped = [];
            foreach ($value as $k => $v) {
                $mapped[$k] = self::extractSerializableData($v);
            }
            return $mapped;
        }

        if (\is_object($value) && \method_exists($value, 'toArray')) {
            return $value->toArray();
        }

        return $value;
    }
}
