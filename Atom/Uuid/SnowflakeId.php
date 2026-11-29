<?php

declare(strict_types=1);

namespace Atom\Uuid;

use Atom\Uuid\Codec\BaseCodec;
use Atom\Uuid\Contract\UidInterface;
use Atom\Uuid\Exception\InvalidUidException;
use DateTimeImmutable;
use DateTimeInterface;
use SortDirection;
use Time\Duration;

/**
 * Immutable 63-bit Twitter/Discord-style Snowflake identifier.
 *
 * Default layout (MSB -> LSB): `0 | 41-bit ms since epoch | 10-bit node (5 datacenter + 5 worker) | 12-bit sequence`.
 * Serialized to JSON as a decimal string to stay safe for JavaScript `Number` (53-bit) clients.
 */
final readonly class SnowflakeId implements UidInterface
{
    /**
     * Default Atom epoch: `2024-01-01T00:00:00.000Z` (~69 years of 41-bit headroom).
     */
    public const int DEFAULT_EPOCH_MS = 1_704_067_200_000;
    public const int DEFAULT_NODE_BITS = 10;
    public const int DEFAULT_SEQUENCE_BITS = 12;

    public function __construct(
        public int $value,
        public int $epochMs = self::DEFAULT_EPOCH_MS,
        public int $nodeBits = self::DEFAULT_NODE_BITS,
        public int $sequenceBits = self::DEFAULT_SEQUENCE_BITS,
    ) {
        if ($value < 0) {
            throw new InvalidUidException('Snowflake ID must be a non-negative 63-bit integer.');
        }

        if ($nodeBits < 0 || $sequenceBits < 1 || $nodeBits + $sequenceBits > 22) {
            throw new InvalidUidException('Snowflake layout requires nodeBits + sequenceBits <= 22 and sequenceBits >= 1.');
        }
    }

    /**
     * Composes a Snowflake from explicit components (useful for tests, backfills, and range scans).
     */
    public static function fromParts(
        int $timestampMs,
        int $nodeId,
        int $sequence,
        int $epochMs = self::DEFAULT_EPOCH_MS,
        int $nodeBits = self::DEFAULT_NODE_BITS,
        int $sequenceBits = self::DEFAULT_SEQUENCE_BITS,
    ): self {
        $timeBits = 63 - $nodeBits - $sequenceBits;
        $delta = $timestampMs - $epochMs;

        if ($delta < 0 || $delta >= (1 << $timeBits)) {
            throw new InvalidUidException("Snowflake timestamp {$timestampMs} is outside the {$timeBits}-bit epoch window.");
        }

        $maxNode = (1 << $nodeBits) - 1;
        if ($nodeId < 0 || $nodeId > $maxNode) {
            throw new InvalidUidException("Snowflake nodeId {$nodeId} does not fit in {$nodeBits} bits.");
        }

        $maxSequence = (1 << $sequenceBits) - 1;
        if ($sequence < 0 || $sequence > $maxSequence) {
            throw new InvalidUidException("Snowflake sequence {$sequence} does not fit in {$sequenceBits} bits.");
        }

        $value = ($delta << ($nodeBits + $sequenceBits)) | ($nodeId << $sequenceBits) | $sequence;

        return new self($value, $epochMs, $nodeBits, $sequenceBits);
    }

    /**
     * Lowest Snowflake for `$time` (node `0`, sequence `0`) for `WHERE id >= :min` range scans.
     */
    public static function minForTime(DateTimeInterface|int $time, int $epochMs = self::DEFAULT_EPOCH_MS): self
    {
        return self::fromParts(Uuid::resolveTimestampInputMs($time), 0, 0, $epochMs);
    }

    /**
     * Highest Snowflake for `$time` (all node & sequence bits set) for `WHERE id <= :max` range scans.
     */
    public static function maxForTime(DateTimeInterface|int $time, int $epochMs = self::DEFAULT_EPOCH_MS): self
    {
        return self::fromParts(
            Uuid::resolveTimestampInputMs($time),
            (1 << self::DEFAULT_NODE_BITS) - 1,
            (1 << self::DEFAULT_SEQUENCE_BITS) - 1,
            $epochMs,
        );
    }

    public static function fromString(string $decimal, int $epochMs = self::DEFAULT_EPOCH_MS): self
    {
        $trimmed = \trim($decimal);
        if ($trimmed === '' || !\ctype_digit($trimmed) || \strlen($trimmed) > 19) {
            throw new InvalidUidException("Invalid decimal Snowflake ID: {$decimal}");
        }

        $asInt = \filter_var($trimmed, \FILTER_VALIDATE_INT);
        if ($asInt === false) {
            throw new InvalidUidException("Snowflake ID overflows 63-bit PHP integer: {$decimal}");
        }

        return new self($asInt, $epochMs);
    }

    public static function fromBase62(string $encoded, int $epochMs = self::DEFAULT_EPOCH_MS): self
    {
        return new self(BaseCodec::decodeInt64($encoded, BaseCodec::BASE62_ALPHANUM), $epochMs);
    }

    public static function fromBinary(string $bytes, int $epochMs = self::DEFAULT_EPOCH_MS): self
    {
        if (\strlen($bytes) !== 8) {
            throw new InvalidUidException('Binary Snowflake ID must be exactly 8 bytes.');
        }

        /** @var array{1: int} $parts */
        $parts = \unpack('J', $bytes);

        return new self($parts[1], $epochMs);
    }

    public static function tryFrom(mixed $value, int $epochMs = self::DEFAULT_EPOCH_MS): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        try {
            if (\is_int($value)) {
                return new self($value, $epochMs);
            }

            if (\is_string($value) && $value !== '') {
                return self::fromString($value, $epochMs);
            }
        } catch (InvalidUidException) {
            return null;
        }

        return null;
    }

    public static function isValid(string|int $value): bool
    {
        return self::tryFrom($value) !== null;
    }

    #[\Override]
    public static function fromDatabase(mixed $value): static
    {
        if ($value instanceof self) {
            return $value;
        }

        if (\is_int($value)) {
            return new self($value);
        }

        if (\is_string($value)) {
            $trimmed = \trim($value);
            if ($trimmed !== '' && \ctype_digit($trimmed)) {
                return self::fromString($trimmed);
            }

            if (\strlen($value) === 8) {
                return self::fromBinary($value);
            }
        }

        throw new InvalidUidException('Cannot hydrate SnowflakeId from value of type ' . \get_debug_type($value));
    }

    #[\Override]
    public static function fromForm(mixed $value): static
    {
        return self::fromDatabase($value);
    }

    #[\Override]
    public function toDatabase(): int
    {
        return $this->value;
    }

    public function toInt(): int
    {
        return $this->value;
    }

    public function toBase62(): string
    {
        return BaseCodec::encodeInt64($this->value, BaseCodec::BASE62_ALPHANUM);
    }

    #[\Override]
    public function toBinary(): string
    {
        return \pack('J', $this->value);
    }

    #[\Override]
    public function toHex(bool $prefixed = false): string
    {
        return ($prefixed ? '0x' : '') . \bin2hex($this->toBinary());
    }

    #[\Override]
    public function toString(): string
    {
        return (string) $this->value;
    }

    #[\Override]
    public function __toString(): string
    {
        return (string) $this->value;
    }

    #[\Override]
    public function jsonSerialize(): string
    {
        return (string) $this->value;
    }

    #[\Override]
    public function getTimestampMs(): int
    {
        return ($this->value >> ($this->nodeBits + $this->sequenceBits)) + $this->epochMs;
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

    public function getNodeId(): int
    {
        return ($this->value >> $this->sequenceBits) & ((1 << $this->nodeBits) - 1);
    }

    /**
     * Upper half of the node field (5 bits in the default Twitter layout).
     */
    public function getDatacenterId(): int
    {
        return $this->getNodeId() >> \intdiv($this->nodeBits, 2);
    }

    /**
     * Lower half of the node field (5 bits in the default Twitter layout).
     */
    public function getWorkerId(): int
    {
        return $this->getNodeId() & ((1 << \intdiv($this->nodeBits, 2)) - 1);
    }

    public function getSequence(): int
    {
        return $this->value & ((1 << $this->sequenceBits) - 1);
    }

    #[\Override]
    public function equals(mixed $other): bool
    {
        if ($other instanceof self) {
            return $this->value === $other->value;
        }

        if (\is_int($other)) {
            return $this->value === $other;
        }

        if (\is_string($other)) {
            return \hash_equals((string) $this->value, \trim($other));
        }

        return false;
    }

    public function compare(self $other): int
    {
        return $this->value <=> $other->value;
    }

    /**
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
                ? static fn(self $a, self $b): int => $a->value <=> $b->value
                : static fn(self $a, self $b): int => $b->value <=> $a->value,
        );

        return $list;
    }
}
