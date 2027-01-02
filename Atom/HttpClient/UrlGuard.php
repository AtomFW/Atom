<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Atom\HttpClient\Exception\BlockedUrlException;
use Atom\HttpClient\Exception\ConnectionException;
use Atom\Security\AddressRule;
use Uri\WhatWg\Url;

/**
 * Protection against server-side request forgery (SSRF): an address supplied by a user must not reach
 * the internal network, the loopback interface, or cloud metadata services.
 *
 * The name is checked before connecting, and the real IP address after connecting but before anything is sent,
 * so a domain pointing to an internal address (DNS rebinding) is stopped too. Every redirect is checked again.
 *
 * @internal
 */
final readonly class UrlGuard
{
    /**
     * @param list<string> $allowedPrivateHosts
     */
    public function __construct(private bool $enabled, private array $allowedPrivateHosts)
    {
    }

    /**
     * @throws BlockedUrlException
     */
    public function checkUrl(string $url): void
    {
        $host = self::hostOf($url);
        if (!$this->enabled || $this->isAllowedHost($host)) {
            return;
        }

        $isIp = \filter_var($host, \FILTER_VALIDATE_IP) !== false;
        $isLocalName = $host === 'localhost' || \str_ends_with($host, '.localhost');
        if ($isLocalName || ($isIp && !self::isPublic($host))) {
            throw self::blocked($host);
        }
    }

    /**
     * Whether the connected address has to be verified for this URL.
     */
    public function mustCheckAddress(string $url): bool
    {
        return $this->enabled && !$this->isAllowedHost(self::hostOf($url));
    }

    /**
     * @throws BlockedUrlException
     */
    public function checkAddress(string $url, string $ip): void
    {
        if (!self::isPublic($ip) && !$this->isAllowedHost($ip)) {
            throw self::blocked(self::hostOf($url));
        }
    }

    /**
     * Finds the address of the host and checks it, for cURL that cannot do it while connecting.
     *
     * @throws BlockedUrlException
     * @throws ConnectionException When the name has no address
     */
    public function resolve(string $url): string
    {
        $host = self::hostOf($url);
        $ip = \filter_var($host, \FILTER_VALIDATE_IP) !== false ? $host : self::lookUp($host);
        if ($ip === null) {
            throw new ConnectionException("Could not resolve host: {$host}", \CURLE_COULDNT_RESOLVE_HOST);
        }
        $this->checkAddress($url, $ip);

        return $ip;
    }

    public static function isPublic(string $ip): bool
    {
        if (\filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = (string) \inet_pton($ip);
        if (\strlen($packed) === 4) {
            return \ord($packed[0]) < 224; // Multicast and reserved
        }
        if ($packed[0] === "\xff") {
            return false; // Multicast
        }
        if (\str_starts_with($packed, "\x00\x64\xff\x9b")) {
            // NAT64 carries an IPv4 address in the last four bytes
            return self::isPublic((string) \inet_ntop(\substr($packed, 12)));
        }

        return true;
    }

    private function isAllowedHost(string $host): bool
    {
        return \array_any($this->allowedPrivateHosts, static function (string $rule) use ($host): bool {
            if ($rule === $host) {
                return true;
            }
            if (\str_starts_with($rule, '*.')) {
                return \str_ends_with($host, \substr($rule, 1));
            }

            return \filter_var($host, \FILTER_VALIDATE_IP) !== false && AddressRule::matches($host, $rule);
        });
    }

    private static function lookUp(string $host): ?string
    {
        \set_error_handler(static fn(): bool => true); // A failed DNS query is a warning in PHP
        try {
            $ip = (\gethostbynamel($host) ?: [])[0] ?? null;
            $records = $ip === null ? (\dns_get_record($host, \DNS_AAAA) ?: []) : [];
        } finally {
            \restore_error_handler();
        }

        $ip ??= $records[0]['ipv6'] ?? null;

        return \is_string($ip) ? $ip : null;
    }

    private static function hostOf(string $url): string
    {
        return \strtolower(\rtrim(\trim((string) Url::parse($url)?->getAsciiHost(), '[]'), '.'));
    }

    private static function blocked(string $host): BlockedUrlException
    {
        return new BlockedUrlException(
            "Connection to the private network address of '{$host}' was blocked. If this host is trusted, "
            . 'add it to HTTPCLIENT_ALLOWED_PRIVATE_HOSTS or call allowPrivateNetwork() on the client.',
        );
    }
}
