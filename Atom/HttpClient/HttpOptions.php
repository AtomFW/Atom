<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Closure;
use SensitiveParameter;
use Time\Duration;

/**
 * Immutable settings of a client and of every request it creates.
 *
 * @internal Changed through the fluent methods of `HttpClient`.
 */
final readonly class HttpOptions
{
    /**
     * @param array<string, mixed> $query Parameters added to every URL
     * @param array<string, array{0: string, 1: string}> $headers Lower-case name => [name, value]
     * @param array<string, string> $cookies
     * @param 'json'|'form'|'multipart' $bodyFormat How array data is sent
     * @param list<array{name: string, file: \CURLFile|\CURLStringFile}> $attachments
     * @param float $timeout Seconds for the whole attempt including redirects (`0` = unlimited)
     * @param float $idleTimeout Seconds a streamed response may stay silent (`0` = unlimited)
     * @param bool|string $verify TLS verification, or a path to a CA bundle
     * @param array{type: 'digest'|'ntlm'|'negotiate', user: string, password: string}|null $auth Challenge-based login
     * @param list<string> $allowedPrivateHosts Hosts, `*.suffix` patterns, IP addresses, or CIDR ranges
     * @param resource|string|null $sink Stream or file path receiving a successful response body
     * @param list<Closure(HttpRequest): (HttpRequest|null)> $beforeSending
     * @param list<Closure(HttpResponse, HttpRequest): mixed> $afterResponse
     * @param (Closure(int, int, int, int): mixed)|null $onProgress
     * @param array<int, mixed> $curl Additional cURL options
     */
    public function __construct(
        public string $baseUrl = '',
        public array $query = [],
        #[SensitiveParameter]
        public array $headers = [],
        #[SensitiveParameter]
        public array $cookies = [],
        public ?CookieJar $cookieJar = null,
        public string $bodyFormat = 'json',
        public array $attachments = [],
        public float $timeout = 30.0,
        public float $connectTimeout = 5.0,
        public float $idleTimeout = 60.0,
        public int $maxRedirects = 5,
        public int $maxResponseBytes = 67_108_864,
        public RetryPolicy $retry = new RetryPolicy(),
        public string $httpVersion = 'auto',
        public bool|string $verify = true,
        public ?string $clientCertificate = null,
        #[SensitiveParameter]
        public ?string $clientKey = null,
        #[SensitiveParameter]
        public ?string $clientKeyPassword = null,
        public ?string $pinnedPublicKey = null,
        #[SensitiveParameter]
        public ?array $auth = null,
        #[SensitiveParameter]
        public ?string $proxy = null,
        public string $noProxy = '',
        public bool $blockPrivateNetworks = true,
        public array $allowedPrivateHosts = [],
        public bool $throw = false,
        public float $cacheTtl = 0.0,
        public mixed $sink = null,
        public array $beforeSending = [],
        public array $afterResponse = [],
        public ?Closure $onProgress = null,
        public array $curl = [],
    ) {}

    /**
     * @param array<string, mixed> $config `config/http.php`
     */
    public static function fromConfig(array $config): self
    {
        $timeouts = \is_array($config['timeouts'] ?? null) ? $config['timeouts'] : [];
        $security = \is_array($config['security'] ?? null) ? $config['security'] : [];
        $retry = \is_array($config['retry'] ?? null) ? $config['retry'] : [];
        $proxy = \is_array($config['proxy'] ?? null) ? $config['proxy'] : [];
        $agent = \trim((string) ($config['userAgent'] ?? 'Atom'));
        $caFile = \trim((string) ($security['caFile'] ?? ''));
        $proxyUrl = \trim((string) ($proxy['url'] ?? ''));

        $allowed = $security['allowedPrivateHosts'] ?? [];
        $allowed = \is_array($allowed) ? $allowed : \explode(',', (string) $allowed);
        $allowed = \array_map(static fn(mixed $host): string => \strtolower(\trim((string) $host)), $allowed);

        return new self(
            headers: $agent !== '' ? ['user-agent' => ['User-Agent', self::headerValue($agent)]] : [],
            timeout: (float) ($timeouts['total'] ?? 30.0),
            connectTimeout: (float) ($timeouts['connect'] ?? 5.0),
            idleTimeout: (float) ($timeouts['idle'] ?? 60.0),
            maxRedirects: \clamp((int) ($config['maxRedirects'] ?? 5), 0, 50),
            maxResponseBytes: \max(0, (int) ($config['maxResponseBytes'] ?? 67_108_864)),
            retry: new RetryPolicy(
                retries: \clamp((int) ($retry['times'] ?? 0), 0, 20),
                baseDelay: \max(0.0, (float) ($retry['baseDelay'] ?? 0.1)),
                maxDelay: \max(0.0, (float) ($retry['maxDelay'] ?? 10.0)),
            ),
            httpVersion: \strtolower(\trim((string) ($config['version'] ?? 'auto'))),
            verify: $caFile !== '' ? $caFile : true,
            proxy: $proxyUrl !== '' ? $proxyUrl : null,
            noProxy: \trim((string) ($proxy['except'] ?? '')),
            blockPrivateNetworks: (bool) ($security['blockPrivateNetworks'] ?? true),
            allowedPrivateHosts: \array_values(\array_filter($allowed, static fn(string $host): bool => $host !== '')),
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function with(#[SensitiveParameter] array $changes): self
    {
        return clone($this, $changes);
    }

    public function withHeader(string $name, #[SensitiveParameter] string $value): self
    {
        if (\preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D', $name) !== 1) {
            throw new Exception\HttpClientException('Invalid HTTP header name.');
        }

        return $this->with(['headers' => [
            ...$this->headers,
            \strtolower($name) => [$name, self::headerValue($value)],
        ]]);
    }

    public static function seconds(Duration|int|float $value): float
    {
        return \max(0.0, $value instanceof Duration ? $value->seconds + ($value->nanoseconds / 1e9) : (float) $value);
    }

    /**
     * A line break in a value would let it add headers of its own.
     */
    private static function headerValue(#[SensitiveParameter] string $value): string
    {
        if (\strpbrk($value, "\r\n\0") !== false) {
            throw new Exception\HttpClientException('HTTP header values cannot contain line breaks.');
        }

        return \trim($value);
    }
}
