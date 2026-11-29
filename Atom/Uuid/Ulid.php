<?php

declare(strict_types=1);

namespace Atom\Uuid;

use Atom\Uuid\Codec\BaseCodec;
use Atom\Uuid\Contract\Binary128UidInterface;
use Atom\Uuid\Contract\UidInterface;
use Atom\Uuid\Exception\InvalidUidException;
use DateTimeImmutable;
use DateTimeInterface;
use Random\Engine\Secure;
use Random\Randomizer;
use SortDirection;
use Time\Duration;

/**
 * Native Atom 128-bit Universally Unique Lexicographically Sortable Identifier (`ULID`).
 *
 * Layout:
 * - 48-bit big-endian Unix timestamp in milliseconds (`bytes[0..5]`, 10 Crockford Base32 chars)
 * - 80-bit cryptographically secure randomness (`bytes[6..15]`, 16 Crockford Base32 chars)
 */
final readonly class Ulid implements Binary128UidInterface
{
    public const string NIL = '00000000000000000000000000';
    public const string MAX = '7ZZZZZZZZZZZZZZZZZZZZZZZZZ';

    private string $bytes;

    public function __construct(?string $ulid = null)
    {
        if ($ulid === null) {
            $this->bytes = self::generateBytes(null, null);
            return;
        }

        $this->bytes = BaseCodec::decodeCrockford128($ulid, lenient: false);
    }

    /**
     * Generates a fresh 128-bit ULID for `$time` (or current wall-clock time when `null`).
     */
    public static function generate(?DateTimeInterface $time = null, ?Randomizer $rng = null): self
    {
        return self::fromBinary(self::generateBytes($time, $rng));
    }

    public static function fromString(string $ulid, bool $lenientCrockford = false): self
    {
        return self::fromBinary(BaseCodec::decodeCrockford128($ulid, lenient: $lenientCrockford));
    }

    public static function tryFrom(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value instanceof Binary128UidInterface) {
            return self::fromBinary($value->toBinary());
        }

        if (!\is_string($value) || $value === '') {
            return null;
        }

        try {
            return \strlen($value) === 16 ? self::fromBinary($value) : new self(\trim($value));
        } catch (InvalidUidException) {
            return null;
        }
    }

    public static function fromBinary(string $bytes): self
    {
        if (\strlen($bytes) !== 16) {
            throw new InvalidUidException('Binary ULID must be exactly 16 bytes, got ' . \strlen($bytes) . '.');
        }

        return new self(BaseCodec::encodeCrockford128($bytes, lowercase: false));
    }

    public static function fromUuid(Uuid|string $uuid): self
    {
        $instance = $uuid instanceof Uuid ? $uuid : new Uuid($uuid);

        return self::fromBinary($instance->toBinary());
    }

    public static function nil(): self
    {
        return self::fromBinary(\str_repeat("\x00", 16));
    }

    public static function max(): self
    {
        return self::fromBinary(\str_repeat("\xFF", 16));
    }

    /**
     * Returns the lowest possible ULID for `$time` (all 80 random bits zeroed).
     */
    public static function minForTime(DateTimeInterface|int $time): self
    {
        $ms = Uuid::resolveTimestampInputMs($time);

        return self::fromBinary(Uuid::encode48BitInt($ms) . \str_repeat("\x00", 10));
    }

    /**
     * Returns the highest possible ULID for `$time` (all 80 random bits set to `1`).
     */
    public static function maxForTime(DateTimeInterface|int $time): self
    {
        $ms = Uuid::resolveTimestampInputMs($time);

        return self::fromBinary(Uuid::encode48BitInt($ms) . \str_repeat("\xFF", 10));
    }

    /**
     * Builds an inclusive `[min, max]` ULID pair for SQL range queries.
     *
     * @return array{min: self, max: self}
     */
    public static function range(DateTimeInterface|int $from, DateTimeInterface|int $to): array
    {
        $msFrom = Uuid::resolveTimestampInputMs($from);
        $msTo = Uuid::resolveTimestampInputMs($to);

        if ($msFrom > $msTo) {
            [$msFrom, $msTo] = [$msTo, $msFrom];
        }

        return [
            'min' => self::minForTime($msFrom),
            'max' => self::maxForTime($msTo),
        ];
    }

    /**
     * Validates a 26-character Crockford Base32 ULID string (`0-7` first char, case-insensitive).
     */
    public static function isValid(string $ulid): bool
    {
        return \strlen($ulid) === 26
            && \preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i', $ulid) === 1;
    }

    /**
     * Monotonically increments the 80-bit random component by `+1` within the same millisecond.
     * Throws `InvalidUidException` on 80-bit overflow per the official ULID specification.
     */
    public function increment(): self
    {
        $buf = $this->bytes;
        $carry = 1;

        for ($i = 15; $i >= 6 && $carry > 0; $i--) {
            $sum = \ord($buf[$i]) + $carry;
            $buf[$i] = \chr($sum & 0xFF);
            $carry = $sum >> 8;
        }

        if ($carry > 0) {
            throw new InvalidUidException('ULID 80-bit monotonic random payload overflowed.');
        }

        return self::fromBinary($buf);
    }

    #[\Override]
    public static function fromDatabase(mixed $value): static
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value instanceof Binary128UidInterface) {
            return self::fromBinary($value->toBinary());
        }

        if (\is_string($value)) {
            if (\strlen($value) === 16) {
                return self::fromBinary($value);
            }

            $trimmed = \trim($value);
            if ($trimmed === '') {
                return new self();
            }

            return new self($trimmed);
        }

        throw new InvalidUidException('Cannot hydrate Ulid from value of type ' . \get_debug_type($value));
    }

    #[\Override]
    public static function fromForm(mixed $value): static
    {
        return self::fromDatabase($value);
    }

    #[\Override]
    public function toDatabase(): string
    {
        return $this->toBase32();
    }

    #[\Override]
    public function toBase32(): string
    {
        return BaseCodec::encodeCrockford128($this->bytes, lowercase: false);
    }

    #[\Override]
    public function toBase32Lower(): string
    {
        return BaseCodec::encodeCrockford128($this->bytes, lowercase: true);
    }

    #[\Override]
    public function toString(): string
    {
        return $this->toBase32();
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->toBase32();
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
    public function toRfc9562(): string
    {
        return Uuid::fromBinary($this->bytes)->toRfc9562();
    }

    #[\Override]
    public function toRfc4122(): string
    {
        return $this->toRfc9562();
    }

    #[\Override]
    public function toBase58(): string
    {
        return BaseCodec::encodeBytes($this->bytes, BaseCodec::BASE58_BITCOIN, fixedLength: 22);
    }

    #[\Override]
    public function toBase62(): string
    {
        return BaseCodec::encodeBytes($this->bytes, BaseCodec::BASE62_ALPHANUM, fixedLength: 22);
    }

    #[\Override]
    public function toBase64Url(): string
    {
        return BaseCodec::encodeBase64Url($this->bytes);
    }

    public function toUuid(): Uuid
    {
        return Uuid::fromBinary($this->bytes);
    }

    public function toTypeId(string $prefix = ''): TypeId
    {
        return TypeId::fromBinary($prefix, $this->bytes);
    }

    /**
     * Returns the raw 10-byte (80-bit) randomness segment.
     */
    public function getRandomnessBytes(): string
    {
        return \substr($this->bytes, 6, 10);
    }

    /**
     * Returns the 16-character uppercase Base32 randomness suffix.
     */
    public function getRandomnessBase32(): string
    {
        return \substr($this->toBase32(), 10, 16);
    }

    public function isNil(): bool
    {
        return \hash_equals(\str_repeat("\x00", 16), $this->bytes);
    }

    #[\Override]
    public function getTimestampMs(): int
    {
        return Uuid::decode48BitInt($this->bytes);
    }

    #[\Override]
    public function getDateTime(): DateTimeImmutable
    {
        return Uuid::dateTimeFromUnixMicros($this->getTimestampMs() * 1000);
    }

    #[\Override]
    public function age(?DateTimeInterface $now = null): Duration
    {
        return Uuid::computeAgeDuration($this->getDateTime(), $now);
    }

    #[\Override]
    public function jsonSerialize(): string
    {
        return $this->toBase32();
    }

    #[\Override]
    public function equals(mixed $other): bool
    {
        if ($other instanceof Binary128UidInterface) {
            return \hash_equals($this->bytes, $other->toBinary());
        }

        if ($other instanceof UidInterface) {
            $otherBin = $other->toBinary();
            return \strlen($otherBin) === 16 && \hash_equals($this->bytes, $otherBin);
        }

        if (\is_string($other)) {
            $parsed = self::tryFrom($other);
            return $parsed !== null && \hash_equals($this->bytes, $parsed->bytes);
        }

        return false;
    }

    #[\Override]
    public function compare(Binary128UidInterface $other): int
    {
        return $this->bytes <=> $other->toBinary();
    }

    /**
     * Sorts a collection of `Ulid` instances using PHP 8.6 native `\SortDirection`.
     *
     * @param iterable<self> $ulids
     * @return list<self>
     */
    public static function sort(iterable $ulids, SortDirection $direction = SortDirection::Ascending): array
    {
        $list = [];
        foreach ($ulids as $item) {
            $list[] = $item;
        }

        \usort(
            $list,
            $direction === SortDirection::Ascending
                ? static fn(self $a, self $b): int => $a->bytes <=> $b->bytes
                : static fn(self $a, self $b): int => $b->bytes <=> $a->bytes,
        );

        return $list;
    }

    private static function generateBytes(?DateTimeInterface $time, ?Randomizer $rng): string
    {
        if ($time !== null) {
            $ms = Uuid::resolveTimestampInputMs($time);
        } else {
            [$fracStr, $secStr] = \explode(' ', \microtime(false), 2);
            $ms = \clamp(
                ((int) $secStr * 1000) + (int) \substr(\str_pad(\substr($fracStr, 2), 3, '0'), 0, 3),
                0,
                0xFFFF_FFFF_FFFF,
            );
        }

        $rand10 = $rng !== null
            ? $rng->getBytes(10)
            : (new Randomizer(new Secure()))->getBytes(10);

        return Uuid::encode48BitInt($ms) . $rand10;
    }
}
