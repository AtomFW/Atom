<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Atom\HttpClient\Exception\HttpClientException;
use Atom\HttpClient\Exception\RequestException;
use JsonException;
use SimpleXMLElement;

/**
 * Immutable response of another site.
 */
final readonly class HttpResponse
{
    /**
     * @param array<string, list<string>> $headers Lower-case name => values
     * @param string $url Final address, after redirects
     * @param array<string, float> $timings Milliseconds: `dns`, `connect`, `tls`, `firstByte`, `total`
     * @param list<string> $redirects Addresses visited before the final one
     * @param string|null $savedTo File the body was written to; `body` is empty then
     */
    public function __construct(
        public int $status,
        public array $headers = [],
        public string $body = '',
        public string $url = '',
        public string $method = 'GET',
        public string $httpVersion = '',
        public array $timings = [],
        public int $attempts = 1,
        public array $redirects = [],
        public ?string $savedTo = null,
        public bool $fromCache = false,
    ) {
    }

    /**
     * Builds a response by hand, mainly for `HttpClient::fake()`. An array body is encoded as JSON.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function make(mixed $body = '', int $status = 200, array $headers = []): self
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[\strtolower($name)] = \is_array($value) ? $value : [$value];
        }

        if (!\is_string($body)) {
            $body = \json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            $normalized['content-type'] ??= ['application/json'];
        }

        return new self($status, $normalized, $body);
    }

    /**
     * Status 2xx.
     */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Status 4xx or 5xx.
     */
    public function failed(): bool
    {
        return $this->status >= 400;
    }

    public function isRedirect(): bool
    {
        return \in_array($this->status, [301, 302, 303, 307, 308], true) && $this->header('Location') !== null;
    }

    public function isClientError(): bool
    {
        return $this->status >= 400 && $this->status < 500;
    }

    public function isServerError(): bool
    {
        return $this->status >= 500;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    public function isNotModified(): bool
    {
        return $this->status === 304;
    }

    /**
     * Status 401 or 403.
     */
    public function isUnauthorized(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $values = $this->headers[\strtolower($name)] ?? [];

        return $values !== [] ? \implode(', ', $values) : $default;
    }

    public function contentType(): string
    {
        return \strtolower(\trim(\explode(';', $this->header('Content-Type', '') ?? '', 2)[0]));
    }

    /**
     * Decoded JSON body, or one value of it addressed with dots: `json('user.address.city')`.
     *
     * @throws HttpClientException When the body is not valid JSON
     */
    public function json(?string $path = null, mixed $default = null): mixed
    {
        try {
            $data = \json_decode($this->body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new HttpClientException(
                "The response of {$this->safeUrl()} (HTTP {$this->status}) is not valid JSON: {$e->getMessage()}",
                0,
                $e,
            );
        }

        if ($path === null || $path === '') {
            return $data;
        }

        foreach (\explode('.', $path) as $segment) {
            if (!\is_array($data) || !\array_key_exists($segment, $data)) {
                return $default;
            }
            $data = $data[$segment];
        }

        return $data;
    }

    /**
     * JSON object as an instance of `$class`: public constructor parameters are filled by name, unknown keys are ignored.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function into(string $class, ?string $path = null): object
    {
        return self::hydrate($class, $this->json($path));
    }

    /**
     * JSON list as a list of `$class` instances.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    public function intoList(string $class, ?string $path = null): array
    {
        $items = $this->json($path);
        if (!\is_array($items)) {
            throw new HttpClientException('The response does not contain a list.');
        }

        return \array_values(\array_map(static fn(mixed $item): object => self::hydrate($class, $item), $items));
    }

    /**
     * XML body without network access or external entities.
     */
    public function xml(): SimpleXMLElement
    {
        $previous = \libxml_use_internal_errors(true);
        try {
            $xml = \simplexml_load_string($this->body, SimpleXMLElement::class, \LIBXML_NONET);
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($previous);
        }

        if ($xml === false) {
            throw new HttpClientException("The response of {$this->safeUrl()} is not valid XML.");
        }

        return $xml;
    }

    /**
     * Cookies set by this response.
     *
     * @return array<string, string>
     */
    public function cookies(): array
    {
        $cookies = [];
        foreach ($this->headers['set-cookie'] ?? [] as $line) {
            [$name, $value] = \explode('=', \explode(';', $line, 2)[0], 2) + [1 => ''];
            if (\trim($name) !== '') {
                $cookies[\trim($name)] = \rawurldecode(\trim($value));
            }
        }

        return $cookies;
    }

    /**
     * Links from the `Link` header by relation, for example `links()['next']` in paginated APIs.
     *
     * @return array<string, string>
     */
    public function links(): array
    {
        $links = [];
        \preg_match_all('/<([^>]*)>\s*((?:;\s*[\w*]+\s*=\s*(?:"[^"]*"|[^",;\s]+)\s*)*)/', $this->header('Link', '') ?? '', $found, \PREG_SET_ORDER);
        foreach ($found as [, $url, $attributes]) {
            if (\preg_match('/;\s*rel\s*=\s*"?([^";]+)"?/i', $attributes, $rel) === 1) {
                foreach (\preg_split('/\s+/', \trim($rel[1])) ?: [] as $name) {
                    $links[\strtolower($name)] = $url;
                }
            }
        }

        return $links;
    }

    /**
     * Seconds the server asks to wait (`Retry-After` as a number or a date).
     */
    public function retryAfter(): ?float
    {
        $value = $this->header('Retry-After');
        if ($value === null) {
            return null;
        }
        if (\ctype_digit($value)) {
            return (float) $value;
        }

        $timestamp = \strtotime($value);

        return $timestamp !== false ? (float) \max(0, $timestamp - \time()) : null;
    }

    /**
     * @return $this
     * @throws RequestException For 4xx and 5xx
     */
    public function throw(): self
    {
        if ($this->failed()) {
            throw new RequestException($this);
        }

        return $this;
    }

    /**
     * Runs the callback for 4xx and 5xx.
     *
     * @param callable(self): mixed $callback
     * @return $this
     */
    public function onError(callable $callback): self
    {
        if ($this->failed()) {
            $callback($this);
        }

        return $this;
    }

    /**
     * Writes the body to a file atomically. Use `HttpClient::download()` for large files.
     */
    public function save(string $path): int
    {
        $part = $path . '.' . \bin2hex(\random_bytes(6)) . '.part';
        $written = \file_put_contents($part, $this->body);
        if ($written === false || $written !== \strlen($this->body) || !\rename($part, $path)) {
            if (\is_file($part)) {
                \unlink($part);
            }
            throw new HttpClientException('The response body could not be saved.');
        }

        return $written;
    }

    /**
     * URL without the query string, which may carry tokens.
     */
    public function safeUrl(): string
    {
        return HttpRequest::stripQuery($this->url);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return clone($this, $changes);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function hydrate(string $class, mixed $data): object
    {
        if (!\is_array($data)) {
            throw new HttpClientException('The response does not contain an object.');
        }

        $arguments = [];
        foreach (new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            if (\array_key_exists($parameter->getName(), $data)) {
                $arguments[$parameter->getName()] = $data[$parameter->getName()];
            }
        }

        try {
            return new $class(...$arguments);
        } catch (\TypeError $e) {
            throw new HttpClientException("The response does not match {$class}: {$e->getMessage()}", 0, $e);
        }
    }
}
