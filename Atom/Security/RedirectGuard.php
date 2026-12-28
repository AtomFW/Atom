<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Config\Config;
use Atom\Exception\UnsafeRedirectException;

/**
 * Keeps redirects within the application, so a link such as `/login?next=//evil.example` cannot lead a visitor elsewhere.
 *
 * Allowed are paths, the host of `APP_URL` and the hosts from `redirectHosts` in the part `security` of `config/app.php`.
 */
final readonly class RedirectGuard
{
    /**
     * @param list<string> $hosts Allowed hosts in lower case, with a port when it is not the usual one: `pay.example`, `pay.example:8443`
     */
    public function __construct(private array $hosts = [])
    {
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public static function fromConfig(array $appConfig): self
    {
        $security = \is_array($appConfig['security'] ?? null) ? $appConfig['security'] : [];
        $allowed = $security['redirectHosts'] ?? '';
        $hosts = [];
        foreach (\is_string($allowed) ? \explode(',', $allowed) : (array) $allowed as $host) {
            $hosts[] = \is_string($host) ? \strtolower(\trim($host)) : '';
        }
        $uri = $appConfig['uri'] ?? '';
        $hosts[] = \is_string($uri) ? (string) self::hostOf($uri) : '';

        return new self(\array_values(\array_filter($hosts, static fn(string $host): bool => $host !== '')));
    }

    public static function forApplication(): self
    {
        return self::fromConfig(Config::isLoaded('app') ? Config::get('app') : []);
    }

    /**
     * Returns the address without characters that would split the header.
     *
     * @throws UnsafeRedirectException When the address leads outside the application
     */
    public function check(string $address): string
    {
        $address = self::clean($address);

        return $this->allows($address) ? $address : throw new UnsafeRedirectException($address);
    }

    /**
     * For addresses of other sites, which the application chose itself. Refuses only what is not an HTTP address.
     *
     * @throws UnsafeRedirectException
     */
    public static function checkExternal(string $address): string
    {
        $address = self::clean($address);

        return self::hostOf($address) !== null ? $address : throw new UnsafeRedirectException($address);
    }

    public function allows(string $address): bool
    {
        // Browsers skip spaces around an address and tabs inside it.
        if (\preg_match('/[\x00-\x1F\x7F]|^\s|\s$/', $address) === 1) {
            return false;
        }
        // They also read `\` as `/`, so `/\evil.example` is another host.
        $path = \substr($address, 0, \strcspn($address, '?#'));
        if (\str_contains($path, '\\')) {
            return false;
        }
        if (!\str_starts_with($path, '//') && \preg_match('/^[^\/]*:/', $path) !== 1) {
            return true;
        }
        $host = self::hostOf(\str_starts_with($address, '//') ? "https:{$address}" : $address);

        return $host !== null && \in_array($host, $this->hosts, true);
    }

    /**
     * Host with a port, when it is not the usual one; null when it is not a full HTTP address.
     */
    private static function hostOf(string $address): ?string
    {
        if (\preg_match('~^https?://[^/\\\\?#\s\x00-\x1F\x7F]+(?:[/?#]|$)~Di', $address) !== 1) {
            return null;
        }
        $parts = \parse_url($address);
        if (!\is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $usualPort = \strtolower($parts['scheme'] ?? '') === 'http' ? 80 : 443;
        $port = $parts['port'] ?? $usualPort;

        return \strtolower($parts['host']) . ($port === $usualPort ? '' : ":{$port}");
    }

    private static function clean(string $address): string
    {
        return \str_replace(["\r", "\n", "\0"], '', $address);
    }
}
