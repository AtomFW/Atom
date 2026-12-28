<?php

declare(strict_types=1);

namespace Atom\Atpi;

use Atom\Atom;
use Atom\Atpi\Exception\AtpiException;
use Atom\Atpi\Exception\AtpiValidationException;
use Atom\Config\Settings;
use Atom\Controller;
use Atom\Exception\ForbiddenException;
use Atom\Exception\PasswordRequiredException;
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
use Atom\Permission\RouteAccess;
use Atom\Router;
use Atom\Security\RateLimiter;
use Atom\Security\ReplayGuard;
use Atom\Uuid\UidFactory;
use Closure;
use JsonSerializable;
use SensitiveParameter;
use Throwable;
use Time\Duration;
use WeakMap;

/**
 * Core ATPI (Atom API) subsystem (`Atom::$app->atpi`).
 *
 * Provides pure-data API routing (`get`, `post`, `put`, `patch`, `delete`, `group`, `versionGroup`, `resource`, `sse`),
 * zero-HTML overhead execution, strict output format enforcement (`Json`, `Xml`, `ProblemJson`, `NdJson`, `Text`, `Binary`),
 * per-route and per-controller format overrides, automatic DTO/Model/array envelope serialization,
 * CORS preflight handling, per-API rate limiting, and HMAC-SHA256 inter-Atom request signing.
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
    private bool $skipUiOnPrefix;
    private string $xmlRootElement;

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
    /** @var Closure(): list<string> The current secret, then others that are still accepted */
    private Closure $secrets;
    private string $signatureHeader;
    private string $timestampHeader;
    private int $maxSignatureSkewSeconds;
    private bool $acceptLegacySignature;
    private ?ReplayGuard $replayGuard = null;

    /** @var WeakMap<Request, true>|null */
    private ?WeakMap $verifiedRequests = null;

    private bool $rateLimitEnabled;
    private string $currentGroupPrefix = '';
    private ?ResponseFormat $currentGroupFormat = null;

    /** @var list<string> */
    private array $currentGroupPermissions = [];
    private bool $isCurrentGroupPublic = false;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Router $router,
        private readonly ?RateLimiter $rateLimiter = null,
        private readonly ?UidFactory $uidFactory = null,
        private readonly ?LiveData $liveData = null,
        #[SensitiveParameter]
        array $config = [],
    ) {
        $settings = Settings::of($config);
        $this->enabled = $settings->bool('on', true);
        $rawPrefix = \trim($settings->string('prefix', '/atpi'));
        $this->prefix = $rawPrefix === '' || $rawPrefix === '/' ? '' : ('/' . \trim($rawPrefix, '/'));
        $this->apiVersion = $settings->string('version', 'v1');
        $this->defaultFormat = ResponseFormat::fromName($settings->string('defaultFormat', 'json'));
        if (!$this->defaultFormat->isDataFormat()) {
            $this->defaultFormat = ResponseFormat::Json;
        }
        $this->strictFormat = $settings->bool('strictFormat', true);
        $this->enforceOnPrefix = $settings->bool('enforceOnPrefix');
        $this->skipUiOnPrefix = $settings->bool('skipUiOnPrefix', true);
        $rawXmlRoot = \trim($settings->string('xmlRootElement', 'response'));
        $this->xmlRootElement = $rawXmlRoot !== '' ? $rawXmlRoot : 'response';

        $envCfg = \is_array($config['envelope'] ?? null) ? $config['envelope'] : [];
        $this->wrapAutoData = (bool) ($envCfg['wrapAutoData'] ?? true);
        $this->includeMeta = (bool) ($envCfg['includeMeta'] ?? true);
        $this->includeRequestId = (bool) ($envCfg['includeRequestId'] ?? true);
        $this->includeDurationMs = (bool) ($envCfg['includeDurationMs'] ?? true);

        $cors = $settings->section('cors');
        $corsCfg = $cors->all();
        $this->corsEnabled = $cors->bool('on', true);
        // A list is refused, because skipping it would hide a mistake in the settings.
        [$this->corsAllowOrigin] = Settings::texts([$corsCfg['allowOrigin'] ?? '']);
        $this->corsAllowMethods = \is_array($corsCfg['allowMethods'] ?? null)
            ? Settings::texts($corsCfg['allowMethods'])
            : ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
        $this->corsAllowHeaders = \is_array($corsCfg['allowHeaders'] ?? null)
            ? Settings::texts($corsCfg['allowHeaders'])
            : ['Content-Type', 'Authorization', 'X-API-Key', 'X-Correlation-ID', 'Idempotency-Key', 'X-ATPI-Signature', 'X-ATPI-Timestamp', 'Last-Event-ID'];
        $this->corsMaxAgeSeconds = $cors->int('maxAgeSeconds', 86400);
        $this->corsAllowCredentials = $cors->bool('allowCredentials');

        $auth = $settings->section('auth');
        $this->apiKeyHeader = $auth->string('apiKeyHeader', 'X-API-Key');
        $configured = $auth->string('hmacSecret');
        $this->secrets = static fn(): array => $configured !== '' ? [$configured] : [];
        $this->signatureHeader = $auth->string('signatureHeader', 'X-ATPI-Signature');
        $this->timestampHeader = $auth->string('timestampHeader', 'X-ATPI-Timestamp');
        $this->maxSignatureSkewSeconds = \clamp($auth->int('maxSignatureSkewSeconds', 300), 5, 86_400);
        $this->acceptLegacySignature = $auth->bool('acceptLegacySignature');

        $rateLimit = $settings->section('rateLimit');
        $this->rateLimitEnabled = $rateLimit->bool('on', true);
        if ($this->rateLimitEnabled && $this->rateLimiter !== null) {
            $this->rateLimiter->registerPolicy(
                'atpi',
                $rateLimit->int('maxAttempts', 300),
                $rateLimit->int('decaySeconds', 60),
                isPermanent: true,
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

    public function xmlRootElement(): string
    {
        return $this->xmlRootElement;
    }

    public function isStrictFormat(): bool
    {
        return $this->strictFormat;
    }

    /**
     * Resolves an explicit ATPI route/controller format override, falling back to the active group or global default format.
     * Strictly rejects `ResponseFormat::Html`.
     */
    public function resolveFormat(ResponseFormat|string|null $formatOverride = null): ResponseFormat
    {
        if ($formatOverride !== null) {
            $resolved = ResponseFormat::fromName($formatOverride);
            if ($resolved === ResponseFormat::Html) {
                throw new ResponseFormatViolationException(
                    $this->defaultFormat,
                    'html',
                    'HTML format cannot be assigned to an ATPI route; ATPI strictly blocks UI/HTML building.',
                );
            }
            if ($resolved !== ResponseFormat::Any) {
                return $resolved;
            }
        }

        return $this->currentGroupFormat ?? $this->defaultFormat;
    }

    /**
     * Dynamically overrides the active ATPI output format for the current request while keeping HTML/UI rendering forbidden.
     */
    public function overrideResponseFormat(
        Response $response,
        ResponseFormat|string $format,
        ?bool $strict = null,
    ): ResponseFormat {
        $resolved = $this->resolveFormat($format);
        $response->switchDataFormat($resolved, $strict ?? $this->strictFormat);

        return $resolved;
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
     * Determines whether early UI construction (`Dom`, `Shrink`, `Head`, `Scheme`, `WebAppManifest`)
     * can be skipped during `Atom::__construct()` for the incoming request.
     */
    public function shouldSkipUiOnBoot(Request $request): bool
    {
        if (!$this->enabled) {
            return false;
        }
        if ($this->shouldEnforceForRequest($request, false)) {
            return true;
        }
        if ($this->skipUiOnPrefix && $this->prefix !== '' && $request->isAtpiRequest($this->prefix)) {
            return true;
        }

        return false;
    }

    /**
     * Registers an ATPI `GET` endpoint (prefixed with `$this->prefix` + active group prefix).
     *
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function get(
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        return $this->registerRoute(['get'], $path, $handler, $format, $permission);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function post(
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        return $this->registerRoute(['post'], $path, $handler, $format, $permission);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function put(
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        return $this->registerRoute(['put'], $path, $handler, $format, $permission);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function patch(
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        return $this->registerRoute(['patch'], $path, $handler, $format, $permission);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function delete(
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        return $this->registerRoute(['delete'], $path, $handler, $format, $permission);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function head(
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        return $this->registerRoute(['head'], $path, $handler, $format, $permission);
    }

    /**
     * @param callable|array{0: class-string<Controller>|Controller, 1: string} $handler
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function any(
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        return $this->registerRoute(['get', 'post', 'put', 'patch', 'delete', 'head'], $path, $handler, $format, $permission);
    }

    /**
     * Registers a real-time Server-Sent Events (`EventSource` / LiveData) endpoint under the ATPI router.
     *
     * @param callable(Request, Response, LiveData): (iterable<mixed>|string) $producer
     * @param string|list<string> $permission Permissions needed to use it
     */
    public function sse(string $path, callable $producer, int|Duration|null $retry = null, string|array $permission = []): self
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
        }, $this->routeOptions($permission, RouteAccess::ofHandler($producer)));

        return $this;
    }

    /**
     * Groups multiple ATPI routes under a shared sub-prefix and optional format override.
     *
     * @param callable(self): void $registrar
     * @param string|list<string> $permission Permissions needed by every route of the group
     * @param bool $isPublic Its routes deliberately need no permission, so `route:review` does not ask about them
     */
    public function group(
        string $subPrefix,
        callable $registrar,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
        bool $isPublic = false,
    ): self {
        $previousPrefix = $this->currentGroupPrefix;
        $previousFormat = $this->currentGroupFormat;
        $previousPermissions = $this->currentGroupPermissions;
        $wasPublic = $this->isCurrentGroupPublic;

        $cleanSub = '/' . \trim($subPrefix, '/');
        $this->currentGroupPrefix = \rtrim($previousPrefix, '/') . ($cleanSub === '/' ? '' : $cleanSub);
        if ($format !== null) {
            $this->currentGroupFormat = $this->resolveFormat($format);
        }
        $this->currentGroupPermissions = [...$previousPermissions, ...(array) $permission];
        $this->isCurrentGroupPublic = $wasPublic || $isPublic;

        try {
            $registrar($this);
        } finally {
            $this->currentGroupPrefix = $previousPrefix;
            $this->currentGroupFormat = $previousFormat;
            $this->currentGroupPermissions = $previousPermissions;
            $this->isCurrentGroupPublic = $wasPublic;
        }

        return $this;
    }

    /**
     * Groups ATPI routes under a version segment (e.g. `/atpi/v1/...`) and optional format override.
     *
     * @param callable(self): void $registrar
     * @param string|list<string> $permission Permissions needed by every route of the group
     */
    public function versionGroup(
        ?string $version,
        callable $registrar,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
        bool $isPublic = false,
    ): self {
        $ver = $version !== null && \trim($version) !== '' ? \trim($version, '/') : $this->apiVersion;
        return $this->group('/' . $ver, $registrar, $format, $permission, $isPublic);
    }

    /**
     * Registers standard RESTful ATPI endpoints (`index`, `store`, `show`, `update`, `destroy`) for `$controllerClass`.
     *
     * @param class-string<Controller> $controllerClass
     * @param string|list<string> $permission Permissions needed by every endpoint; use `#[RequirePermission]` at methods
     *     to give each a different one
     */
    public function resource(
        string $resourcePath,
        string $controllerClass,
        string $idPattern = '[\\w-]+',
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        $base = '/' . \trim($resourcePath, '/');
        $itemPath = $base . '/{id:' . $idPattern . '}';

        if (\method_exists($controllerClass, 'index')) {
            $this->get($base, [$controllerClass, 'index'], $format, $permission);
        }
        if (\method_exists($controllerClass, 'store')) {
            $this->post($base, [$controllerClass, 'store'], $format, $permission);
        }
        if (\method_exists($controllerClass, 'show')) {
            $this->get($itemPath, [$controllerClass, 'show'], $format, $permission);
        }
        if (\method_exists($controllerClass, 'update')) {
            $this->put($itemPath, [$controllerClass, 'update'], $format, $permission);
            $this->patch($itemPath, [$controllerClass, 'update'], $format, $permission);
        }
        if (\method_exists($controllerClass, 'destroy')) {
            $this->delete($itemPath, [$controllerClass, 'destroy'], $format, $permission);
        }

        return $this;
    }

    /**
     * Prepares `$response` for ATPI execution (CORS, correlation `X-Request-ID`, format lock, rate limiting).
     * Returns an immediate preflight body string (`''` with `204`) if `$request` is an `OPTIONS` preflight, or `null` to continue.
     *
     * @param string $requestId Number of the request known to the kernel; used when the client sent none
     */
    public function prepareRequest(
        Request $request,
        Response $response,
        bool $enforceRateLimit = true,
        ResponseFormat|string|null $formatOverride = null,
        string $requestId = '',
    ): ?string {
        $this->applyCorsHeaders($response);

        $requestId = $this->resolveOrCreateRequestId($request, $response, $requestId);
        if ($this->includeRequestId && $requestId !== '') {
            $response->setHeader('X-Request-ID', $requestId);
        }

        if ($request->isOptions()) {
            return $response->noContent();
        }

        if ($enforceRateLimit && $this->rateLimitEnabled && $this->rateLimiter !== null) {
            $this->rateLimiter->enforceRequest($request, $response, 'atpi');
        }

        $targetFormat = $this->resolveFormat($formatOverride);
        if ($formatOverride === null && $request->wantsEventStream()) {
            $response->lockFormat(ResponseFormat::EventStream, $this->strictFormat);
        } else {
            $response->lockFormat($targetFormat, $this->strictFormat);
        }

        return null;
    }

    /**
     * Serializes an `AtpiEnvelope` onto `$response` in the active ATPI format (`Json`, `Xml`, `ProblemJson`, `NdJson`, `Text`).
     */
    public function sendEnvelope(
        Response $response,
        AtpiEnvelope $envelope,
        ?Request $request = null,
        ?float $durationMs = null,
        ResponseFormat|string|null $format = null,
    ): string {
        $enriched = $this->includeMeta
            ? $envelope->withMeta($this->buildMeta($request, $response, $durationMs))
            : $envelope;

        $targetFmt = $format !== null
            ? $this->resolveFormat($format)
            : ($response->getEnforcedFormat()->isDataFormat() ? $response->getEnforcedFormat() : $this->defaultFormat);

        if ($targetFmt === ResponseFormat::Xml) {
            $response->assertFormatAllowed(ResponseFormat::Xml, 'Atpi::sendEnvelope()');
            $response->statusCode($enriched->status);
            $response->setHeader('Content-Type', ResponseFormat::Xml->contentType());

            return $enriched->toXml($this->xmlRootElement);
        }

        if ($targetFmt === ResponseFormat::ProblemJson) {
            $response->assertFormatAllowed(ResponseFormat::ProblemJson, 'Atpi::sendEnvelope()');
            if (!$enriched->ok) {
                $extensions = ['code' => $enriched->code];
                if ($enriched->errors !== null) {
                    $extensions['errors'] = $enriched->errors;
                }
                if ($enriched->meta !== []) {
                    $extensions['meta'] = $enriched->meta;
                }

                return $response->problem(
                    status: $enriched->status,
                    title: $enriched->code,
                    detail: $enriched->message ?? '',
                    extensions: $extensions,
                );
            }

            $response->statusCode($enriched->status);
            $response->setHeader('Content-Type', ResponseFormat::Json->contentType());

            return $enriched->toJson();
        }

        if ($targetFmt === ResponseFormat::NdJson) {
            $response->assertFormatAllowed(ResponseFormat::NdJson, 'Atpi::sendEnvelope()');
            $response->statusCode($enriched->status);
            $response->setHeader('Content-Type', ResponseFormat::NdJson->contentType());

            return $enriched->toJson() . "\n";
        }

        if ($targetFmt === ResponseFormat::Text) {
            $response->assertFormatAllowed(ResponseFormat::Text, 'Atpi::sendEnvelope()');
            $response->statusCode($enriched->status);
            $response->setHeader('Content-Type', ResponseFormat::Text->contentType());

            if (!$enriched->ok) {
                return "ERROR {$enriched->status} [{$enriched->code}]: " . ($enriched->message ?? '');
            }

            if ($enriched->data === null || \is_scalar($enriched->data)) {
                return (string) ($enriched->data ?? ($enriched->message ?? 'OK'));
            }

            return \json_encode($enriched->data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        }

        $response->assertFormatAllowed(ResponseFormat::Json, 'Atpi::sendEnvelope()');
        $response->statusCode($enriched->status);
        $response->setHeader('Content-Type', ResponseFormat::Json->contentType());

        return $enriched->toJson();
    }

    /**
     * Normalizes any route/controller return value (`array`, `Model`, `AtpiEnvelope`, `JsonSerializable`, scalar, or `string`)
     * into a strict ATPI response string in the active format (`Json`, `Xml`, `NdJson`, `ProblemJson`, `Text`, `Binary`)!
     */
    public function normalizeReturnValue(
        mixed $value,
        Request $request,
        Response $response,
        ?float $durationMs = null,
        ResponseFormat|string|null $format = null,
    ): string {
        if ($response->hasStream()) {
            return \is_string($value) ? $value : '';
        }

        if ($response->getHttpStatus()?->isEmptyBody() === true) {
            return '';
        }

        // HEAD gets the status and headers of the answer, only without its content.
        $body = $this->renderValue($value, $request, $response, $durationMs, $format);

        return $request->isHead() ? '' : $body;
    }

    private function renderValue(
        mixed $value,
        Request $request,
        Response $response,
        ?float $durationMs,
        ResponseFormat|string|null $format,
    ): string {
        $activeFormat = $format !== null
            ? $this->resolveFormat($format)
            : ($response->getEnforcedFormat()->isDataFormat() ? $response->getEnforcedFormat() : $this->defaultFormat);

        if ($value instanceof AtpiEnvelope) {
            return $this->sendEnvelope($response, $value, $request, $durationMs, $activeFormat);
        }

        if (\is_string($value)) {
            $response->assertPayloadConformsToFormat($value);
            if (!$response->hasHeader('Content-Type')) {
                $response->setHeader('Content-Type', $activeFormat->contentType());
            }

            return $value;
        }

        $normalizedData = self::extractSerializableData($value);

        if ($activeFormat === ResponseFormat::NdJson && \is_array($normalizedData) && \array_is_list($normalizedData)) {
            return $response->ndjson($normalizedData, $response->getStatusCode());
        }

        if ($this->wrapAutoData && $activeFormat !== ResponseFormat::Binary) {
            $status = $response->getStatusCode();
            $isOk = $status >= 200 && $status < 400;
            $envelope = $isOk
                ? AtpiEnvelope::success($normalizedData, $status)
                : AtpiEnvelope::error(AtpiErrorCode::BadRequest, $response->getStatusReason(), $status, \is_array($normalizedData) ? Settings::of($normalizedData)->all() : null);

            return $this->sendEnvelope($response, $envelope, $request, $durationMs, $activeFormat);
        }

        return match ($activeFormat) {
            ResponseFormat::Xml => $response->xml($normalizedData, $response->getStatusCode(), $this->xmlRootElement),
            ResponseFormat::NdJson => $response->ndjson(
                \is_array($normalizedData) && \array_is_list($normalizedData) ? $normalizedData : [$normalizedData],
                $response->getStatusCode(),
            ),
            ResponseFormat::Text => $response->text(
                \is_scalar($normalizedData) || $normalizedData === null
                    ? (string) ($normalizedData ?? '')
                    : \json_encode($normalizedData, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                $response->getStatusCode(),
            ),
            default => $response->json($normalizedData, $response->getStatusCode()),
        };
    }

    /**
     * Renders any `Throwable` strictly as a redacted structured `AtpiEnvelope` in the active ATPI format (never HTML!).
     */
    public function renderThrowable(
        Throwable $throwable,
        Request $request,
        Response $response,
        bool $debug = false,
        ?float $durationMs = null,
        ResponseFormat|string|null $format = null,
    ): string {
        $this->applyCorsHeaders($response);

        $currentEnforced = $response->getEnforcedFormat();
        $targetFmt = $format !== null
            ? $this->resolveFormat($format)
            : (
                $currentEnforced->isDataFormat()
                && $currentEnforced !== ResponseFormat::EventStream
                && $currentEnforced !== ResponseFormat::Binary
                    ? $currentEnforced
                    : $this->defaultFormat
            );

        if ($currentEnforced !== ResponseFormat::Any && !$currentEnforced->isCompatibleWith($targetFmt)) {
            $response->unlockFormat();
            $response->removeHeader('Content-Type');
            $response->lockFormat($targetFmt, $this->strictFormat);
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

        return $this->sendEnvelope($response, $envelope, $request, $durationMs, $targetFmt);
    }

    /**
     * Takes the secret for signatures from this function every time, so it may change while the process works.
     *
     * @param Closure(): list<string> $secrets The current secret, then others that are still accepted
     */
    public function useSecrets(Closure $secrets): void
    {
        $this->secrets = $secrets;
    }

    /**
     * Signs a request to another Atom application: its time, method, address with the query string, body and a random
     * identifier, thanks to which the same request is accepted only once.
     *
     * @param string $path Path with the query string, exactly as it will be sent (`/atpi/v1/orders?status=new`)
     * @return array<string, string> Headers to add to the request
     */
    public function signPayload(
        string $method,
        string $path,
        string $rawBody = '',
        ?int $timestamp = null,
        #[SensitiveParameter]
        ?string $secretOverride = null,
    ): array {
        $secret = $secretOverride ?? ($this->secrets)()[0] ?? '';
        if ($secret === '') {
            throw new AtpiException(AtpiErrorCode::InternalError, 'ATPI HMAC secret is not configured.');
        }

        $ts = $timestamp ?? \time();
        $nonce = \bin2hex(\random_bytes(16));

        return [
            $this->timestampHeader => (string) $ts,
            $this->signatureHeader => 'v2.' . $nonce . '.' . self::signatureV2($ts, $nonce, $method, $path, $rawBody, $secret),
        ];
    }

    private static function signatureV2(
        int $timestamp,
        string $nonce,
        string $method,
        string $target,
        string $rawBody,
        #[SensitiveParameter]
        string $secret,
    ): string {
        $canonical = \implode("\n", ['ATPI2', $timestamp, $nonce, \strtoupper(\trim($method)), $target, \hash('sha256', $rawBody)]);

        return \hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * Verifies a request signed with `signPayload()`. A request sent for the second time is refused, but the same
     * `Request` object may be verified again.
     */
    public function verifySignedRequest(
        Request $request,
        #[SensitiveParameter]
        ?string $secretOverride = null,
        ?int $nowEpoch = null,
    ): bool {
        $secrets = $secretOverride !== null ? \array_filter([$secretOverride]) : ($this->secrets)();
        if ($secrets === []) {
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

        $providedSig = \trim($providedSig);
        if (\preg_match('/^v2\.([0-9a-f]{32})\.[0-9a-f]{64}$/D', $providedSig, $match) === 1) {
            $query = $request->getQueryString();
            $target = $request->getUrl() . ($query !== '' ? '?' . $query : '');
            $expected = static fn(#[SensitiveParameter] string $secret): string => 'v2.' . $match[1] . '.'
                . self::signatureV2($ts, $match[1], $request->getMethod(), $target, $request->getRawBody(), $secret);
        } elseif ($this->acceptLegacySignature) {
            $canonical = $ts . '.' . \strtoupper($request->getMethod()) . '.' . $request->getUrl() . '.' . $request->getRawBody();
            $expected = static fn(#[SensitiveParameter] string $secret): string => \hash_hmac('sha256', $canonical, $secret);
        } else {
            return false;
        }

        if (!\array_any($secrets, static fn(#[SensitiveParameter] string $secret): bool => \hash_equals($expected($secret), $providedSig))) {
            return false;
        }

        $this->verifiedRequests ??= new WeakMap();
        if (!isset($this->verifiedRequests[$request])) {
            $this->replayGuard ??= ReplayGuard::shared('atpi-replay');
            if (!$this->replayGuard->accept($providedSig, $this->maxSignatureSkewSeconds)) {
                return false;
            }
            $this->verifiedRequests[$request] = true;
        }

        return true;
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

    /**
     * Origin that may call the endpoints from a browser (`*` for any), or an empty text when no other site may do it.
     */
    public function corsOrigin(): string
    {
        return $this->corsEnabled ? $this->corsAllowOrigin : '';
    }

    public function corsAllowsCredentials(): bool
    {
        return $this->corsEnabled && $this->corsAllowCredentials && !\in_array($this->corsAllowOrigin, ['', '*'], true);
    }

    public function applyCorsHeaders(Response $response): void
    {
        if ($this->corsOrigin() === '') {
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
     * @param string|list<string> $permission Permissions needed to use it
     */
    private function registerRoute(
        array $methods,
        string $path,
        callable|array $handler,
        ResponseFormat|string|null $format = null,
        string|array $permission = [],
    ): self {
        $options = $this->routeOptions($permission);
        $fullUrl = $this->buildRoutePath($path);
        $explicitOverride = ($format !== null || $this->currentGroupFormat !== null)
            ? $this->resolveFormat($format)
            : null;

        foreach ($methods as $method) {
            $m = \strtolower($method);
            match ($m) {
                'get' => $this->router->get($fullUrl, $handler, $options, atpi: true, format: $explicitOverride),
                'post' => $this->router->post($fullUrl, $handler, $options, atpi: true, format: $explicitOverride),
                'put' => $this->router->put($fullUrl, $handler, $options, atpi: true, format: $explicitOverride),
                'patch' => $this->router->patch($fullUrl, $handler, $options, atpi: true, format: $explicitOverride),
                'delete' => $this->router->delete($fullUrl, $handler, $options, atpi: true, format: $explicitOverride),
                'head' => $this->router->head($fullUrl, $handler, $options, atpi: true, format: $explicitOverride),
                default => null,
            };
        }

        return $this;
    }

    /**
     * @param string|list<string> $permission
     * @return array{permission: list<string>, confirmPassword: bool, public: bool}
     */
    private function routeOptions(string|array $permission, RouteAccess $fromCode = new RouteAccess()): array
    {
        $permissions = [...$this->currentGroupPermissions, ...(array) $permission, ...$fromCode->permissions];

        return [
            'permission' => $permissions,
            'confirmPassword' => $fromCode->needsPassword,
            'public' => ($this->isCurrentGroupPublic || $fromCode->isPublic) && $permissions === [] && !$fromCode->needsPassword,
        ];
    }

    private function buildRoutePath(string $path): string
    {
        $cleanPath = '/' . \trim($path, '/');
        $combined = $this->prefix . $this->currentGroupPrefix . ($cleanPath === '/' ? '' : $cleanPath);

        return $combined === '' ? '/' : $combined;
    }

    private function resolveOrCreateRequestId(Request $request, Response $response, string $known = ''): string
    {
        $existingHeader = $response->getHeader('X-Request-ID');
        if ($existingHeader !== null && $existingHeader !== '') {
            return $existingHeader;
        }

        $incoming = $request->getCorrelationId('X-Correlation-ID') ?? $request->getCorrelationId('X-Request-ID');
        if ($incoming !== null) {
            return $incoming;
        }

        if ($known !== '') {
            return $known;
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

        if ($e instanceof PasswordRequiredException) {
            return [AtpiErrorCode::PasswordRequired, HttpStatus::Forbidden, $e->getMessage(), null];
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
            HttpStatus::NotAcceptable => AtpiErrorCode::NotAcceptable,
            HttpStatus::Conflict => AtpiErrorCode::Conflict,
            HttpStatus::PayloadTooLarge => AtpiErrorCode::PayloadTooLarge,
            HttpStatus::UnsupportedMediaType => AtpiErrorCode::UnsupportedMediaType,
            HttpStatus::UnprocessableEntity => AtpiErrorCode::ValidationFailed,
            HttpStatus::TooManyRequests => AtpiErrorCode::RateLimited,
            HttpStatus::BadGateway => AtpiErrorCode::BadGateway,
            HttpStatus::ServiceUnavailable => AtpiErrorCode::ServiceUnavailable,
            HttpStatus::GatewayTimeout => AtpiErrorCode::GatewayTimeout,
            default => $httpStatus->isClientError() ? AtpiErrorCode::BadRequest : AtpiErrorCode::InternalError,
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
