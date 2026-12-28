<?php

declare(strict_types=1);

namespace Atom\HttpFoundation;

use Atom\Atom;
use Atom\Config\DotConfig;
use Atom\Config\Settings;
use Atom\Filter\InputFilter;
use Atom\Filter\TypeCaster;
use Atom\Model;
use Atom\Security\AddressRule;
use SortDirection;

/**
 * HTTP request abstraction supporting isolated DTO data (OpenSwoole / Swoole / FrankenPHP / testing)
 * and standard PHP superglobal fallbacks, with built-in safe input cleaning, typed model binding,
 * ATPI authentication & content negotiation helpers, pagination/sorting (`\SortDirection`),
 * and LiveData (`EventSource` / SSE `Last-Event-ID`) inspection.
 */
class Request
{
    /** @var list<string> Addresses and CIDR ranges of the reverse proxies whose `X-Forwarded-*` headers are believed */
    private static array $trustedProxies = [];

    private ?string $sentPath = null;

    /** Whether `Authorization: Bearer` tokens may be used; set from `APP_SECURITY_ALLOW_BEARER` when Atom starts */
    private static bool $bearerAllowed = false;

    /** @var list<string> Apache moves the header to a `REDIRECT_` variable after an internal redirect (CGI, FastCGI) */
    private const array AUTHORIZATION_KEYS = [
        'HTTP_AUTHORIZATION',
        'AUTHORIZATION',
        'REDIRECT_HTTP_AUTHORIZATION',
        'REDIRECT_REDIRECT_HTTP_AUTHORIZATION',
    ];

    /** @var array<string, mixed> */
    private array $routeParams = [];

    /**
     * @param array<string, mixed>|null $query     Optional isolated GET parameters
     * @param array<string, mixed>|null $post      Optional isolated POST parameters
     * @param array<string, mixed>|null $server    Optional isolated server parameters
     * @param array<string, mixed>|null $cookies   Optional isolated cookies
     * @param string|null               $rawBody   Optional raw HTTP payload
     * @param list<string>              $rawFields Fields excluded from trimming (e.g. passwords)
     * @param array<string, mixed>|null $files     Optional isolated uploaded files bag
     */
    public function __construct(
        private readonly ?array $query = null,
        private readonly ?array $post = null,
        private ?array $server = null,
        private readonly ?array $cookies = null,
        private readonly ?string $rawBody = null,
        private readonly array $rawFields = ['password', 'passwordConfirm', 'currentPassword', 'token', 'secret'],
        private readonly ?array $files = null,
    ) {}

    /**
     * Sets the reverse proxies that may describe the original client. Headers sent by anyone else are ignored.
     *
     * @param string|array<string> $proxies Comma-separated text or a list of IP addresses and CIDR ranges
     */
    public static function setTrustedProxies(string|array $proxies): void
    {
        $list = \is_string($proxies) ? \explode(',', $proxies) : $proxies;
        self::$trustedProxies = \array_values(\array_filter(
            \array_map(\trim(...), $list),
            static fn(string $proxy): bool => $proxy !== '',
        ));
    }

    /**
     * Allows or blocks Bearer tokens in the whole application. They are blocked until this method allows them.
     */
    public static function allowBearer(bool $allowed): void
    {
        self::$bearerAllowed = $allowed;
    }

    public static function isBearerAllowed(): bool
    {
        return self::$bearerAllowed;
    }

    /**
     * Creates an isolated stateless Request instance from explicit arrays (ideal for OpenSwoole / Swoole HTTP Server).
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $files
     * @param list<string>|null    $rawFields Fields left exactly as sent; null keeps the default list (passwords and tokens)
     */
    public static function create(
        array $query = [],
        array $post = [],
        array $server = [],
        array $cookies = [],
        ?string $rawBody = null,
        array $files = [],
        ?array $rawFields = null,
    ): self {
        return $rawFields === null
            ? new self($query, $post, $server, $cookies, $rawBody, files: $files)
            : new self($query, $post, $server, $cookies, $rawBody, $rawFields, $files);
    }

    /**
     * Ergonomic factory building an isolated `Request` from HTTP method, URI, query, body, headers, and server params.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $headers
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $cookies
     */
    public static function fromRequest(
        string $method = 'GET',
        string $uri = '/',
        array $query = [],
        array $post = [],
        array $headers = [],
        array $serverParams = [],
        ?string $rawBody = null,
        array $cookies = [],
    ): self {
        $server = $serverParams;
        $server['REQUEST_METHOD'] = \strtoupper(\trim($method)) ?: 'GET';
        $server['REQUEST_URI'] = $uri !== '' ? $uri : '/';

        if (!isset($server['QUERY_STRING']) && $query !== []) {
            $server['QUERY_STRING'] = \http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
        }

        foreach ($headers as $name => $value) {
            $norm = \strtoupper(\str_replace('-', '_', \trim((string) $name)));
            if ($norm === '') {
                continue;
            }
            if ($norm === 'CONTENT_TYPE' || $norm === 'CONTENT_LENGTH') {
                $server[$norm] = (string) $value;
            } else {
                $server['HTTP_' . $norm] = (string) $value;
            }
        }

        return new self($query, $post, $server, $cookies, $rawBody);
    }

    private function serverText(string $name, string $default = ''): string
    {
        return Settings::of($this->server ?? $_SERVER)->string($name, $default);
    }

    /**
     * @param array<array-key, mixed> $input
     * @param list<string> $rawFields
     * @return array<string, mixed>
     */
    private static function clean(array $input, array $rawFields): array
    {
        return Settings::of(InputFilter::cleanArray($input, false, $rawFields))->all();
    }

    public function getMethod(): string
    {
        return \strtolower($this->serverText('REQUEST_METHOD', 'GET'));
    }

    public function getUrl(): string
    {
        $path = $this->serverText('REQUEST_URI', '/');
        $position = \strpos($path, '?');
        if ($position !== false) {
            $path = \substr($path, 0, $position);
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * Alias for `getUrl()` returning the normalized URI path without query string.
     */
    public function getPath(): string
    {
        return $this->getUrl();
    }

    /**
     * Uses another path from now on, for example without the language at its beginning. The query stays.
     */
    public function replacePath(string $path): void
    {
        $this->sentPath ??= $this->getUrl();
        $query = \strstr($this->serverText('REQUEST_URI'), '?');
        $this->server = [...$this->getServerParams(), 'REQUEST_URI' => $path . ($query === false ? '' : $query)];
    }

    /**
     * The path as it came, also after `replacePath()`.
     */
    public function getSentPath(): string
    {
        return $this->sentPath ?? $this->getUrl();
    }

    public function getQueryString(): string
    {
        $server = $this->server ?? $_SERVER;
        if (isset($server['QUERY_STRING']) && \is_string($server['QUERY_STRING']) && $server['QUERY_STRING'] !== '') {
            return $server['QUERY_STRING'];
        }

        $uri = $this->serverText('REQUEST_URI');
        $pos = \strpos($uri, '?');
        return $pos !== false ? \substr($uri, $pos + 1) : '';
    }

    public function getFullUrl(): string
    {
        $scheme = $this->isSecure() ? 'https' : 'http';
        $host = $this->getHeader('Host') ?? $this->serverText('SERVER_NAME', 'localhost');
        $safeHost = \preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $host) ?: 'localhost';
        $qs = $this->getQueryString();

        return $scheme . '://' . $safeHost . $this->getUrl() . ($qs !== '' ? '?' . $qs : '');
    }

    /**
     * Tells whether the client uses HTTPS. `X-Forwarded-Proto` counts only when a trusted proxy sent the request.
     */
    public function isSecure(): bool
    {
        $https = \strtolower($this->serverText('HTTPS'));
        if ($https === 'on' || $https === '1') {
            return true;
        }

        if ((int) $this->serverText('SERVER_PORT', '80') === 443) {
            return true;
        }

        $forwardedProto = \strtolower((string) ($this->getHeader('X-Forwarded-Proto') ?? ''));
        return $forwardedProto === 'https' && $this->isFromTrustedProxy();
    }

    public function isGet(): bool
    {
        return $this->getMethod() === 'get';
    }

    public function isPost(): bool
    {
        return $this->getMethod() === 'post';
    }

    public function isPut(): bool
    {
        return $this->getMethod() === 'put';
    }

    public function isDelete(): bool
    {
        return $this->getMethod() === 'delete';
    }

    public function isPatch(): bool
    {
        return $this->getMethod() === 'patch';
    }

    public function isOptions(): bool
    {
        return $this->getMethod() === 'options';
    }

    public function isHead(): bool
    {
        return $this->getMethod() === 'head';
    }

    public function isJson(): bool
    {
        $contentType = $this->serverText('CONTENT_TYPE', $this->serverText('HTTP_CONTENT_TYPE'));
        return \stripos($contentType, 'application/json') !== false
            || \stripos($contentType, '+json') !== false;
    }

    public function isAjax(): bool
    {
        return \strtolower((string) ($this->getHeader('X-Requested-With') ?? '')) === 'xmlhttprequest';
    }

    /**
     * Returns true when the client expects a JSON response (`Accept: application/json`, JSON body, or ATPI header).
     */
    public function wantsJson(): bool
    {
        if ($this->isJson()) {
            return true;
        }

        $accept = \strtolower((string) ($this->getHeader('Accept') ?? ''));
        return \str_contains($accept, 'application/json')
            || \str_contains($accept, '+json')
            || $this->getHeader('X-Atom-Atpi') === '1';
    }

    /**
     * Returns true when the client is connecting via `EventSource` (`Accept: text/event-stream`) or LiveData header.
     */
    public function wantsEventStream(): bool
    {
        $accept = \strtolower((string) ($this->getHeader('Accept') ?? ''));
        return \str_contains($accept, 'text/event-stream')
            || $this->getHeader('X-Atom-LiveData') === '1';
    }

    /**
     * Reads the SSE `Last-Event-ID` header (or fallback `lastEventId` query parameter) for stream resumption.
     */
    public function getLastEventId(): ?string
    {
        $headerVal = $this->getHeader('Last-Event-ID');
        if ($headerVal !== null && \trim($headerVal) !== '') {
            return \trim($headerVal);
        }

        $queryVal = ($this->query ?? $_GET)['lastEventId'] ?? null;
        return \is_scalar($queryVal) && \trim((string) $queryVal) !== '' ? \trim((string) $queryVal) : null;
    }

    /**
     * Returns true when this request targets an ATPI endpoint (`atomRole === 'atpi'`, `X-Atom-Atpi`, or URL prefix).
     */
    public function isAtpiRequest(string $prefix = '/atpi'): bool
    {
        if (isset(Atom::$app) && Atom::$app->isAtpiMode()) {
            return true;
        }

        if ($this->getHeader('X-Atom-Atpi') === '1') {
            return true;
        }

        $normalizedPrefix = '/' . \trim($prefix, '/');
        if ($normalizedPrefix === '/') {
            return false;
        }

        $url = $this->getUrl();
        return $url === $normalizedPrefix
            || \str_starts_with($url, $normalizedPrefix . '/')
            || \str_contains($url, $normalizedPrefix . '/');
    }

    /**
     * Checks whether the `Accept` header permits `$mime` (supports wildcards `* / *` and `type / *`).
     */
    public function accepts(string $mime): bool
    {
        $rawAccept = $this->getHeader('Accept');
        if ($rawAccept === null || \trim($rawAccept) === '') {
            return true;
        }

        $target = \strtolower(\trim($mime));
        [$targetMain] = [...\explode('/', $target, 2), '*'];

        $headerBag = new Header(['Accept' => $rawAccept], immutable: true, registerHeaderCallback: false);
        foreach ($headerBag->parseAccept() as $entry) {
            if ($entry['q'] <= 0.0) {
                continue;
            }
            $candidate = \strtolower($entry['value']);
            if ($candidate === '*/*' || $candidate === $target || $candidate === $targetMain . '/*') {
                return true;
            }
        }

        return false;
    }

    /**
     * Negotiates the preferred `ResponseFormat` among `$supported` formats based on `Accept` and request headers.
     *
     * @param list<ResponseFormat> $supported
     */
    public function negotiateFormat(
        array $supported = [ResponseFormat::Json, ResponseFormat::EventStream, ResponseFormat::Html],
        ResponseFormat $fallback = ResponseFormat::Html,
    ): ResponseFormat {
        if ($this->wantsEventStream() && \in_array(ResponseFormat::EventStream, $supported, true)) {
            return ResponseFormat::EventStream;
        }

        $rawAccept = $this->getHeader('Accept');
        if ($rawAccept !== null && \trim($rawAccept) !== '') {
            $headerBag = new Header(['Accept' => $rawAccept], immutable: true, registerHeaderCallback: false);
            foreach ($headerBag->parseAccept() as $entry) {
                if ($entry['q'] <= 0.0) {
                    continue;
                }
                foreach ($supported as $fmt) {
                    if ($fmt->matchesMime($entry['value'])) {
                        return $fmt;
                    }
                }
            }
        }

        if ($this->isJson() && \in_array(ResponseFormat::Json, $supported, true)) {
            return ResponseFormat::Json;
        }

        return $fallback;
    }

    /**
     * Tells whether any header carries a Bearer credential, also next to another one (`Basic abc, Bearer def`).
     */
    public function hasBearerHeader(): bool
    {
        return \array_any(
            $this->server ?? $_SERVER,
            static fn(mixed $value, int|string $key): bool => \is_string($value)
                && (\str_starts_with((string) $key, 'HTTP_') || \in_array($key, self::AUTHORIZATION_KEYS, true))
                && \preg_match('/(?:^|,)\s*Bearer(?:[\s,]|$)/i', $value) === 1,
        );
    }

    /**
     * Extracts a `Bearer <token>` credential from the `Authorization` header.
     *
     * Returns null when Bearer tokens are blocked, which is the default (`APP_SECURITY_ALLOW_BEARER`).
     */
    public function getBearerToken(): ?string
    {
        if (!self::$bearerAllowed) {
            return null;
        }

        $auth = $this->getHeader('Authorization');
        if ($auth === null || \stripos($auth, 'Bearer ') !== 0) {
            return null;
        }

        $token = \trim(\substr($auth, 7));
        return $token !== '' ? $token : null;
    }

    /**
     * Extracts HTTP Basic Auth credentials (`Authorization: Basic ...` or `PHP_AUTH_USER`).
     *
     * @return array{username: string, password: string}|null
     */
    public function getBasicCredentials(): ?array
    {
        $server = $this->server ?? $_SERVER;
        if (isset($server['PHP_AUTH_USER']) && \is_string($server['PHP_AUTH_USER'])) {
            return [
                'username' => $server['PHP_AUTH_USER'],
                'password' => $this->serverText('PHP_AUTH_PW'),
            ];
        }

        $auth = $this->getHeader('Authorization');
        if ($auth === null || \stripos($auth, 'Basic ') !== 0) {
            return null;
        }

        $decoded = \base64_decode(\trim(\substr($auth, 6)), true);
        if (!\is_string($decoded) || !\str_contains($decoded, ':')) {
            return null;
        }

        [$user, $pass] = \explode(':', $decoded, 2);
        return ['username' => $user, 'password' => $pass];
    }

    /**
     * Reads an API key from header (default `X-API-Key`) or optional query key.
     */
    public function getApiKey(string $headerName = 'X-API-Key', ?string $queryParam = null): ?string
    {
        $val = $this->getHeader($headerName);
        if ($val !== null && \trim($val) !== '') {
            return \trim($val);
        }

        if ($queryParam !== null) {
            $qVal = ($this->query ?? $_GET)[$queryParam] ?? null;
            if (\is_string($qVal) && \trim($qVal) !== '') {
                return \trim($qVal);
            }
        }

        return null;
    }

    public function getCorrelationId(string $headerName = 'X-Correlation-ID'): ?string
    {
        $id = $this->getHeader($headerName);
        if ($id === null) {
            return null;
        }

        $clean = \preg_replace('/[^a-zA-Z0-9\-_.:]/', '', \trim($id)) ?? '';
        return $clean !== '' ? \substr($clean, 0, 128) : null;
    }

    public function getIdempotencyKey(string $headerName = 'Idempotency-Key'): ?string
    {
        return $this->getCorrelationId($headerName);
    }

    /**
     * Returns declared HTTP `Content-Length` in bytes (or `strlen` of isolated raw body when present).
     */
    public function getContentLength(): int
    {
        $headerLen = $this->getHeader('Content-Length');
        if ($headerLen !== null && \ctype_digit(\trim($headerLen))) {
            return (int) \trim($headerLen);
        }

        if ($this->rawBody !== null) {
            return \strlen($this->rawBody);
        }

        return 0;
    }

    /**
     * Returns the real size of the body, also when the client declared a smaller one or none at all (chunked transfer).
     * Reading stops just above `$limit`, so an oversized body does not have to be read whole.
     */
    public function measureBody(int $limit): int
    {
        $declared = $this->getContentLength();
        if ($this->rawBody !== null) {
            return \max($declared, \strlen($this->rawBody));
        }
        if ($declared > 0 || $this->server !== null || $this->getHeader('Transfer-Encoding') === null) {
            return $declared;
        }

        $body = \fopen('php://input', 'rb');
        if ($body === false) {
            return $declared;
        }

        $length = 0;
        while ($length <= $limit && !\feof($body)) {
            $chunk = \fread($body, 65_536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $length += \strlen($chunk);
        }
        \fclose($body);

        return $length;
    }

    /**
     * @return array<string, mixed>
     */
    public function getQueryParams(): array
    {
        return self::clean($this->query ?? $_GET, $this->rawFields);
    }

    /**
     * Reads a single cleaned query (`GET`) parameter or returns `$default`.
     */
    public function query(string $key, mixed $default = null): mixed
    {
        $params = $this->getQueryParams();
        return \array_key_exists($key, $params) ? $params[$key] : $default;
    }

    /**
     * Language of the visitor, for example `pl`: the same as `{{atom.language}}` and `Atom::$app->translator->locale()`.
     * Without the module `Translation` it is the language of the application (`APP_LOCALE`).
     *
     * It belongs to the request that is answered now. What the browser asks for is in the header `Accept-Language`.
     */
    public function getLocale(): string
    {
        $translator = isset(Atom::$app) ? Atom::$app->translator : null;

        return $translator?->locale() ?? Settings::text(DotConfig::get('app.locale', 'en'));
    }

    /**
     * Returns the client `User-Agent` header value from isolated request context.
     */
    public function getUserAgent(string $default = ''): string
    {
        return $this->getHeader('User-Agent', $default) ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function getFiles(): array
    {
        return $this->files ?? Settings::of($_FILES)->all();
    }

    public function getRawBody(): string
    {
        if ($this->rawBody !== null) {
            return $this->rawBody;
        }

        $input = \file_get_contents('php://input');
        return $input !== false ? $input : '';
    }

    /**
     * Returns cleaned request payload (GET query, POST form, or decoded JSON body) without corrupting passwords/types.
     *
     * @param list<string> $rawFields Fields of this call that are left exactly as sent, e.g. the text of an edited file
     * @return array<string, mixed>
     */
    public function getBody(array $rawFields = []): array
    {
        $rawFields = [...$this->rawFields, ...$rawFields];
        if ($this->isGet()) {
            return self::clean($this->query ?? $_GET, $rawFields);
        }

        if ($this->isJson()) {
            $raw = $this->getRawBody();
            if ($raw !== '') {
                $decoded = \json_decode($raw, true);
                if (\is_array($decoded)) {
                    return self::clean($decoded, $rawFields);
                }
            }
        }

        if ($this->isPost()) {
            return self::clean($this->post ?? $_POST, $rawFields);
        }

        if ($this->isPut() || $this->isPatch() || $this->isDelete()) {
            if ($this->post !== null && $this->post !== []) {
                return self::clean($this->post, $rawFields);
            }
            $raw = $this->getRawBody();
            if ($raw !== '') {
                $parsed = [];
                \parse_str($raw, $parsed);
                return self::clean($parsed, $rawFields);
            }
        }

        return [];
    }

    /**
     * Returns merged input map (`query` + `body` + `routeParams`, with `routeParams` and `body` taking precedence).
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return [
            ...$this->getQueryParams(),
            ...$this->getBody(),
            ...$this->routeParams,
        ];
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $all = $this->all();
        return \array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public function has(string ...$keys): bool
    {
        if ($keys === []) {
            return false;
        }

        $all = $this->all();
        return \array_all($keys, static fn(string $k): bool => \array_key_exists($k, $all) && $all[$k] !== null && $all[$k] !== '');
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function only(array $keys): array
    {
        $all = $this->all();
        $out = [];
        foreach ($keys as $key) {
            if (\array_key_exists($key, $all)) {
                $out[$key] = $all[$key];
            }
        }

        return $out;
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function except(array $keys): array
    {
        $all = $this->all();
        foreach ($keys as $key) {
            unset($all[$key]);
        }

        return $all;
    }

    public function str(string $key, string $default = ''): string
    {
        $val = $this->input($key);
        return \is_scalar($val) ? (string) $val : $default;
    }

    public function integer(string $key, int $default = 0, ?int $min = null, ?int $max = null): int
    {
        $val = $this->input($key);
        $intVal = \is_numeric($val) ? (int) $val : $default;

        if ($min !== null && $max !== null) {
            return \clamp($intVal, $min, $max);
        }
        if ($min !== null) {
            return \max($min, $intVal);
        }
        if ($max !== null) {
            return \min($max, $intVal);
        }

        return $intVal;
    }

    public function float(string $key, float $default = 0.0): float
    {
        $val = $this->input($key);
        return \is_numeric($val) ? (float) $val : $default;
    }

    public function boolean(string $key, bool $default = false): bool
    {
        $val = $this->input($key);
        if (\is_bool($val)) {
            return $val;
        }
        if ($val === null) {
            return $default;
        }

        return match (\is_scalar($val) ? \strtolower(\trim((string) $val)) : '') {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => $default,
        };
    }

    /**
     * Extracts safe bounded pagination parameters (`page`, `perPage`, `offset`) for ATPI and listings.
     *
     * @return array{page: int, perPage: int, offset: int}
     */
    public function pagination(
        int $defaultPerPage = 20,
        int $maxPerPage = 100,
        string $pageKey = 'page',
        string $perPageKey = 'per_page',
    ): array {
        $page = $this->integer($pageKey, 1, min: 1, max: 1_000_000);
        $perPage = $this->integer($perPageKey, $defaultPerPage, min: 1, max: \max(1, $maxPerPage));

        return [
            'page' => $page,
            'perPage' => $perPage,
            'offset' => ($page - 1) * $perPage,
        ];
    }

    /**
     * Resolves a query/body sort direction into PHP 8.6's native `\SortDirection` enum.
     */
    public function sortDirection(string $key = 'order', SortDirection $default = SortDirection::Ascending): SortDirection
    {
        $raw = \strtolower(\trim($this->str($key)));

        return match ($raw) {
            'asc', 'ascending', '1', '+' => SortDirection::Ascending,
            'desc', 'descending', '-1', '-' => SortDirection::Descending,
            default => $default,
        };
    }

    /**
     * Automatically filters and casts request data directly into a typed Model instance.
     * Only the fields allowed by `Model::fillable()` are set.
     *
     * @template T of Model
     * @param T $model
     * @return T
     */
    public function fillModel(Model $model): Model
    {
        TypeCaster::populateFromForm($model, $model->onlyFillable($this->getBody()));
        return $model;
    }

    public function getCookie(string $name, mixed $default = null): mixed
    {
        $cookies = $this->cookies ?? $_COOKIE;
        return $cookies[$name] ?? $default;
    }

    /**
     * Reads an HTTP request header in a case-insensitive, Swoole/CLI/FPM-compatible manner.
     */
    public function getHeader(string $name, ?string $default = null): ?string
    {
        $normalized = \strtoupper(\str_replace('-', '_', \trim($name)));
        if ($normalized === '') {
            return $default;
        }

        $server = $this->server ?? $_SERVER;
        $candidates = $normalized === 'AUTHORIZATION' ? self::AUTHORIZATION_KEYS : ['HTTP_' . $normalized, $normalized];

        foreach ($candidates as $key) {
            if (isset($server[$key]) && \is_scalar($server[$key])) {
                return (string) $server[$key];
            }
        }

        return $default;
    }

    /**
     * Returns all HTTP headers normalized to Title-Case keys from isolated request server context.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        $server = $this->server ?? $_SERVER;
        $headers = [];

        foreach ($server as $key => $value) {
            if (!\is_string($key) || !\is_scalar($value)) {
                continue;
            }

            if (\str_starts_with($key, 'HTTP_')) {
                $headerName = \substr($key, 5)
                    |> \strtolower(...)
                    |> \str_replace('_', ' ', ?)
                    |> \ucwords(...)
                    |> \str_replace(' ', '-', ?);
                $headers[$headerName] = (string) $value;
            } elseif (\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headerName = $key
                    |> \strtolower(...)
                    |> \str_replace('_', ' ', ?)
                    |> \ucwords(...)
                    |> \str_replace(' ', '-', ?);
                $headers[$headerName] = (string) $value;
            }
        }

        $authorization = $this->getHeader('Authorization');
        if ($authorization !== null) {
            $headers['Authorization'] = $authorization;
        }

        return $headers;
    }

    /**
     * Returns isolated server metadata (`REQUEST_URI`, `SERVER_PROTOCOL`, `HTTPS`, `REMOTE_ADDR`, etc.).
     *
     * @return array<string, mixed>
     */
    public function getServerParams(): array
    {
        return $this->server ?? Settings::of($_SERVER)->all();
    }

    /**
     * Returns isolated cookie map.
     *
     * @return array<string, mixed>
     */
    public function getCookies(): array
    {
        return $this->cookies ?? Settings::of($_COOKIE)->all();
    }

    /**
     * Returns the address that opened the connection. With `$trustProxy` the client named in `X-Forwarded-For`
     * is returned instead, but only when the request came from a trusted proxy (see `setTrustedProxies()`).
     */
    public function getClientIp(string $default = '127.0.0.1', bool $trustProxy = false): string
    {
        $server = $this->server ?? $_SERVER;
        $remote = $server['REMOTE_ADDR'] ?? null;
        if (!\is_string($remote) || $remote === '') {
            return $default;
        }
        if (!$trustProxy || !self::isTrustedProxy($remote)) {
            return $remote;
        }

        // Every proxy appends the address it saw, so the list is reliable only from its end up to the first stranger.
        $ip = $remote;
        foreach (\array_reverse(\explode(',', $this->getHeader('X-Forwarded-For') ?? '')) as $entry) {
            $candidate = \trim($entry);
            if (\filter_var($candidate, \FILTER_VALIDATE_IP) === false) {
                break;
            }

            $ip = $candidate;
            if (!self::isTrustedProxy($ip)) {
                break;
            }
        }

        return $ip;
    }

    /**
     * Tells whether the connection was opened by a proxy from `setTrustedProxies()`, so its headers may be believed.
     */
    public function isFromTrustedProxy(): bool
    {
        return self::isTrustedProxy($this->getClientIp(''));
    }

    /**
     * Tells that a proxy missing in `setTrustedProxies()` sent the request, so the address of the client is unknown.
     */
    public function isForwardedByUnknownProxy(): bool
    {
        return !$this->isFromTrustedProxy() && \array_any(
            ['X-Forwarded-For', 'Forwarded', 'X-Real-IP', 'CF-Connecting-IP'],
            fn(string $name): bool => $this->getHeader($name) !== null,
        );
    }

    private static function isTrustedProxy(string $ip): bool
    {
        return \array_any(self::$trustedProxies, static fn(string $proxy): bool => AddressRule::matches($ip, $proxy));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function setRouteParams(array $params): self
    {
        $this->routeParams = $params;
        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getRouteParams(): array
    {
        return $this->routeParams;
    }

    public function getRouteParam(string $param, mixed $default = null): mixed
    {
        return $this->routeParams[$param] ?? $default;
    }
}
