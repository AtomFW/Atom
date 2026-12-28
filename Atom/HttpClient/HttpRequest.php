<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Atom\HttpClient\Exception\BlockedUrlException;
use Atom\HttpClient\Exception\HttpClientException;
use JsonException;
use SensitiveParameter;
use Stringable;
use Uri\WhatWg\Url;

/**
 * Immutable, ready to send request. Create it with `HttpClient::request()`.
 */
final readonly class HttpRequest
{
    /**
     * @param string $url Normalized absolute URL without credentials and fragment
     * @param array<string, array{0: string, 1: string}> $headers Lower-case name => [name, value]
     * @param array<int|string, mixed>|string|resource|null $body Array = multipart fields, resource = streamed upload
     */
    private function __construct(
        public string $method,
        public string $url,
        #[SensitiveParameter]
        public array $headers,
        #[SensitiveParameter]
        public mixed $body,
        public HttpOptions $options,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param mixed $data Array/JsonSerializable (sent in the client's body format), raw string, stream resource, or null
     */
    public static function build(
        string $method,
        string $url,
        #[SensitiveParameter]
        array $query,
        #[SensitiveParameter]
        mixed $data,
        HttpOptions $options,
    ): self {
        $method = \strtoupper(\trim($method));
        if (\preg_match('/^[A-Z]{1,32}$/D', $method) !== 1) {
            throw new HttpClientException('Invalid HTTP method.');
        }

        $target = self::resolveUrl($options->baseUrl, $url);
        $headers = $options->headers;

        // Credentials written into the URL travel as a header, so they never reach logs or exception messages.
        $user = $target->getUsername();
        $password = $target->getPassword();
        if (($user ?? '') !== '' || ($password ?? '') !== '') {
            $headers['authorization'] ??= [
                'Authorization',
                'Basic ' . \base64_encode(\rawurldecode((string) $user) . ':' . \rawurldecode((string) $password)),
            ];
            $target = $target->withUsername(null)->withPassword(null);
        }

        $extra = \http_build_query([...$options->query, ...$query], '', '&', \PHP_QUERY_RFC3986);
        if ($extra !== '') {
            $current = (string) $target->getQuery();
            $target = $target->withQuery($current !== '' ? $current . '&' . $extra : $extra);
        }

        [$body, $contentType] = self::encodeBody($data, $options);
        if ($contentType !== null) {
            $headers['content-type'] ??= ['Content-Type', $contentType];
        }

        return new self($method, $target->withFragment(null)->toAsciiString(), $headers, $body, $options);
    }

    public function header(string $name): ?string
    {
        return $this->headers[\strtolower($name)][1] ?? null;
    }

    public function withHeader(string $name, #[SensitiveParameter] string $value): self
    {
        $options = new HttpOptions(headers: $this->headers)->withHeader($name, $value);

        return clone($this, ['headers' => $options->headers]);
    }

    public function withoutHeader(string $name): self
    {
        $headers = $this->headers;
        unset($headers[\strtolower($name)]);

        return clone($this, ['headers' => $headers]);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function withOptions(array $changes): self
    {
        return clone($this, ['options' => $this->options->with($changes)]);
    }

    /**
     * @param array<string, array{0: string, 1: string}> $headers
     */
    public function redirectedTo(string $method, string $url, #[SensitiveParameter] array $headers, bool $keepBody, bool $sameOrigin): self
    {
        return clone($this, [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $keepBody ? $this->body : null,
            'options' => $sameOrigin ? $this->options : $this->options->with(['auth' => null, 'cookies' => []]),
        ]);
    }

    /**
     * Decoded JSON body, handy in `beforeSending()` hooks and in tests with `fake()`.
     */
    public function json(): mixed
    {
        return \is_string($this->body) ? \json_decode($this->body, true) : null;
    }

    /**
     * URL without the query string, which may carry tokens.
     */
    public function safeUrl(): string
    {
        return self::stripQuery($this->url);
    }

    public static function stripQuery(string $url): string
    {
        return \explode('?', $url, 2)[0];
    }

    private static function resolveUrl(string $baseUrl, #[SensitiveParameter] string $url): Url
    {
        $url = \trim($url);
        $isAbsolute = \preg_match('~^[a-z][a-z0-9+.\-]*:~i', $url) === 1;

        if ($baseUrl !== '' && !$isAbsolute) {
            // `/users` and `users` both mean "below the base URL", including its path (`https://api.example/v2`).
            $url = $url === '' || $url[0] === '?'
                ? $baseUrl . $url
                : \rtrim($baseUrl, '/') . '/' . \ltrim($url, '/');
        }

        $parsed = Url::parse($url);
        if ($parsed === null || (string) $parsed->getAsciiHost() === '') {
            throw new HttpClientException('Invalid URL: an absolute http(s) address or a base URL is required.');
        }
        if (!\in_array($parsed->getScheme(), ['http', 'https'], true)) {
            throw new BlockedUrlException('Only http and https URLs are supported.');
        }

        return $parsed;
    }

    /**
     * @return array{array<int|string, mixed>|resource|string|null, string|null} Body and its content type
     */
    private static function encodeBody(#[SensitiveParameter] mixed $data, HttpOptions $options): array
    {
        if ($options->attachments !== [] || ($options->bodyFormat === 'multipart' && \is_array($data))) {
            if ($data !== null && !\is_array($data)) {
                throw new HttpClientException('Files can only be sent together with an array of form fields.');
            }

            $fields = self::flatten($data ?? []);
            foreach ($options->attachments as $attachment) {
                $fields[$attachment['name']] = $attachment['file'];
            }
            return [$fields, null]; // cURL adds the content type with the boundary
        }

        if ($data === null || \is_string($data) || \is_resource($data)) {
            return [$data, null];
        }

        if ($options->bodyFormat === 'form') {
            if (!\is_array($data)) {
                throw new HttpClientException('A form body must be an array.');
            }
            return [\http_build_query($data, '', '&'), 'application/x-www-form-urlencoded'];
        }

        try {
            $json = \json_encode(
                $data,
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new HttpClientException('The request body cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }

        return [$json, 'application/json'];
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<string, mixed>
     */
    private static function flatten(#[SensitiveParameter] array $data, string $prefix = ''): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (\is_array($value)) {
                $fields += self::flatten($value, $name);
            } elseif ($value instanceof \CURLFile || $value instanceof \CURLStringFile) {
                $fields[$name] = $value;
            } elseif ($value !== null) {
                $fields[$name] = match (true) {
                    \is_bool($value) => $value ? '1' : '0',
                    \is_scalar($value), $value instanceof Stringable => (string) $value,
                    default => throw new HttpClientException("The form field \"{$name}\" must be a text, a number or a file."),
                };
            }
        }

        return $fields;
    }
}
