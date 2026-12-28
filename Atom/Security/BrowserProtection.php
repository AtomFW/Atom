<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;

/**
 * Adds the security headers from `config/app.php` to every response and moves visitors from HTTP to HTTPS.
 */
final readonly class BrowserProtection
{
    /** Set for a few seconds before the redirect; seeing it on HTTP means that a proxy hides HTTPS from the application */
    private const string REDIRECT_COOKIE = 'atom_https_redirect';
    private const int REDIRECT_COOKIE_SECONDS = 10;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private array $headers = [],
        private string $hsts = '',
        private bool $forceHttps = false,
        private string $appUrl = '',
    ) {
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public static function fromConfig(array $appConfig): self
    {
        $security = \is_array($appConfig['security'] ?? null) ? $appConfig['security'] : [];
        $isOn = $security !== [] && !empty($security['on']);
        $headers = [
            'X-Frame-Options' => $security['frameOptions'] ?? '',
            'X-Content-Type-Options' => $security['contentTypeOptions'] ?? '',
            'Referrer-Policy' => $security['referrerPolicy'] ?? '',
            'Permissions-Policy' => $security['permissionsPolicy'] ?? '',
            'Content-Security-Policy' => $security['csp'] ?? '',
            'Content-Security-Policy-Report-Only' => $security['cspReportOnly'] ?? '',
        ];

        return new self(
            headers: $isOn ? \array_filter(\array_map(self::text(...), $headers), static fn(string $value): bool => $value !== '') : [],
            hsts: $isOn ? self::text($security['hsts'] ?? '') : '',
            forceHttps: (bool) \filter_var($appConfig['forceHttps'] ?? false, \FILTER_VALIDATE_BOOL),
            appUrl: self::text($appConfig['uri'] ?? ''),
        );
    }

    /**
     * PHP adds its version to every answer (`expose_php`). It is removed first, so also pages of errors at the start do not have it.
     */
    public static function hidePhpVersion(): void
    {
        if (!\headers_sent() && \array_any(\headers_list(), static fn(string $header): bool => \stripos($header, 'X-Powered-By: PHP/') === 0)) {
            \header_remove('X-Powered-By');
        }
    }

    /**
     * Called before the controller, so a controller may replace any of these headers.
     */
    public function addHeaders(Request $request, Response $response): void
    {
        foreach ($this->headers as $name => $value) {
            $response->setHeader($name, $value);
        }

        if ($this->hsts !== '' && $request->isSecure() && !self::isLocalHost(self::hostOf($request))) {
            $response->setHeader('Strict-Transport-Security', $this->hsts);
        }
    }

    /**
     * Returns the HTTPS address the visitor should be sent to, or null when the request may be served.
     *
     * Only pages opened under the host of `APP_URL` are moved, and only when that address starts with `https://`,
     * so local development and internal addresses keep working over HTTP.
     */
    public function httpsAddress(Request $request): ?string
    {
        if (!$this->forceHttps || $request->isSecure() || (!$request->isGet() && !$request->isHead())) {
            return null;
        }

        $target = \parse_url($this->appUrl);
        if (!\is_array($target) || \strtolower($target['scheme'] ?? '') !== 'https' || !isset($target['host'])) {
            return null;
        }
        $host = self::hostOf($request);
        if (\strtolower($target['host']) !== $host || self::isLocalHost($host) || !\str_starts_with($request->getUrl(), '/')) {
            return null;
        }

        $port = isset($target['port']) && $target['port'] !== 443 ? ':' . $target['port'] : '';
        $query = $request->getQueryString();

        return 'https://' . $target['host'] . $port . $request->getUrl() . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Tells that the visitor already uses HTTPS and only a proxy missing in `APP_TRUSTED_PROXIES` hides it.
     * Another redirect would never end.
     */
    public function isHttpsHiddenByProxy(Request $request): bool
    {
        return \strtolower(\trim((string) $request->getHeader('X-Forwarded-Proto'))) === 'https'
            || $request->getCookie(self::REDIRECT_COOKIE) !== null;
    }

    public function redirect(Response $response, string $address): void
    {
        $response->setCookie(self::REDIRECT_COOKIE, '1', \time() + self::REDIRECT_COOKIE_SECONDS, secure: false);
        $response->setHeader('Cache-Control', 'no-store');
        $response->redirectExternal($address, 302);
    }

    private static function hostOf(Request $request): string
    {
        return \strtolower((string) \preg_replace('/:\d+$/', '', \trim((string) $request->getHeader('Host'))));
    }

    /**
     * A browser remembers HSTS for a year, which would break other programs of a developer working on `localhost`.
     */
    private static function isLocalHost(string $host): bool
    {
        return !\str_contains($host, '.')
            || \filter_var(\trim($host, '[]'), \FILTER_VALIDATE_IP) !== false
            || \preg_match('/\.(?:localhost|local|test|lan|home\.arpa)$/D', $host) === 1;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? \trim((string) $value) : '';
    }
}
