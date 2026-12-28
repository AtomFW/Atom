<?php

declare(strict_types=1);

namespace Atom\Modules\WebPush;

use Atom\Config\Settings;
use Atom\HttpClient\Exception\BlockedUrlException;
use Atom\HttpClient\UrlGuard;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Uri\WhatWg\Url;

/**
 * Keeps the browsers that agreed to receive Web Push messages, separately for every signed-in user, in one JSON file.
 *
 * The browser supplies the address the server will connect to, so only HTTPS addresses outside the internal network
 * are accepted, and the number of entries is limited.
 */
final readonly class PushSubscriptionStore
{
    private const int MAX_ENDPOINT_BYTES = 2048;

    public function __construct(
        private string $file,
        private int $maxPerOwner = 10,
        private int $maxTotal = 10_000,
        private UrlGuard $guard = new UrlGuard(true, []),
    ) {
    }

    /**
     * Stores the subscription sent by a browser. The oldest entry of the same user makes room for a new one.
     *
     * @param array<array-key, mixed> $subscription Result of `PushSubscription.toJSON()`
     * @throws InvalidArgumentException When the subscription is not usable or its address is not allowed
     */
    public function add(string $owner, #[SensitiveParameter] array $subscription): void
    {
        $entry = ['owner' => $owner, ...$this->validated($subscription)];

        $this->update(function (array $entries) use ($entry, $owner): array {
            $entries = \array_values(\array_filter(
                $entries,
                static fn(array $known): bool => ($known['endpoint'] ?? null) !== $entry['endpoint'],
            ));
            $own = \array_keys(\array_filter($entries, static fn(array $known): bool => ($known['owner'] ?? null) === $owner));
            foreach (\array_slice($own, 0, \max(0, \count($own) - $this->maxPerOwner + 1)) as $index) {
                unset($entries[$index]);
            }

            if (\count($entries) >= $this->maxTotal) {
                throw new InvalidArgumentException('The list of subscriptions is full.');
            }

            return [...$entries, $entry];
        });
    }

    /**
     * Returns the browsers of one user, ready for `WebPushAdapter::subscription()`.
     *
     * @return list<array{endpoint: string, keys: array{p256dh: string, auth: string}}>
     */
    public function ofOwner(string $owner): array
    {
        $found = [];
        foreach ($this->read() as $entry) {
            if (($entry['owner'] ?? null) !== $owner) {
                continue;
            }

            try {
                $found[] = $this->validated($entry);
            } catch (InvalidArgumentException) {
                continue; // The rules may have changed since the entry was stored.
            }
        }

        return $found;
    }

    public function removeEndpoint(string $endpoint): void
    {
        $this->update(static fn(array $entries): array => \array_values(\array_filter(
            $entries,
            static fn(array $entry): bool => ($entry['endpoint'] ?? null) !== $endpoint,
        )));
    }

    /**
     * @param array<array-key, mixed> $subscription
     * @return array{endpoint: string, keys: array{p256dh: string, auth: string}}
     */
    private function validated(#[SensitiveParameter] array $subscription): array
    {
        $endpoint = $subscription['endpoint'] ?? null;
        $keys = \is_array($subscription['keys'] ?? null) ? $subscription['keys'] : [];
        $p256dh = $keys['p256dh'] ?? null;
        $auth = $keys['auth'] ?? null;

        $url = \is_string($endpoint) && \strlen($endpoint) <= self::MAX_ENDPOINT_BYTES ? Url::parse($endpoint) : null;
        if (!\is_string($endpoint) || $url === null || $url->getScheme() !== 'https' || $url->getUsername() !== null) {
            throw new InvalidArgumentException('The address of the push service must use HTTPS.');
        }
        if (!self::isKey($p256dh, 65) || !self::isKey($auth, 16)) {
            throw new InvalidArgumentException('The keys of the subscription are invalid.');
        }

        try {
            $this->guard->checkUrl($endpoint);
        } catch (BlockedUrlException) {
            throw new InvalidArgumentException('The address of the push service is not allowed.');
        }

        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => $p256dh, 'auth' => $auth]];
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private static function isKey(#[SensitiveParameter] mixed $value, int $bytes): bool
    {
        if (!\is_string($value) || \preg_match('#^[A-Za-z0-9_+/-]{1,200}={0,2}$#', $value) !== 1) {
            return false;
        }

        $decoded = \base64_decode(\strtr(\rtrim($value, '='), '-_', '+/'), true);

        return $decoded !== false && \strlen($decoded) === $bytes;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(): array
    {
        $raw = \is_file($this->file) ? \file_get_contents($this->file) : false;

        return self::decode($raw === false ? '' : $raw);
    }

    /**
     * Changes the list while no other process can read or write it.
     *
     * @param callable(list<array<string, mixed>>): array<int, array<string, mixed>> $change
     */
    private function update(callable $change): void
    {
        $directory = \dirname($this->file);
        if (!\is_dir($directory) && !\mkdir($directory, 0750, true) && !\is_dir($directory)) {
            throw new RuntimeException('The directory of push subscriptions could not be created.');
        }

        $handle = \fopen($this->file, 'c+b');
        if ($handle === false || !\flock($handle, \LOCK_EX)) {
            throw new RuntimeException('The list of push subscriptions could not be opened.');
        }

        try {
            $entries = $change(self::decode((string) \stream_get_contents($handle)));
            $json = \json_encode(\array_values($entries), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
            \ftruncate($handle, 0);
            \rewind($handle);
            \fwrite($handle, $json);
            \fflush($handle);
        } finally {
            \flock($handle, \LOCK_UN);
            \fclose($handle);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function decode(string $raw): array
    {
        $decoded = \json_decode($raw, true);

        return \is_array($decoded)
            ? \array_map(static fn(array $entry): array => Settings::of($entry)->all(), \array_values(\array_filter($decoded, \is_array(...))))
            : [];
    }
}
