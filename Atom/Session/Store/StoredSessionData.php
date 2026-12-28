<?php

declare(strict_types=1);

namespace Atom\Session\Store;

use Atom\Config\Settings;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Values of one stored session together with the time when they expire.
 */
final readonly class StoredSessionData
{
    /** Creating any other object from stored data could run code chosen by whoever can write to the storage. */
    private const array ALLOWED_CLASSES = [DateTimeImmutable::class, DateTime::class, DateTimeZone::class, DateInterval::class];

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(
        #[SensitiveParameter]
        public array $values,
        public int $expiresAt,
    ) {
    }

    /**
     * @param array<string, mixed> $changed
     * @param list<string> $removed
     */
    public static function merge(
        #[SensitiveParameter]
        ?self $current,
        #[SensitiveParameter]
        array $changed,
        array $removed,
        int $ttlSeconds,
    ): self {
        $values = $current->values ?? [];
        foreach ($changed as $name => $value) {
            $values[$name] = $value;
        }
        foreach ($removed as $name) {
            unset($values[$name]);
        }

        return new self($values, \time() + \max(1, $ttlSeconds));
    }

    /**
     * @throws InvalidArgumentException When a value contains an object that could not be read back
     */
    public function encode(): string
    {
        self::assertStorable($this->values);

        return \serialize(['expires' => $this->expiresAt, 'values' => $this->values]);
    }

    public static function decode(#[SensitiveParameter] string $raw): ?self
    {
        if ($raw === '') {
            return null;
        }

        \set_error_handler(static fn(): bool => true);
        try {
            $decoded = \unserialize($raw, ['allowed_classes' => self::ALLOWED_CLASSES]);
        } finally {
            \restore_error_handler();
        }

        if (!\is_array($decoded) || !\is_array($decoded['values'] ?? null) || !\is_int($decoded['expires'] ?? null)) {
            return null;
        }

        return $decoded['expires'] > \time() ? new self(Settings::of($decoded['values'])->all(), $decoded['expires']) : null;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function assertStorable(#[SensitiveParameter] array $values): void
    {
        \array_walk_recursive($values, static function (mixed $value): void {
            if (\is_object($value) && !\in_array($value::class, self::ALLOWED_CLASSES, true)) {
                throw new InvalidArgumentException(
                    'An object of ' . $value::class . ' cannot be kept in the session. Store its identifier or an array.',
                );
            }
        });
    }
}
