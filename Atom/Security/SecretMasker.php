<?php

declare(strict_types=1);

namespace Atom\Security;

use Random\Engine\Secure;
use Random\Randomizer;
use SensitiveParameter;
use Uri\Rfc3986\Uri;

/**
 * Stateless, coroutine-safe masker for secrets (passwords, tokens, API keys, DSN credentials) in logs and dumps.
 *
 * Masking format: the first characters stay visible for operator control (at most {@see self::VISIBLE_PREFIX},
 * never more than half of a very short secret), the remainder is replaced with {@see self::MASK_CHAR} and cut
 * at a cryptographically random point around half of the hidden remainder, never revealing the real length.
 *
 * Example: `SuperSecretPassword123` -> `Supe**********` (mask length varies between calls).
 */
final readonly class SecretMasker
{
    public const int VISIBLE_PREFIX = 4;
    public const string MASK_CHAR = '*';
    public const int MIN_MASK_LENGTH = 3;

    /**
     * Lower-case key fragments that mark a value as sensitive.
     *
     * @var list<string>
     */
    private const array SENSITIVE_KEY_FRAGMENTS = [
        'pass',
        'secret',
        'key',
        'token',
        'auth',
        'credential',
        'bearer',
        'cookie',
        'signature',
        'dsn',
        'url',
    ];

    /**
     * Keys whose values are URIs/DSNs: only the userinfo password is masked when present.
     *
     * @var list<string>
     */
    private const array URI_KEY_FRAGMENTS = ['dsn', 'url'];

    private const int MAX_DEPTH = 16;

    public function __construct(
        private Randomizer $randomizer = new Randomizer(new Secure()),
    ) {
    }

    /**
     * Masks a single secret value.
     */
    public function mask(#[SensitiveParameter] string $secret): string
    {
        $length = \mb_strlen($secret);
        if ($length === 0) {
            return '';
        }

        $visible = \min(self::VISIBLE_PREFIX, \intdiv($length, 2));
        $hidden = $length - $visible;

        // Cut the masked remainder at a random point around half ([1/3, 2/3] of $hidden), never revealing real length.
        $minHalf = \max(1, \intdiv($hidden, 3));
        $maxHalf = \max($minHalf, \intdiv($hidden * 2, 3));
        $maskLength = \max(
            self::MIN_MASK_LENGTH,
            $this->randomizer->getInt($minHalf, $maxHalf),
        );

        return \mb_substr($secret, 0, $visible) . \str_repeat(self::MASK_CHAR, $maskLength);
    }

    /**
     * Masks only the password part of a URI/DSN (`smtp://user:pass@host` -> `smtp://user:pa***@host`).
     * Values that are not URIs with credentials are returned unchanged.
     */
    public function maskUri(#[SensitiveParameter] string $uri): string
    {
        if (!\str_contains($uri, '://') || !\str_contains($uri, '@')) {
            return $uri;
        }

        try {
            $parsed = Uri::parse($uri);
            $password = $parsed?->getRawPassword();
            if ($parsed === null || $password === null || $password === '') {
                return $uri;
            }

            return $parsed
                ->withUserInfo(($parsed->getRawUsername() ?? '') . ':' . $this->mask($password))
                ->toRawString();
        } catch (\Throwable) {
            return $this->mask($uri);
        }
    }

    /**
     * Recursively masks every scalar stored under a sensitive key and every credential embedded in URIs.
     *
     * Booleans and nulls are kept (e.g. `smtpAuth => true`), objects are replaced with their type name,
     * so the result is always safe to log and to `var_export`.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public function maskArray(#[SensitiveParameter] array $data): array
    {
        return $this->maskLevel($data, false, 0);
    }

    public function isSensitiveKey(string|int $key): bool
    {
        $lower = \strtolower((string) $key);

        return \array_any(self::SENSITIVE_KEY_FRAGMENTS, static fn(string $fragment): bool => \str_contains($lower, $fragment));
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function maskLevel(#[SensitiveParameter] array $data, bool $forceMask, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['[MAX_DEPTH]'];
        }

        $out = [];
        foreach ($data as $key => $value) {
            $sensitive = $forceMask || $this->isSensitiveKey($key);
            $out[$key] = match (true) {
                \is_array($value) => $this->maskLevel($value, $sensitive, $depth + 1),
                \is_bool($value), $value === null => $value,
                \is_object($value) => '[' . \get_debug_type($value) . ']',
                \is_string($value) => $this->maskString((string) $key, $value, $sensitive),
                default => $sensitive ? $this->mask(\is_scalar($value) ? (string) $value : \get_debug_type($value)) : $value,
            };
        }

        return $out;
    }

    private function maskString(string $key, #[SensitiveParameter] string $value, bool $sensitive): string
    {
        $lower = \strtolower($key);
        $isUriKey = \array_any(self::URI_KEY_FRAGMENTS, static fn(string $fragment): bool => \str_contains($lower, $fragment));

        if ($isUriKey || !$sensitive) {
            // URIs: mask only embedded credentials; plain values under non-sensitive keys stay readable.
            return $this->maskUri($value);
        }

        return $this->mask($value);
    }
}
