<?php

declare(strict_types=1);

namespace Atom\HttpClient;

use Uri\WhatWg\Url;

/**
 * Remembers cookies between requests of one conversation (`$http->withCookieJar(new CookieJar())`).
 *
 * Keep one jar per user or task: whoever shares the jar shares the session on the other site.
 */
final class CookieJar
{
    private const int MAX_COOKIES = 1000;
    private const int MAX_COOKIE_BYTES = 8192;

    /** @var array<string, array{name: string, value: string, domain: string, path: string, secure: bool, hostOnly: bool, expires: int|null}> */
    private array $cookies = [];

    /**
     * Stores the `Set-Cookie` lines of a response received from `$url`.
     *
     * @param list<string> $lines
     */
    public function store(string $url, array $lines): void
    {
        $parsed = Url::parse($url);
        if ($parsed === null) {
            return;
        }
        $host = (string) $parsed->getAsciiHost();

        foreach ($lines as $line) {
            if (\strlen($line) > self::MAX_COOKIE_BYTES) {
                continue;
            }

            $parts = \explode(';', $line);
            [$name, $value] = \explode('=', (string) \array_shift($parts), 2) + [1 => ''];
            $name = \trim($name);
            if ($name === '') {
                continue;
            }

            $attributes = [];
            foreach ($parts as $part) {
                [$key, $content] = \explode('=', $part, 2) + [1 => ''];
                $attributes[\strtolower(\trim($key))] = \trim($content);
            }

            $domain = \ltrim(\strtolower($attributes['domain'] ?? ''), '.');
            $hostOnly = $domain === '' || $domain === $host;
            if (!$hostOnly && (!\str_contains($domain, '.') || !\str_ends_with($host, '.' . $domain) || \filter_var($host, \FILTER_VALIDATE_IP) !== false)) {
                continue; // A site may set cookies only for itself and its parent domains
            }

            $secure = \array_key_exists('secure', $attributes);
            if ($secure && $parsed->getScheme() !== 'https') {
                continue;
            }

            $path = $attributes['path'] ?? '';
            if ($path === '' || $path[0] !== '/') {
                $path = \substr($parsed->getPath(), 0, (int) \strrpos($parsed->getPath(), '/')) ?: '/';
            }

            $expires = null;
            if (\is_numeric($attributes['max-age'] ?? null)) {
                $expires = \time() + (int) $attributes['max-age'];
            } elseif (($timestamp = \strtotime($attributes['expires'] ?? '')) !== false) {
                $expires = $timestamp;
            }

            $id = ($domain !== '' ? $domain : $host) . "\0" . $path . "\0" . $name;
            unset($this->cookies[$id]);
            if ($expires !== null && $expires <= \time()) {
                continue;
            }

            $this->cookies[$id] = [
                'name' => $name,
                'value' => \trim($value),
                'domain' => $domain !== '' ? $domain : $host,
                'path' => $path,
                'secure' => $secure,
                'hostOnly' => $domain === '',
                'expires' => $expires,
            ];
            if (\count($this->cookies) > self::MAX_COOKIES) {
                \array_shift($this->cookies);
            }
        }
    }

    /**
     * Cookies which belong to `$url`.
     *
     * @return array<string, string>
     */
    public function for(string $url): array
    {
        $parsed = Url::parse($url);
        if ($parsed === null) {
            return [];
        }

        $host = (string) $parsed->getAsciiHost();
        $path = $parsed->getPath() ?: '/';
        $now = \time();
        $matching = [];

        foreach ($this->cookies as $cookie) {
            $domainMatches = $host === $cookie['domain']
                || (!$cookie['hostOnly'] && \str_ends_with($host, '.' . $cookie['domain']));
            $pathMatches = $path === $cookie['path']
                || \str_starts_with($path, \rtrim($cookie['path'], '/') . '/');

            if (
                $domainMatches
                && $pathMatches
                && (!$cookie['secure'] || $parsed->getScheme() === 'https')
                && ($cookie['expires'] === null || $cookie['expires'] > $now)
            ) {
                $matching[] = $cookie;
            }
        }

        // The cookie of the more specific path wins.
        \usort($matching, static fn(array $a, array $b): int => \strlen($a['path']) <=> \strlen($b['path']));

        return \array_column($matching, 'value', 'name');
    }

    /**
     * @return list<array{name: string, value: string, domain: string, path: string, secure: bool, hostOnly: bool, expires: int|null}>
     */
    public function toArray(): array
    {
        return \array_values($this->cookies);
    }

    /**
     * Restores a jar saved with `toArray()`, for example from the session.
     *
     * @param list<array{name: string, value: string, domain: string, path: string, secure: bool, hostOnly: bool, expires: int|null}> $cookies
     */
    public static function fromArray(#[\SensitiveParameter] array $cookies): self
    {
        $jar = new self();
        foreach ($cookies as $cookie) {
            $jar->cookies[$cookie['domain'] . "\0" . $cookie['path'] . "\0" . $cookie['name']] = $cookie;
        }

        return $jar;
    }

    public function clear(): void
    {
        $this->cookies = [];
    }
}
