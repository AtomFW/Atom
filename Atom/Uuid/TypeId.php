<?php

declare(strict_types=1);

namespace Atom\Uuid;

use Atom\Uuid\Codec\BaseCodec;
use Atom\Uuid\Contract\UidInterface;
use Atom\Uuid\Exception\InvalidUidException;
use DateTimeImmutable;
use DateTimeInterface;
use Random\Randomizer;
use SortDirection;
use Time\Duration;

/**
 * Type-safe, K-sortable, Stripe/Jetify-compatible prefixed UUIDv7 identifier (`TypeID` v0.3.0).
 *
 * Format: `<prefix>_<26-char lowercase Crockford Base32>` (or `<26-char suffix>` when prefix is `""`),
 * e.g. `user_01h455vb4pex5vsknk084sn02q`.
 */
final readonly class TypeId implements UidInterface
{
    public const int MAX_PREFIX_LENGTH = 63;

    public string $prefix;
    private string $bytes;

    public function __construct(string $prefix, Uuid|string|null $suffixOrUuid = null)
    {
        self::assertValidPrefix($prefix);
        $this->prefix = $prefix;

        if ($suffixOrUuid === null) {
            $this->bytes = Uuid::v7()->toBinary();
            return;
        }

        if ($suffixOrUuid instanceof Uuid) {
            $this->bytes = $suffixOrUuid->toBinary();
            return;
        }

        if (\strlen($suffixOrUuid) === 16) {
            $this->bytes = $suffixOrUuid;
            return;
        }

        $this->bytes = BaseCodec::decodeCrockford128($suffixOrUuid, lenient: false, requireLowercase: true);
    }

    /**
     * Generates a fresh UUIDv7-backed `TypeId` with the given entity `$prefix` (e.g. `'user'`, `'org_member'`).
     */
    public static function generate(
        string $prefix = '',
        ?DateTimeInterface $time = null,
        ?Randomizer $rng = null,
    ): self {
        return self::fromUuid($prefix, Uuid::v7($time, $rng));
    }

    /**
     * Parses a canonical TypeID string (`prefix_01h...`), optionally asserting `$expectedPrefix`.
     */
    public static function fromString(string $typeId, ?string $expectedPrefix = null): self
    {
        $pos = \strrpos($typeId, '_');
        if ($pos === false) {
            $prefix = '';
            $suffix = $typeId;
        } else {
            if ($pos === 0) {
                throw new InvalidUidException('TypeID cannot start with an underscore when prefix is empty.');
            }
            $prefix = \substr($typeId, 0, $pos);
            $suffix = \substr($typeId, $pos + 1);
        }

        if ($expectedPrefix !== null && $prefix !== $expectedPrefix) {
            throw new InvalidUidException("Expected TypeID prefix '{$expectedPrefix}', got '{$prefix}'.");
        }

        self::assertValidPrefix($prefix);
        $bytes = BaseCodec::decodeCrockford128($suffix, lenient: false, requireLowercase: true);

        return new self($prefix, $bytes);
    }

    public static function tryFrom(mixed $value, ?string $expectedPrefix = null): ?self
    {
        if ($value instanceof self) {
            return ($expectedPrefix === null || $value->prefix === $expectedPrefix) ? $value : null;
        }

        if (!\is_string($value) || $value === '') {
            return null;
        }

        try {
            return self::fromString(\trim($value), $expectedPrefix);
        } catch (InvalidUidException) {
            return null;
        }
    }

    public static function fromUuid(string $prefix, Uuid $uuid): self
    {
        return new self($prefix, $uuid->toBinary());
    }

    public static function fromBinary(string $prefix, string $bytes): self
    {
        if (\strlen($bytes) !== 16) {
            throw new InvalidUidException('TypeID binary payload must be exactly 16 bytes.');
        }

        return new self($prefix, $bytes);
    }

    /**
     * Validates a TypeID prefix (`""` or `1..63` lowercase ASCII letters separated by single underscores).
     */
    public static function isValidPrefix(string $prefix): bool
    {
        if ($prefix === '') {
            return true;
        }

        if (\strlen($prefix) > self::MAX_PREFIX_LENGTH) {
            return false;
        }

        return \preg_match('/^[a-z]+(?:_[a-z]+)*$/', $prefix) === 1;
    }

    /**
     * Validates a full TypeID string, optionally asserting `$expectedPrefix`.
     */
    public static function isValid(string $typeId, ?string $expectedPrefix = null): bool
    {
        return self::tryFrom($typeId, $expectedPrefix) !== null;
    }

    #[\Override]
    public static function fromDatabase(mixed $value): static
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value instanceof Uuid) {
            return self::fromUuid('', $value);
        }

        if (\is_string($value)) {
            if (\strlen($value) === 16) {
                return self::fromBinary('', $value);
            }

            return self::fromString(\trim($value));
        }

        throw new InvalidUidException('Cannot hydrate TypeId from value of type ' . \get_debug_type($value));
    }

    #[\Override]
    public static function fromForm(mixed $value): static
    {
        return self::fromDatabase($value);
    }

    #[\Override]
    public function toDatabase(): string
    {
        return $this->toString();
    }

    public function getPrefix(): string
    {
        return $this->prefix;
    }

    public function getSuffix(): string
    {
        return BaseCodec::encodeCrockford128($this->bytes, lowercase: true);
    }

    public function hasPrefix(string $expectedPrefix): bool
    {
        return $this->prefix === $expectedPrefix;
    }

    /**
     * Returns a new `TypeId` carrying the exact same 128-bit payload under `$newPrefix`.
     */
    public function withPrefix(string $newPrefix): self
    {
        return new self($newPrefix, $this->bytes);
    }

    public function toUuid(): Uuid
    {
        return Uuid::fromBinary($this->bytes);
    }

    public function toUlid(): Ulid
    {
        return Ulid::fromBinary($this->bytes);
    }

    #[\Override]
    public function toBinary(): string
    {
        return $this->bytes;
    }

    #[\Override]
    public function toHex(bool $prefixed = false): string
    {
        return ($prefixed ? '0x' : '') . \bin2hex($this->bytes);
    }

    #[\Override]
    public function toString(): string
    {
        $suffix = $this->getSuffix();

        return $this->prefix === '' ? $suffix : "{$this->prefix}_{$suffix}";
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->toString();
    }

    #[\Override]
    public function jsonSerialize(): string
    {
        return $this->toString();
    }

    #[\Override]
    public function getTimestampMs(): ?int
    {
        return $this->toUuid()->getTimestampMs();
    }

    #[\Override]
    public function getDateTime(): ?DateTimeImmutable
    {
        return $this->toUuid()->getDateTime();
    }

    #[\Override]
    public function age(?DateTimeInterface $now = null): ?Duration
    {
        return $this->toUuid()->age($now);
    }

    #[\Override]
    public function equals(mixed $other): bool
    {
        if ($other instanceof self) {
            return $this->prefix === $other->prefix && \hash_equals($this->bytes, $other->bytes);
        }

        if (\is_string($other)) {
            $parsed = self::tryFrom($other);
            return $parsed !== null && $this->prefix === $parsed->prefix && \hash_equals($this->bytes, $parsed->bytes);
        }

        return false;
    }

    public function compare(self $other): int
    {
        $prefixCmp = $this->prefix <=> $other->prefix;

        return $prefixCmp !== 0 ? $prefixCmp : ($this->bytes <=> $other->bytes);
    }

    /**
     * Sorts a collection of `TypeId` instances using PHP 8.6 `\SortDirection`.
     *
     * @param iterable<self> $items
     * @return list<self>
     */
    public static function sort(iterable $items, SortDirection $direction = SortDirection::Ascending): array
    {
        $list = [];
        foreach ($items as $item) {
            $list[] = $item;
        }

        \usort(
            $list,
            $direction === SortDirection::Ascending
                ? static fn(self $a, self $b): int => $a->compare($b)
                : static fn(self $a, self $b): int => $b->compare($a),
        );

        return $list;
    }

    private static function assertValidPrefix(string $prefix): void
    {
        if (!self::isValidPrefix($prefix)) {
            throw new InvalidUidException(
                "Invalid TypeID prefix '{$prefix}': must be empty or 1..63 lowercase ASCII letters with single underscores.",
            );
        }
    }
}
