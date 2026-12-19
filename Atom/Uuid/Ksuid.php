<?php

declare(strict_types=1);

namespace Atom\Uuid;

use Atom\Uuid\Codec\BaseCodec;
use Atom\Uuid\Contract\UidInterface;
use Atom\Uuid\Exception\InvalidUidException;
use DateTimeImmutable;
use DateTimeInterface;
use Random\Engine\Secure;
use Random\Randomizer;
use SortDirection;
use Time\Duration;

/**
 * Native Atom 160-bit K-Sortable Unique IDentifier (`KSUID`, Segment.io compatible).
 *
 * Layout:
 * - 32-bit big-endian seconds since the KSUID epoch (`1400000000` = 2014-05-13T16:53:20Z)
 * - 128-bit cryptographically secure random payload
 * - Encoded as a fixed 27-character Base62 string that sorts lexicographically by creation time.
 */
final readonly class Ksuid implements UidInterface
{
    public const int EPOCH = 1_400_000_000;
    public const int BYTE_LENGTH = 20;
    public const int STRING_LENGTH = 27;
    public const string NIL = '000000000000000000000000000';
    public const string MAX = 'aWgEPTl1tmebfsQzFP4bxwgy80V';

    private string $bytes;

    public function __construct(?string $ksuid = null)
    {
        if ($ksuid === null) {
            $this->bytes = self::generateBytes(null, null);
            return;
        }

        $this->bytes = self::decodeString($ksuid);
    }

    public static function generate(?DateTimeInterface $time = null, ?Randomizer $rng = null): self
    {
        return self::fromBinary(self::generateBytes($time, $rng));
    }

    public static function fromString(string $ksuid): self
    {
        return self::fromBinary(self::decodeString($ksuid));
    }

    public static function fromBinary(string $bytes): self
    {
        if (\strlen($bytes) !== self::BYTE_LENGTH) {
            throw new InvalidUidException('Binary KSUID must be exactly 20 bytes, got ' . \strlen($bytes) . '.');
        }

        return new self(BaseCodec::encodeBytes($bytes, BaseCodec::BASE62_ALPHANUM, self::STRING_LENGTH));
    }

    public static function fromHex(string $hex): self
    {
        $clean = \trim($hex);
        if (\strlen($clean) !== 40 || !\ctype_xdigit($clean)) {
            throw new InvalidUidException("Invalid 40-character hexadecimal KSUID: {$hex}");
        }

        /** @var string $bin */
        $bin = \hex2bin($clean);

        return self::fromBinary($bin);
    }

    /**
     * Builds a KSUID from explicit parts (`$timestamp` in Unix seconds and a 16-byte `$payload`).
     */
    public static function fromParts(int $timestamp, string $payload): self
    {
        if (\strlen($payload) !== 16) {
            throw new InvalidUidException('KSUID payload must be exactly 16 bytes.');
        }

        return self::fromBinary(\pack('N', self::toKsuidSeconds($timestamp)) . $payload);
    }

    public static function tryFrom(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (!\is_string($value) || $value === '') {
            return null;
        }

        try {
            return \strlen($value) === self::BYTE_LENGTH ? self::fromBinary($value) : self::fromString(\trim($value));
        } catch (InvalidUidException) {
            return null;
        }
    }

    public static function nil(): self
    {
        return self::fromBinary(\str_repeat("\x00", self::BYTE_LENGTH));
    }

    public static function max(): self
    {
        return self::fromBinary(\str_repeat("\xFF", self::BYTE_LENGTH));
    }

    public static function minForTime(DateTimeInterface|int $time): self
    {
        return self::fromParts(self::resolveUnixSeconds($time), \str_repeat("\x00", 16));
    }

    public static function maxForTime(DateTimeInterface|int $time): self
    {
        return self::fromParts(self::resolveUnixSeconds($time), \str_repeat("\xFF", 16));
    }

    public static function isValid(string $ksuid): bool
    {
        if (\strlen($ksuid) !== self::STRING_LENGTH || \strspn($ksuid, BaseCodec::BASE62_ALPHANUM) !== self::STRING_LENGTH) {
            return false;
        }

        return \strcmp($ksuid, self::MAX) <= 0;
    }

    /**
     * Returns the next sequential KSUID (`payload + 1`, carrying into the timestamp on overflow).
     */
    public function next(): self
    {
        $buf = $this->bytes;
        $carry = 1;

        for ($i = self::BYTE_LENGTH - 1; $i >= 0 && $carry > 0; $i--) {
            $sum = \ord($buf[$i]) + $carry;
            $buf[$i] = \chr($sum & 0xFF);
            $carry = $sum >> 8;
        }

        if ($carry > 0) {
            throw new InvalidUidException('KSUID 160-bit space overflowed.');
        }

        return self::fromBinary($buf);
    }

    #[\Override]
    public static function fromDatabase(mixed $value): static
    {
        if ($value instanceof self) {
            return $value;
        }

        if (\is_string($value)) {
            return \strlen($value) === self::BYTE_LENGTH ? self::fromBinary($value) : self::fromString(\trim($value));
        }

        throw new InvalidUidException('Cannot hydrate Ksuid from value of type ' . \get_debug_type($value));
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

    /**
     * Returns the raw 32-bit KSUID-epoch seconds counter.
     */
    public function getKsuidSeconds(): int
    {
        /** @var array{1: int} $parts */
        $parts = \unpack('N', \substr($this->bytes, 0, 4));

        return $parts[1];
    }

    /**
     * Returns the embedded Unix timestamp in seconds.
     */
    public function getTimestamp(): int
    {
        return $this->getKsuidSeconds() + self::EPOCH;
    }

    #[\Override]
    public function getTimestampMs(): int
    {
        return $this->getTimestamp() * 1000;
    }

    #[\Override]
    public function getDateTime(): DateTimeImmutable
    {
        return Uuid::dateTimeFromUnixMicros($this->getTimestamp() * 1_000_000);
    }

    #[\Override]
    public function age(?DateTimeInterface $now = null): Duration
    {
        return Uuid::computeAgeDuration($this->getDateTime(), $now);
    }

    /**
     * Returns the raw 16-byte random payload.
     */
    public function getPayload(): string
    {
        return \substr($this->bytes, 4, 16);
    }

    public function isNil(): bool
    {
        return \hash_equals(\str_repeat("\x00", self::BYTE_LENGTH), $this->bytes);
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
        return BaseCodec::encodeBytes($this->bytes, BaseCodec::BASE62_ALPHANUM, self::STRING_LENGTH);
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
    public function equals(mixed $other): bool
    {
        if ($other instanceof self) {
            return \hash_equals($this->bytes, $other->bytes);
        }

        if (\is_string($other)) {
            $parsed = self::tryFrom($other);
            return $parsed !== null && \hash_equals($this->bytes, $parsed->bytes);
        }

        return false;
    }

    public function compare(self $other): int
    {
        return $this->bytes <=> $other->bytes;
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
                ? static fn(self $a, self $b): int => $a->bytes <=> $b->bytes
                : static fn(self $a, self $b): int => $b->bytes <=> $a->bytes,
        );

        return $list;
    }

    private static function decodeString(string $ksuid): string
    {
        if (\strlen($ksuid) !== self::STRING_LENGTH) {
            throw new InvalidUidException('KSUID string must be exactly 27 Base62 characters, got ' . \strlen($ksuid) . '.');
        }

        return BaseCodec::decodeToBytes($ksuid, BaseCodec::BASE62_ALPHANUM, self::BYTE_LENGTH);
    }

    private static function generateBytes(?DateTimeInterface $time, ?Randomizer $rng): string
    {
        $unix = $time !== null ? (int) $time->format('U') : \time();
        $payload = ($rng ?? new Randomizer(new Secure()))->getBytes(16);

        return \pack('N', self::toKsuidSeconds($unix)) . $payload;
    }

    private static function toKsuidSeconds(int $unixSeconds): int
    {
        $offset = $unixSeconds - self::EPOCH;
        if ($offset < 0 || $offset > 0xFFFF_FFFF) {
            throw new InvalidUidException("Timestamp {$unixSeconds} is outside the 32-bit KSUID epoch range.");
        }

        return $offset;
    }

    private static function resolveUnixSeconds(DateTimeInterface|int $time): int
    {
        return \is_int($time) ? $time : (int) $time->format('U');
    }
}
