<?php

declare(strict_types=1);

namespace Atom\HttpFoundation;

use Atom\Atom;
use Atom\Config\Settings;
use Atom\Exception\UnsafeRedirectException;
use Atom\HttpFoundation\Exception\ResponseFormatViolationException;
use Atom\Security\RedirectGuard;
use Closure;
use Generator;
use JsonSerializable;
use SimpleXMLElement;
use Stringable;
use Time\Duration;

/**
 * HTTP response abstraction with CRLF header injection protection, strict format locking
 * (`Json`, `EventStream`, `Html`), RFC 9457 Problem Details, ETag/CORS/Cache-Control/RateLimit builders,
 * `O(1)` streaming generators for LiveData SSE, and OpenSwoole/Swoole/CLI compatibility.
 */
class Response
{
    public const int HTTP_OK = 200;
    public const int HTTP_CREATED = 201;
    public const int HTTP_ACCEPTED = 202;
    public const int HTTP_NO_CONTENT = 204;
    public const int HTTP_MOVED_PERMANENTLY = 301;
    public const int HTTP_FOUND = 302;
    public const int HTTP_NOT_MODIFIED = 304;
    public const int HTTP_BAD_REQUEST = 400;
    public const int HTTP_UNAUTHORIZED = 401;
    public const int HTTP_FORBIDDEN = 403;
    public const int HTTP_NOT_FOUND = 404;
    public const int HTTP_METHOD_NOT_ALLOWED = 405;
    public const int HTTP_NOT_ACCEPTABLE = 406;
    public const int HTTP_CONFLICT = 409;
    public const int HTTP_PAYLOAD_TOO_LARGE = 413;
    public const int HTTP_UNSUPPORTED_MEDIA_TYPE = 415;
    public const int HTTP_UNPROCESSABLE_ENTITY = 422;
    public const int HTTP_TOO_MANY_REQUESTS = 429;
    public const int HTTP_INTERNAL_SERVER_ERROR = 500;
    public const int HTTP_SERVICE_UNAVAILABLE = 503;

    private int $status = 200;
    private string $statusReason = 'Default 200 OK';
    private ?string $statusOriginFile = null;
    private ?int $statusOriginLine = null;
    private bool $emitNativeHeaders;

    private ResponseFormat $enforcedFormat = ResponseFormat::Any;
    private bool $strictFormat = false;
    private bool $atpiManaged = false;

    /** @var (Closure(): iterable<int, string|Stringable>)|null */
    private ?Closure $streamFactory = null;

    /** @var array<string, string> */
    private array $headers = [];

    /**
     * @var list<array{
     *     name: string,
     *     value: string,
     *     expires: int,
     *     path: string,
     *     domain: string,
     *     secure: bool,
     *     httpOnly: bool,
     *     sameSite: string
     * }>
     */
    private array $cookies = [];

    public function __construct(bool $emitNativeHeaders = true)
    {
        $this->emitNativeHeaders = $emitNativeHeaders;
    }

    /**
     * Creates an isolated response instance that buffers status, headers, cookies, and streams in memory
     * without invoking SAPI `header()` or `http_response_code()` (required for OpenSwoole / Swoole workers).
     */
    public static function createIsolated(): self
    {
        return new self(emitNativeHeaders: false);
    }

    public function emitsNativeHeaders(): bool
    {
        return $this->emitNativeHeaders;
    }

    /**
     * Locks this response to a specific `ResponseFormat` (e.g. `ResponseFormat::Json` for ATPI or `EventStream` for LiveData).
     * When `$strict` is `true`, any attempt to render HTML views, set an incompatible `Content-Type`,
     * or return non-conforming markup throws `ResponseFormatViolationException`!
     */
    public function lockFormat(ResponseFormat|string $format, bool $strict = true): self
    {
        $resolved = ResponseFormat::fromName($format);
        $this->enforcedFormat = $resolved;
        $this->strictFormat = $strict && $resolved !== ResponseFormat::Any;

        if ($resolved !== ResponseFormat::Any && !$this->hasHeader('Content-Type')) {
            $this->setHeaderInternal('Content-Type', $resolved->contentType());
        }

        return $this;
    }

    public function unlockFormat(): self
    {
        $this->enforcedFormat = ResponseFormat::Any;
        $this->strictFormat = false;
        return $this;
    }

    public function getEnforcedFormat(): ResponseFormat
    {
        return $this->enforcedFormat;
    }

    public function isStrictFormat(): bool
    {
        return $this->strictFormat && $this->enforcedFormat !== ResponseFormat::Any;
    }

    public function markAtpiManaged(bool $managed = true): self
    {
        $this->atpiManaged = $managed;
        return $this;
    }

    public function isAtpiManaged(): bool
    {
        return $this->atpiManaged;
    }

    /**
     * Switches an active strict data format lock to another non-HTML data format (used by per-endpoint ATPI overrides).
     */
    public function switchDataFormat(ResponseFormat|string $format, bool $strict = true): self
    {
        $resolved = ResponseFormat::fromName($format);
        if (!$resolved->isDataFormat()) {
            throw new ResponseFormatViolationException(
                $this->enforcedFormat !== ResponseFormat::Any ? $this->enforcedFormat : ResponseFormat::Json,
                $resolved->value,
                'Cannot switch an ATPI data response to HTML/UI mode.',
            );
        }

        $this->enforcedFormat = $resolved;
        $this->strictFormat = $strict;
        $this->setHeaderInternal('Content-Type', $resolved->contentType());

        return $this;
    }

    /**
     * Verifies that `$attempted` format is allowed under the active format lock; throws `ResponseFormatViolationException` otherwise.
     */
    public function assertFormatAllowed(ResponseFormat $attempted, string $context = ''): void
    {
        if (!$this->isStrictFormat()) {
            return;
        }

        if (!$this->enforcedFormat->isCompatibleWith($attempted)) {
            $desc = $context !== '' ? "{$attempted->value} ({$context})" : $attempted->value;
            throw new ResponseFormatViolationException($this->enforcedFormat, $desc);
        }
    }

    /**
     * Validates a final string payload against the enforced format right before leaving the kernel.
     */
    public function assertPayloadConformsToFormat(string $payload): void
    {
        if (!$this->isStrictFormat() || $payload === '' || $this->hasStream()) {
            return;
        }

        $trimmedLeft = \ltrim($payload);

        if ($this->enforcedFormat->isDataFormat()) {
            if (\stripos($trimmedLeft, '<!doctype html') === 0 || \stripos($trimmedLeft, '<html') === 0) {
                throw new ResponseFormatViolationException(
                    $this->enforcedFormat,
                    'HTML document markup',
                    "HTML rendering is strictly forbidden when '{$this->enforcedFormat->value}' / ATPI response format is active.",
                );
            }
        }

        if ($this->enforcedFormat === ResponseFormat::Json || $this->enforcedFormat === ResponseFormat::ProblemJson) {
            $activeMime = \strtolower((string) ($this->getHeader('Content-Type') ?? 'application/json'));
            $isNdJson = \str_contains($activeMime, 'application/x-ndjson');
            if ($isNdJson) {
                $this->assertValidNdJsonPayload($payload);
                return;
            }

            if (!\json_validate($payload)) {
                throw new ResponseFormatViolationException(
                    $this->enforcedFormat,
                    'non-JSON string payload',
                    'Strict JSON / ATPI format requires a valid JSON payload; received raw non-JSON text/HTML.',
                );
            }
            return;
        }

        if ($this->enforcedFormat === ResponseFormat::NdJson) {
            $this->assertValidNdJsonPayload($payload);
            return;
        }

        if ($this->enforcedFormat === ResponseFormat::Xml) {
            if (!self::isValidXmlDocument($payload)) {
                throw new ResponseFormatViolationException(
                    $this->enforcedFormat,
                    'non-XML string payload',
                    'Strict XML / ATPI format requires a well-formed XML payload; received invalid or non-XML text.',
                );
            }
        }
    }

    public function statusCode(int|HttpStatus $code, string $reason = ''): void
    {
        $numericCode = $code instanceof HttpStatus ? $code->value : $code;
        $this->status = $numericCode;

        if ($reason !== '') {
            $this->statusReason = $reason;
        } elseif ($code instanceof HttpStatus && $numericCode !== 200) {
            $this->statusReason = $code->reasonPhrase();
        } elseif ($numericCode !== 200) {
            $enumCase = HttpStatus::tryFrom($numericCode);
            $this->statusReason = $enumCase !== null ? $enumCase->reasonPhrase() : "Explicit statusCode({$numericCode})";
        }

        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        if ($probe !== null) {
            $trace = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2);
            $caller = $trace[0] ?? [];
            $callerFnFrame = $trace[1] ?? [];
            $this->statusOriginFile = isset($caller['file']) ? (string) $caller['file'] : null;
            $this->statusOriginLine = isset($caller['line']) ? (int) $caller['line'] : null;
            $fnName = isset($callerFnFrame['function'])
                ? ((isset($callerFnFrame['class']) ? $callerFnFrame['class'] . '::' : '') . $callerFnFrame['function'])
                : null;
            $probe->onResponseStatusChanged($numericCode, $this->statusReason, $this->statusOriginFile, $this->statusOriginLine, $fnName);
        }

        if ($this->emitNativeHeaders && $numericCode >= 100 && $numericCode <= 599 && !\headers_sent()) {
            if (HttpStatus::tryFrom($numericCode) !== null) {
                \http_response_code($numericCode);
            } else {
                // Apache answers 500 to a code it does not know, unless it gets the whole line with a description.
                $protocol = Settings::of($_SERVER)->string('SERVER_PROTOCOL', 'HTTP/1.1');
                \header("{$protocol} {$numericCode} Status {$numericCode}", true, $numericCode);
            }
        }
    }

    /**
     * Fluent alias for `statusCode()` accepting `int` or `HttpStatus`.
     */
    public function withStatus(int|HttpStatus $code, string $reason = ''): self
    {
        $this->statusCode($code, $reason);
        return $this;
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getHttpStatus(): ?HttpStatus
    {
        return HttpStatus::tryFrom($this->status);
    }

    public function getStatusReason(): string
    {
        return $this->statusReason;
    }

    public function getStatusOriginFile(): ?string
    {
        return $this->statusOriginFile;
    }

    public function getStatusOriginLine(): ?int
    {
        return $this->statusOriginLine;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        $target = \strtolower(\trim($name));
        foreach ($this->headers as $k => $_) {
            if (\strtolower($k) === $target) {
                return true;
            }
        }

        return false;
    }

    public function getHeader(string $name, ?string $default = null): ?string
    {
        $target = \strtolower(\trim($name));
        foreach ($this->headers as $k => $v) {
            if (\strtolower($k) === $target) {
                return $v;
            }
        }

        return $default;
    }

    public function removeHeader(string $name): self
    {
        $target = \strtolower(\trim($name));
        foreach (\array_keys($this->headers) as $k) {
            if (\strtolower($k) === $target) {
                unset($this->headers[$k]);
            }
        }

        return $this;
    }

    public function setHeader(string $name, string $value): void
    {
        $safeName = \str_replace(["\r", "\n", "\0"], '', $name);
        $safeValue = \str_replace(["\r", "\n", "\0"], '', $value);

        if ($this->isStrictFormat() && \strtolower(\trim($safeName)) === 'content-type') {
            if (!$this->enforcedFormat->matchesMime($safeValue)) {
                throw new ResponseFormatViolationException(
                    $this->enforcedFormat,
                    "Content-Type: {$safeValue}",
                );
            }
        }

        $this->setHeaderInternal($safeName, $safeValue);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->setHeader($name, $value);
        return $this;
    }

    /**
     * Encodes `$data` as UTF-8 JSON, sets `Content-Type: application/json; charset=utf-8` and HTTP status,
     * and returns the serialized JSON string.
     */
    public function json(
        mixed $data,
        int|HttpStatus $status = HttpStatus::Ok,
        int $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
    ): string {
        $this->assertFormatAllowed(ResponseFormat::Json, 'Response::json()');
        $this->statusCode($status);
        $this->setHeader('Content-Type', ResponseFormat::Json->contentType());

        return \json_encode($data, $flags | \JSON_THROW_ON_ERROR);
    }

    /**
     * Emits a `201 Created` JSON response with an optional `Location` header.
     */
    public function created(mixed $data = null, ?string $location = null): string
    {
        if ($location !== null && $location !== '') {
            $safeLoc = \str_replace(["\r", "\n", "\0"], '', $location);
            $this->setHeader('Location', $safeLoc);
        }

        if ($data === null) {
            $this->statusCode(HttpStatus::Created);
            return '';
        }

        return $this->json($data, HttpStatus::Created);
    }

    /**
     * Emits a `202 Accepted` response (for queued async / background processing).
     */
    public function accepted(mixed $data = null): string
    {
        if ($data === null) {
            $this->statusCode(HttpStatus::Accepted);
            return '';
        }

        return $this->json($data, HttpStatus::Accepted);
    }

    /**
     * Emits a `204 No Content` empty response.
     */
    public function noContent(): string
    {
        $this->statusCode(HttpStatus::NoContent);
        return '';
    }

    /**
     * Emits an RFC 9457 `application/problem+json` structured error response.
     *
     * @param array<string, mixed> $extensions
     */
    public function problem(
        int|HttpStatus $status,
        string $title,
        string $detail = '',
        string $type = 'about:blank',
        array $extensions = [],
    ): string {
        $this->assertFormatAllowed(ResponseFormat::ProblemJson, 'Response::problem()');
        $code = $status instanceof HttpStatus ? $status->value : $status;
        $this->statusCode($code, $title);
        $this->setHeader('Content-Type', ResponseFormat::ProblemJson->contentType());

        $payload = [
            'type' => $type,
            'title' => $title,
            'status' => $code,
            ...($detail !== '' ? ['detail' => $detail] : []),
            ...$extensions,
        ];

        return \json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * Encodes an iterable of records as Newline-Delimited JSON (`application/x-ndjson`).
     *
     * @param iterable<mixed> $records
     */
    public function ndjson(iterable $records, int|HttpStatus $status = HttpStatus::Ok): string
    {
        $this->assertFormatAllowed(ResponseFormat::NdJson, 'Response::ndjson()');
        $this->statusCode($status);
        $this->setHeader('Content-Type', ResponseFormat::NdJson->contentType());

        $lines = [];
        foreach ($records as $record) {
            $lines[] = \json_encode($record, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        }

        return $lines === [] ? '' : (\implode("\n", $lines) . "\n");
    }

    /**
     * Emits an HTML response (`text/html; charset=utf-8`), throwing `ResponseFormatViolationException`
     * if strict `Json` (ATPI) or `EventStream` (LiveData) format is enforced!
     */
    public function html(string $markup, int|HttpStatus $status = HttpStatus::Ok): string
    {
        $this->assertFormatAllowed(ResponseFormat::Html, 'Response::html()');
        $this->statusCode($status);
        $this->setHeader('Content-Type', ResponseFormat::Html->contentType());

        return $markup;
    }

    /**
     * Emits a UTF-8 XML response (`application/xml; charset=utf-8`) from structured data or a raw `<?xml ...` document.
     */
    public function xml(
        mixed $data,
        int|HttpStatus $status = HttpStatus::Ok,
        string $rootElement = 'response',
    ): string {
        $this->assertFormatAllowed(ResponseFormat::Xml, 'Response::xml()');
        $this->statusCode($status);
        $this->setHeader('Content-Type', ResponseFormat::Xml->contentType());

        if (\is_string($data) && \str_starts_with(\ltrim($data), '<?xml')) {
            if (!self::isValidXmlDocument($data)) {
                throw new ResponseFormatViolationException(
                    ResponseFormat::Xml,
                    'malformed XML string',
                    'Response::xml() received malformed XML markup.',
                );
            }

            return $data;
        }

        return self::encodeXml($data, $rootElement);
    }

    /**
     * Deterministically encodes arrays, DTOs, `JsonSerializable` instances, and scalars into UTF-8 XML 1.0.
     */
    public static function encodeXml(mixed $data, string $rootElement = 'response'): string
    {
        $safeRoot = self::sanitizeXmlTagName($rootElement, 'response');
        return '<?xml version="1.0" encoding="UTF-8"?>' . self::renderXmlElement($safeRoot, $data);
    }

    /**
     * Emits a plain-text response (`text/plain; charset=utf-8`).
     */
    public function text(string $content, int|HttpStatus $status = HttpStatus::Ok): string
    {
        $this->assertFormatAllowed(ResponseFormat::Text, 'Response::text()');
        $this->statusCode($status);
        $this->setHeader('Content-Type', ResponseFormat::Text->contentType());

        return $content;
    }

    /**
     * Attaches an `O(1)` memory chunk generator (used by LiveData Server-Sent Events `EventSource` streams).
     *
     * @param (callable(): iterable<int, string|Stringable>)|Generator<int, string|Stringable> $producer
     */
    public function withStream(callable|Generator $producer, ResponseFormat $format = ResponseFormat::EventStream): self
    {
        $this->assertFormatAllowed($format, 'Response::withStream()');
        if ($format === ResponseFormat::EventStream) {
            $this->prepareEventStreamHeaders();
        } else {
            $this->setHeader('Content-Type', $format->contentType());
        }

        if ($producer instanceof Generator) {
            $this->streamFactory = static fn(): Generator => $producer;
        } else {
            $this->streamFactory = Closure::fromCallable($producer);
        }

        return $this;
    }

    public function hasStream(): bool
    {
        return $this->streamFactory !== null;
    }

    /**
     * Consumes and clears the attached stream generator so closures/resources are never retained in RAM after request end.
     *
     * @return iterable<int, string|Stringable>|null
     */
    public function consumeStream(): ?iterable
    {
        if ($this->streamFactory === null) {
            return null;
        }

        $factory = $this->streamFactory;
        $this->streamFactory = null;

        return $factory();
    }

    /**
     * Applies standard Server-Sent Events (`EventSource`) HTTP headers including Nginx `X-Accel-Buffering: no`.
     */
    public function prepareEventStreamHeaders(): self
    {
        $this->assertFormatAllowed(ResponseFormat::EventStream, 'Response::prepareEventStreamHeaders()');
        $this->setHeader('Content-Type', ResponseFormat::EventStream->contentType());
        $this->setHeader('Cache-Control', 'no-cache, no-store, no-transform, must-revalidate');
        $this->setHeader('Connection', 'keep-alive');
        $this->setHeader('X-Accel-Buffering', 'no');

        return $this;
    }

    /**
     * Configures CORS headers for ATPI and LiveData `EventSource` cross-origin clients.
     *
     * @param list<string> $methods
     * @param list<string> $headers
     */
    public function withCors(
        string $allowOrigin = '*',
        array $methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        array $headers = ['Content-Type', 'Authorization', 'X-API-Key', 'X-Correlation-ID', 'Idempotency-Key', 'Last-Event-ID'],
        int $maxAgeSeconds = 86400,
        bool $allowCredentials = false,
    ): self {
        $this->setHeader('Access-Control-Allow-Origin', $allowOrigin);
        $this->setHeader('Access-Control-Allow-Methods', \implode(', ', $methods));
        $this->setHeader('Access-Control-Allow-Headers', \implode(', ', $headers));
        $this->setHeader('Access-Control-Max-Age', (string) \max(0, $maxAgeSeconds));

        if ($allowCredentials && $allowOrigin !== '*') {
            $this->setHeader('Access-Control-Allow-Credentials', 'true');
            $this->setHeader('Vary', 'Origin');
        }

        return $this;
    }

    public function withNoCache(): self
    {
        $this->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $this->setHeader('Pragma', 'no-cache');
        return $this;
    }

    public function withCache(int|Duration $maxAge, bool $public = true, bool $immutable = false): self
    {
        $seconds = $maxAge instanceof Duration ? \max(0, (int) $maxAge->seconds) : \max(0, $maxAge);
        $directives = [
            $public ? 'public' : 'private',
            'max-age=' . $seconds,
        ];
        if ($immutable) {
            $directives[] = 'immutable';
        }

        $this->setHeader('Cache-Control', \implode(', ', $directives));
        return $this;
    }

    public function withETag(string $etag, bool $weak = false): self
    {
        $clean = \trim($etag, " \t\n\r\0\x0B\"");
        $formatted = ($weak ? 'W/' : '') . '"' . $clean . '"';
        $this->setHeader('ETag', $formatted);
        return $this;
    }

    /**
     * Checks `If-None-Match` against the response `ETag`; if matched, sets `304 Not Modified` and returns `true`.
     */
    public function isNotModified(Request $request): bool
    {
        $etag = $this->getHeader('ETag');
        $ifNoneMatch = $request->getHeader('If-None-Match');
        if ($etag === null || $ifNoneMatch === null) {
            return false;
        }

        $candidates = \array_map(\trim(...), \explode(',', $ifNoneMatch));
        if (\in_array('*', $candidates, true) || \in_array($etag, $candidates, true)) {
            $this->statusCode(HttpStatus::NotModified);
            return true;
        }

        return false;
    }

    /**
     * Attaches standard `X-RateLimit-*` and optional `Retry-After` HTTP headers.
     */
    public function withRateLimitHeaders(
        int $limit,
        int $remaining,
        int $resetAtEpoch,
        ?int $retryAfterSeconds = null,
    ): self {
        $this->setHeader('X-RateLimit-Limit', (string) \max(0, $limit));
        $this->setHeader('X-RateLimit-Remaining', (string) \max(0, $remaining));
        $this->setHeader('X-RateLimit-Reset', (string) \max(0, $resetAtEpoch));

        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            $this->setHeader('Retry-After', (string) $retryAfterSeconds);
        }

        return $this;
    }

    public function setCookie(
        string $name,
        string $value = '',
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = true,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
    ): void {
        $safeName = \str_replace(["\r", "\n", "\0", '=', ';'], '', $name);
        $safeValue = \str_replace(["\r", "\n", "\0"], '', $value);

        $this->cookies[] = [
            'name' => $safeName,
            'value' => $safeValue,
            'expires' => $expires,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httpOnly' => $httpOnly,
            'sameSite' => $sameSite,
        ];

        if ($this->emitNativeHeaders && !\headers_sent()) {
            $policy = match (\strtolower($sameSite)) {
                '' => [],
                'none' => ['samesite' => 'None'],
                'strict' => ['samesite' => 'Strict'],
                default => ['samesite' => 'Lax'],
            };
            \setcookie($safeName, $safeValue, [
                'expires' => $expires,
                'path' => $path,
                'domain' => $domain,
                'secure' => $secure,
                'httponly' => $httpOnly,
                ...$policy,
            ]);
        }
    }

    /**
     * @return list<array{
     *     name: string,
     *     value: string,
     *     expires: int,
     *     path: string,
     *     domain: string,
     *     secure: bool,
     *     httpOnly: bool,
     *     sameSite: string
     * }>
     */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    /**
     * Sends the visitor to another page of this application: a path, an address under `APP_URL` or on a host from `APP_REDIRECT_HOSTS`.
     *
     * @throws UnsafeRedirectException When the address leads elsewhere, for example `//evil.example` given in a link
     */
    public function redirect(string $url, int|HttpStatus $statusCode = 302): void
    {
        $this->sendRedirect(RedirectGuard::forApplication()->check($url), $statusCode);
    }

    /**
     * Sends the visitor to another site, such as a payment or a sign-in page. Never give it an address that came with the request.
     *
     * @throws UnsafeRedirectException When it is not a full HTTP address
     */
    public function redirectExternal(string $url, int|HttpStatus $statusCode = 302): void
    {
        $this->sendRedirect(RedirectGuard::checkExternal($url), $statusCode);
    }

    private function sendRedirect(string $safeUrl, int|HttpStatus $statusCode): void
    {
        if ($this->isStrictFormat() && $this->enforcedFormat->isDataFormat()) {
            throw new ResponseFormatViolationException(
                $this->enforcedFormat,
                "HTTP Redirect -> {$safeUrl}",
                "Browser HTML redirect is disallowed while strict '{$this->enforcedFormat->value}' mode is active.",
            );
        }

        $numericCode = $statusCode instanceof HttpStatus ? $statusCode->value : $statusCode;
        $this->status = $numericCode;
        $this->statusReason = "Redirect ({$numericCode}) -> {$safeUrl}";
        $this->headers['Location'] = $safeUrl;

        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        if ($probe !== null) {
            // The first frame is the call from redirect() or redirectExternal().
            $trace = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 3);
            $caller = $trace[1] ?? [];
            $callerFnFrame = $trace[2] ?? [];
            $this->statusOriginFile = isset($caller['file']) ? (string) $caller['file'] : null;
            $this->statusOriginLine = isset($caller['line']) ? (int) $caller['line'] : null;
            $fnName = isset($callerFnFrame['function'])
                ? ((isset($callerFnFrame['class']) ? $callerFnFrame['class'] . '::' : '') . $callerFnFrame['function'])
                : null;
            $probe->onResponseStatusChanged($numericCode, $this->statusReason, $this->statusOriginFile, $this->statusOriginLine, $fnName);
        }

        if ($this->emitNativeHeaders && !\headers_sent()) {
            \header("Location: {$safeUrl}", true, $numericCode);
        }
    }

    public function exitWithMessage(string $message = ''): never
    {
        $this->statusCode(403);
        echo $message;
        $this->terminate();
    }

    public function exitWithErrorMessage(string $message = ''): never
    {
        $this->statusCode(500);
        echo $message;
        $this->terminate();
    }

    public function exitWithStatusCode(int $code, ?string $message = null): never
    {
        $this->statusCode($code);

        if ($message !== null) {
            echo $message;
        }

        $this->terminate();
    }

    protected function terminate(): never
    {
        exit;
    }

    private function setHeaderInternal(string $safeName, string $safeValue): void
    {
        $targetLow = \strtolower(\trim($safeName));
        foreach (\array_keys($this->headers) as $existingKey) {
            if (\strtolower($existingKey) === $targetLow && $existingKey !== $safeName) {
                unset($this->headers[$existingKey]);
            }
        }

        $this->headers[$safeName] = $safeValue;

        if ($this->emitNativeHeaders && !\headers_sent()) {
            \header("{$safeName}: {$safeValue}");
        }
    }

    private function assertValidNdJsonPayload(string $payload): void
    {
        foreach (\explode("\n", $payload) as $line) {
            $trimmed = \trim($line);
            if ($trimmed !== '' && !\json_validate($trimmed)) {
                throw new ResponseFormatViolationException(
                    $this->enforcedFormat,
                    'invalid NDJSON line',
                    'Strict NDJSON format requires every non-empty line to be valid JSON.',
                );
            }
        }
    }

    private static function isValidXmlDocument(string $payload): bool
    {
        $trimmed = \ltrim($payload);
        if ($trimmed === '' || $trimmed[0] !== '<') {
            return false;
        }
        if (\stripos($trimmed, '<!doctype html') === 0 || \stripos($trimmed, '<html') === 0) {
            return false;
        }

        $previous = \libxml_use_internal_errors(true);
        try {
            $parsed = \simplexml_load_string(
                $payload,
                SimpleXMLElement::class,
                \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING,
            );
            return $parsed instanceof SimpleXMLElement;
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($previous);
        }
    }

    private static function sanitizeXmlTagName(string $rawName, string $fallback = 'item'): string
    {
        $clean = \preg_replace('/[^a-zA-Z0-9_.\-]/', '_', \trim($rawName)) ?? '';
        if ($clean === '') {
            return $fallback;
        }

        if (\preg_match('/^(?:[^a-zA-Z_]|xml)/i', $clean) === 1) {
            return '_' . $clean;
        }

        return $clean;
    }

    private static function renderXmlElement(string $tag, mixed $value): string
    {
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        } elseif (\is_object($value)) {
            $value = \method_exists($value, 'toArray') ? $value->toArray() : \get_object_vars($value);
        }

        if ($value === null) {
            return "<{$tag} null=\"true\"/>";
        }

        if (\is_bool($value)) {
            return '<' . $tag . '>' . ($value ? 'true' : 'false') . '</' . $tag . '>';
        }

        if (\is_int($value) || \is_float($value)) {
            return '<' . $tag . '>' . (string) $value . '</' . $tag . '>';
        }

        if (\is_string($value)) {
            $escaped = \htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
            return "<{$tag}>{$escaped}</{$tag}>";
        }

        if (\is_array($value)) {
            if ($value === []) {
                return "<{$tag}/>";
            }

            $inner = '';
            foreach ($value as $k => $child) {
                $childTag = \is_int($k) ? 'item' : self::sanitizeXmlTagName((string) $k, 'item');
                $inner .= self::renderXmlElement($childTag, $child);
            }

            return "<{$tag}>{$inner}</{$tag}>";
        }

        return "<{$tag}/>";
    }
}
