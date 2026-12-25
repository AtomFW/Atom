<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\Session\Session;
use SensitiveParameter;

/**
 * Refuses requests that change something and were sent by a page of another site (CSRF).
 *
 * The browser itself tells where the request comes from (`Sec-Fetch-Site`, `Origin`, `Referer`), and a page cannot fake
 * these headers. The hidden form field written by `Form::begin()` is needed only when a browser sends none of them.
 * Programs without a session cookie, such as other servers and command line tools, are not affected.
 */
final readonly class CsrfGuard
{
    public const string FIELD = '_csrf';
    public const string HEADER = 'X-CSRF-Token';

    private const string SESSION_KEY = '_csrf_token';
    private const array SAFE_METHODS = ['get', 'head', 'options', 'trace'];

    /**
     * @param list<string> $trustedOrigins Other sites that may send forms here, such as `https://panel.example.com`
     * @param list<string> $exceptPaths    Paths that accept requests from any site; `*` matches any text
     */
    public function __construct(
        private bool $enabled = true,
        private int $ttlSeconds = 7200,
        private array $trustedOrigins = [],
        private array $exceptPaths = [],
        private string $appUrl = '',
        private string $sessionCookie = 'ATOM_SESSION',
        private string $apiKeyHeader = 'X-API-Key',
    ) {}

    /**
     * @param array<string, mixed> $appConfig
     * @param array<string, mixed> $sessionConfig
     * @param array<string, mixed> $atpiConfig
     */
    public static function fromConfig(array $appConfig, array $sessionConfig = [], array $atpiConfig = []): self
    {
        $security = \is_array($appConfig['security'] ?? null) ? $appConfig['security'] : [];
        $csrf = \is_array($security['csrf'] ?? null) ? $security['csrf'] : [];
        $auth = \is_array($atpiConfig['auth'] ?? null) ? $atpiConfig['auth'] : [];

        return new self(
            enabled: (bool) ($csrf['on'] ?? true),
            ttlSeconds: \clamp((int) ($csrf['ttlSeconds'] ?? 7200), 60, 604_800),
            trustedOrigins: self::list($csrf['trustedOrigins'] ?? []),
            exceptPaths: self::list($csrf['except'] ?? []),
            appUrl: (string) ($appConfig['uri'] ?? ''),
            sessionCookie: (string) ($sessionConfig['sessionName'] ?? 'ATOM_SESSION'),
            apiKeyHeader: (string) ($auth['apiKeyHeader'] ?? 'X-API-Key'),
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Returns the token of the visitor and extends its validity.
     */
    public function token(Session $session): string
    {
        $stored = $this->storedToken($session);
        $token = $stored !== '' ? $stored : \bin2hex(\random_bytes(32));
        $session->set(self::SESSION_KEY, ['value' => $token, 'expiresAt' => \time() + $this->ttlSeconds]);

        return $token;
    }

    /**
     * @param string $corsOrigin      Origin allowed to call this route from a browser (`*` for any), empty when there is none
     * @param bool   $corsCredentials Whether that origin may also use the session of the visitor
     *
     * @throws ForbiddenException
     */
    public function enforce(Request $request, ?Session $session, string $corsOrigin = '', bool $corsCredentials = false): void
    {
        if (!$this->enabled || $this->allows($request, $session, $corsOrigin, $corsCredentials)) {
            return;
        }

        throw new ForbiddenException('The request was refused, because it was not sent from a page of this site. Reload the page and try again.');
    }

    private function allows(Request $request, ?Session $session, string $corsOrigin, bool $corsCredentials): bool
    {
        if (\in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return true;
        }

        // A page of another site cannot add these headers without the consent of this server (CORS).
        if ($request->getBearerToken() !== null || $request->getHeader($this->apiKeyHeader) !== null) {
            return true;
        }

        return $this->comesFromThisSite($request, $corsOrigin, $corsCredentials)
            || $this->isExcepted($request->getPath())
            || $this->hasValidToken($request, $session);
    }

    private function comesFromThisSite(Request $request, string $corsOrigin, bool $corsCredentials): bool
    {
        $site = \strtolower(\trim((string) $request->getHeader('Sec-Fetch-Site')));
        if ($site === 'same-origin' || $site === 'none') {
            return true;
        }

        $source = \trim((string) ($request->getHeader('Origin') ?? $request->getHeader('Referer')));
        $hasSession = $request->getCookie($this->sessionCookie) !== null;
        if ($source === '' && $site === '') {
            return !$hasSession;
        }

        $origin = self::origin($source);
        if ($origin === null) {
            return false;
        }
        if (\in_array($origin, \array_map(self::origin(...), [...$this->trustedOrigins, $this->appUrl]), true)) {
            return true;
        }

        $mode = \strtolower(\trim((string) $request->getHeader('Sec-Fetch-Mode')));
        $isCorsCall = ($mode === 'cors' || $mode === '') && ($corsOrigin === '*' || self::origin($corsOrigin) === $origin);
        if ($isCorsCall && (!$hasSession || $corsCredentials)) {
            return true;
        }

        return $site === '' && self::isSameHost($origin, $request);
    }

    /**
     * A trusted proxy may drop the port from the `Host` header, so then the port is not compared.
     */
    private static function isSameHost(string $origin, Request $request): bool
    {
        [$scheme] = \explode('://', $origin, 2);
        $isProxied = $request->isFromTrustedProxy();
        $hosts = [(string) $request->getHeader('Host')];
        if ($isProxied) {
            $hosts[] = \explode(',', (string) $request->getHeader('X-Forwarded-Host'))[0];
        }

        return \array_any(\array_map(\trim(...), $hosts), static function (string $host) use ($scheme, $origin, $isProxied): bool {
            if ($host === '') {
                return false;
            }

            $expected = self::origin($scheme . '://' . $host);
            $withoutPort = (string) \preg_replace('/:\d+$/', '', $origin);

            return $expected === $origin || ($isProxied && $expected === $withoutPort);
        });
    }

    private function isExcepted(string $path): bool
    {
        return \array_any($this->exceptPaths, static function (string $pattern) use ($path): bool {
            $regex = '#^' . \str_replace('\*', '.*', \preg_quote($pattern, '#')) . '$#D';

            return \preg_match($regex, $path) === 1;
        });
    }

    private function hasValidToken(Request $request, ?Session $session): bool
    {
        $given = $request->getHeader(self::HEADER) ?? ($request->getBody()[self::FIELD] ?? null);
        if (!\is_string($given) || $given === '' || $session === null) {
            return false;
        }

        $stored = $this->storedToken($session);

        return $stored !== '' && \hash_equals($stored, $given);
    }

    private function storedToken(Session $session): string
    {
        $stored = $session->get(self::SESSION_KEY);
        if (!\is_array($stored) || !\is_string($stored['value'] ?? null) || (int) ($stored['expiresAt'] ?? 0) <= \time()) {
            return '';
        }

        return $stored['value'];
    }

    /**
     * Returns `scheme://host[:port]` without the default port, or null for an address of another kind.
     */
    private static function origin(string $address): ?string
    {
        $parts = \parse_url(\trim($address));
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = \strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $isDefaultPort = $port === null || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);

        return $scheme . '://' . \strtolower($parts['host']) . ($isDefaultPort ? '' : ':' . $port);
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        $items = \is_array($value) ? $value : \explode(',', \is_scalar($value) ? (string) $value : '');

        return \array_values(\array_filter(\array_map(
            static fn(mixed $item): string => \is_scalar($item) ? \trim((string) $item) : '',
            $items,
        ), static fn(string $item): bool => $item !== ''));
    }
}
