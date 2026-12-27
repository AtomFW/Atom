<?php

declare(strict_types=1);

namespace Atom\Uuid;

use Atom\Uuid\Codec\BaseCodec;
use Atom\Uuid\Contract\Binary128UidInterface;
use Atom\Uuid\Contract\UidInterface;
use Atom\Uuid\Enum\UuidNamespace;
use Atom\Uuid\Enum\UuidVariant;
use Atom\Uuid\Enum\UuidVersion;
use Atom\Uuid\Exception\InvalidUidException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Random\Engine\Secure;
use Random\Randomizer;
use SortDirection;
use Time\Duration;

/**
 * Native Atom RFC 9562 128-bit UUID value object and stateless factory.
 *
 * Supports:
 * - RFC 9562 standard versions: v1, v3 (MD5), v4 (CSPRNG), v5 (SHA-1), v6 (K-sortable Gregorian),
 *   v7 (Unix ms + RFC 9562 Section 6.2 Method 3 sub-millisecond clock precision), and v8
 * - Next-gen v8 profiles: SHA-256 deterministic (`v8Sha256`), BLAKE2b (`v8Blake2b`),
 *   keyed HMAC-SHA256 (`v8Hmac`), and multi-tenant / cluster-sharded K-sortable (`v8Sharded`)
 * - Special sentinels (`nil`, `max`) and SQL partition time-range bounds (`minV7`, `maxV7`, `v7Range`)
 * - Lossless v1 <-> v6 conversion, MySQL `UUID_TO_BIN(uuid, 1)` swapped-time binary, ULID, TypeID,
 *   Base32 (Crockford), Base58, Base62, Base64Url, URN, and automatic Atom `TypeCaster` hydration.
 */
final readonly class Uuid implements Binary128UidInterface
{
    public const string NIL = '00000000-0000-0000-0000-000000000000';
    public const string MAX = 'ffffffff-ffff-ffff-ffff-ffffffffffff';

    /**
     * 100-nanosecond intervals between Gregorian epoch (`1582-10-15`) and Unix epoch (`1970-01-01`).
     */
    private const int GREGORIAN_OFFSET_100NS = 0x01B21DD213814000;

    /**
     * Maximum 26-bit shard/tenant identifier (`67,108,863`) supported by `v8Sharded()`.
     */
    public const int MAX_V8_SHARD_ID = 0x03FF_FFFF;

    private string $bytes;

    public function __construct(?string $uuid = null, bool $checkVariant = false)
    {
        if ($uuid === null) {
            $this->bytes = self::generateV7Bytes(null, null);
            return;
        }

        $parsed = self::parseCanonicalOrWrappedToBytes($uuid);
        if ($checkVariant) {
            self::assertRfcVariantAndVersion($parsed);
        }

        $this->bytes = $parsed;
    }

    /**
     * Generates a Gregorian time-based RFC 9562 UUIDv1 (defaults to privacy-safe random multicast node).
     */
    public static function v1(
        ?string $node = null,
        ?DateTimeInterface $time = null,
        ?int $clockSeq = null,
        ?Randomizer $rng = null,
    ): self {
        $ticks = self::resolveGregorian100NsTicks($time);
        $seq = $clockSeq !== null ? ($clockSeq & 0x3FFF) : (self::randomInt16($rng) & 0x3FFF);
        $nodeBytes = self::resolveNodeBytes($node, $rng);

        $timeLow = $ticks & 0xFFFFFFFF;
        $timeMid = ($ticks >> 32) & 0xFFFF;
        $timeHiVer = (($ticks >> 48) & 0x0FFF) | 0x1000;
        $seqVar = $seq | 0x8000;

        $bytes = \pack('Nnnn', $timeLow, $timeMid, $timeHiVer, $seqVar) . $nodeBytes;

        return self::fromBinary($bytes);
    }

    /**
     * Generates an MD5 deterministic name-based RFC 9562 UUIDv3.
     */
    public static function v3(self|UuidNamespace|string $namespace, string $name): self
    {
        $nsBytes = self::resolveNamespaceBytes($namespace);
        $hash = \md5($nsBytes . $name, true);

        return self::fromBinary(self::stampVersionAndVariant($hash, 3));
    }

    /**
     * Generates a cryptographically secure 122-bit random RFC 9562 UUIDv4.
     */
    public static function v4(?Randomizer $rng = null): self
    {
        $bytes = self::randomBytes(16, $rng);

        return self::fromBinary(self::stampVersionAndVariant($bytes, 4));
    }

    /**
     * Generates a SHA-1 deterministic name-based RFC 9562 UUIDv5.
     */
    public static function v5(self|UuidNamespace|string $namespace, string $name): self
    {
        $nsBytes = self::resolveNamespaceBytes($namespace);
        $hash = \substr(\sha1($nsBytes . $name, true), 0, 16);

        return self::fromBinary(self::stampVersionAndVariant($hash, 5));
    }

    /**
     * Generates a K-sortable reordered Gregorian time-based RFC 9562 UUIDv6.
     */
    public static function v6(
        ?string $node = null,
        ?DateTimeInterface $time = null,
        ?int $clockSeq = null,
        ?Randomizer $rng = null,
    ): self {
        $ticks = self::resolveGregorian100NsTicks($time);
        $seq = $clockSeq !== null ? ($clockSeq & 0x3FFF) : (self::randomInt16($rng) & 0x3FFF);
        $nodeBytes = self::resolveNodeBytes($node, $rng);

        $timeHigh = ($ticks >> 28) & 0xFFFFFFFF;
        $timeMid = ($ticks >> 12) & 0xFFFF;
        $timeLowVer = ($ticks & 0x0FFF) | 0x6000;
        $seqVar = $seq | 0x8000;

        $bytes = \pack('Nnnn', $timeHigh, $timeMid, $timeLowVer, $seqVar) . $nodeBytes;

        return self::fromBinary($bytes);
    }

    /**
     * Generates a K-sortable Unix Epoch millisecond RFC 9562 UUIDv7 using Section 6.2 Method 3
     * (12-bit sub-millisecond clock fraction ~244ns resolution + 62-bit CSPRNG, 100% stateless).
     */
    public static function v7(?DateTimeInterface $time = null, ?Randomizer $rng = null): self
    {
        return self::fromBinary(self::generateV7Bytes($time, $rng));
    }

    /**
     * Generates an RFC 9562 UUIDv8 from 16 custom bytes, stamping version `8` and variant `0b10`.
     */
    public static function v8Custom(string $bytes): self
    {
        if (\strlen($bytes) !== 16) {
            throw new InvalidUidException('UUIDv8 custom payload must be exactly 16 bytes.');
        }

        return self::fromBinary(self::stampVersionAndVariant($bytes, 8));
    }

    /**
     * Generates a post-SHA1 cryptographic SHA-256 deterministic name-based UUIDv8.
     */
    public static function v8Sha256(self|UuidNamespace|string $namespace, string $name): self
    {
        $nsBytes = self::resolveNamespaceBytes($namespace);
        $digest = \substr(\hash('sha256', $nsBytes . $name, true), 0, 16);

        return self::fromBinary(self::stampVersionAndVariant($digest, 8));
    }

    /**
     * Generates an ultra-fast BLAKE2b deterministic name-based UUIDv8 (using libsodium).
     */
    public static function v8Blake2b(self|UuidNamespace|string $namespace, string $name): self
    {
        $nsBytes = self::resolveNamespaceBytes($namespace);
        $digest = \function_exists('sodium_crypto_generichash')
            ? \sodium_crypto_generichash($nsBytes . $name, '', 16)
            : \substr(\hash('sha256', 'blake2b-fallback:' . $nsBytes . $name, true), 0, 16);

        return self::fromBinary(self::stampVersionAndVariant($digest, 8));
    }

    /**
     * Generates a keyed HMAC-SHA256 unforgeable deterministic UUIDv8 (e.g. privacy-preserving public IDs).
     */
    public static function v8Hmac(#[\SensitiveParameter] string $secretKey, string $data): self
    {
        if ($secretKey === '') {
            throw new InvalidUidException('Secret key for UUIDv8 HMAC cannot be empty.');
        }

        $mac = \substr(\hash_hmac('sha256', $data, $secretKey, true), 0, 16);

        return self::fromBinary(self::stampVersionAndVariant($mac, 8));
    }

    /**
     * Generates a K-sortable multi-tenant / cluster-sharded UUIDv8 embedding:
     * - 48-bit Unix millisecond timestamp (`bytes[0..5]`)
     * - 26-bit tenant / shard identifier (`0..67,108,863` across `custom_b` and `custom_c` high bits)
     * - 48-bit CSPRNG entropy (`bytes[10..15]`)
     */
    public static function v8Sharded(
        int $shardId,
        ?DateTimeInterface $time = null,
        ?Randomizer $rng = null,
    ): self {
        if ($shardId < 0 || $shardId > self::MAX_V8_SHARD_ID) {
            throw new InvalidUidException("UUIDv8 shardId must be between 0 and " . self::MAX_V8_SHARD_ID . '.');
        }

        [$ms] = self::resolveUnixMsAndSubMsFraction($time);
        $high12 = ($shardId >> 14) & 0x0FFF;
        $low14 = $shardId & 0x3FFF;
        $rand6 = self::randomBytes(6, $rng);

        $bytes = self::encode48BitInt($ms)
            . \pack('nn', 0x8000 | $high12, 0x8000 | $low14)
            . $rand6;

        return self::fromBinary($bytes);
    }

    /**
     * Returns the RFC 9562 Nil UUID (`00000000-0000-0000-0000-000000000000`).
     */
    public static function nil(): self
    {
        return self::fromBinary(\str_repeat("\x00", 16));
    }

    /**
     * Returns the RFC 9562 Max UUID (`ffffffff-ffff-ffff-ffff-ffffffffffff`).
     */
    public static function max(): self
    {
        return self::fromBinary(\str_repeat("\xFF", 16));
    }

    /**
     * Returns the lowest possible UUIDv7 for a given timestamp (ideal for SQL `WHERE id >= :min` scans).
     */
    public static function minV7(DateTimeInterface|int $time): self
    {
        $ms = self::resolveTimestampInputMs($time);
        $bytes = self::encode48BitInt($ms) . "\x70\x00\x80\x00\x00\x00\x00\x00\x00\x00";

        return self::fromBinary($bytes);
    }

    /**
     * Returns the highest possible UUIDv7 for a given timestamp (ideal for SQL `WHERE id <= :max` scans).
     */
    public static function maxV7(DateTimeInterface|int $time): self
    {
        $ms = self::resolveTimestampInputMs($time);
        $bytes = self::encode48BitInt($ms) . "\x7F\xFF\xBF\xFF\xFF\xFF\xFF\xFF\xFF\xFF";

        return self::fromBinary($bytes);
    }

    /**
     * Builds an inclusive `[min, max]` UUIDv7 boundary pair for SQL range queries without extra time indexes.
     *
     * @return array{min: self, max: self}
     */
    public static function v7Range(DateTimeInterface|int $from, DateTimeInterface|int $to): array
    {
        $msFrom = self::resolveTimestampInputMs($from);
        $msTo = self::resolveTimestampInputMs($to);

        if ($msFrom > $msTo) {
            [$msFrom, $msTo] = [$msTo, $msFrom];
        }

        return [
            'min' => self::minV7($msFrom),
            'max' => self::maxV7($msTo),
        ];
    }

    /**
     * Losslessly upgrades a legacy UUIDv1 into a K-sortable RFC 9562 UUIDv6 preserving timestamp, clockSeq & node.
     */
    public static function v1ToV6(self $v1): self
    {
        if ($v1->getVersion() !== UuidVersion::V1) {
            throw new InvalidUidException('v1ToV6() requires a version 1 UUID.');
        }

        $b = $v1->bytes;
        $timeLow = (\ord($b[0]) << 24) | (\ord($b[1]) << 16) | (\ord($b[2]) << 8) | \ord($b[3]);
        $timeMid = (\ord($b[4]) << 8) | \ord($b[5]);
        $timeHi = ((\ord($b[6]) & 0x0F) << 8) | \ord($b[7]);
        $ticks = ($timeHi << 48) | ($timeMid << 32) | $timeLow;

        $v6Head = \pack(
            'Nnn',
            ($ticks >> 28) & 0xFFFFFFFF,
            ($ticks >> 12) & 0xFFFF,
            ($ticks & 0x0FFF) | 0x6000,
        );

        return self::fromBinary($v6Head . \substr($b, 8, 8));
    }

    /**
     * Losslessly converts an RFC 9562 UUIDv6 back to its equivalent UUIDv1 representation.
     */
    public static function v6ToV1(self $v6): self
    {
        if ($v6->getVersion() !== UuidVersion::V6) {
            throw new InvalidUidException('v6ToV1() requires a version 6 UUID.');
        }

        $b = $v6->bytes;
        $timeHigh = (\ord($b[0]) << 24) | (\ord($b[1]) << 16) | (\ord($b[2]) << 8) | \ord($b[3]);
        $timeMid = (\ord($b[4]) << 8) | \ord($b[5]);
        $timeLow = ((\ord($b[6]) & 0x0F) << 8) | \ord($b[7]);
        $ticks = ($timeHigh << 28) | ($timeMid << 12) | $timeLow;

        $v1Head = \pack(
            'Nnn',
            $ticks & 0xFFFFFFFF,
            ($ticks >> 32) & 0xFFFF,
            (($ticks >> 48) & 0x0FFF) | 0x1000,
        );

        return self::fromBinary($v1Head . \substr($b, 8, 8));
    }

    /**
     * Parses canonical RFC strings, braced GUIDs, URNs, 32-char hex, 26-char Base32, 22-char Base64Url, or 16-byte binary.
     */
    public static function parse(string $input, bool $checkVariant = false): self
    {
        if (\strlen($input) === 16) {
            $instance = self::fromBinary($input);
            if ($checkVariant) {
                self::assertRfcVariantAndVersion($instance->bytes);
            }
            return $instance;
        }

        $trimmed = \trim($input);
        $len = \strlen($trimmed);

        if ($len === 26 && \preg_match('/^[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}$/', $trimmed) === 1) {
            $instance = self::fromBase32($trimmed);
            if ($checkVariant) {
                self::assertRfcVariantAndVersion($instance->bytes);
            }
            return $instance;
        }

        return new self($trimmed, $checkVariant);
    }

    /**
     * Non-throwing parser returning `null` if `$value` cannot be converted into a valid `Uuid`.
     */
    public static function tryFrom(mixed $value, bool $checkVariant = false): ?self
    {
        if ($value instanceof self) {
            if ($checkVariant) {
                try {
                    self::assertRfcVariantAndVersion($value->bytes);
                } catch (InvalidUidException) {
                    return null;
                }
            }
            return $value;
        }

        if ($value instanceof Binary128UidInterface) {
            return self::tryFrom($value->toBinary(), $checkVariant);
        }

        if (!\is_string($value) || $value === '') {
            return null;
        }

        try {
            return self::parse($value, $checkVariant);
        } catch (InvalidUidException) {
            return null;
        }
    }

    public static function fromString(string $uuid, bool $checkVariant = false): self
    {
        return new self($uuid, $checkVariant);
    }

    public static function fromBinary(string $bytes): self
    {
        if (\strlen($bytes) !== 16) {
            throw new InvalidUidException('Binary UUID must be exactly 16 bytes, got ' . \strlen($bytes) . '.');
        }

        $hex = \bin2hex($bytes);
        $canonical = \substr($hex, 0, 8)
            . '-' . \substr($hex, 8, 4)
            . '-' . \substr($hex, 12, 4)
            . '-' . \substr($hex, 16, 4)
            . '-' . \substr($hex, 20, 12);

        return new self($canonical, false);
    }

    /**
     * Hydrates a UUID from MySQL 8+ `UUID_TO_BIN(uuid, swap_flag)` 16-byte binary format.
     */
    public static function fromMysqlBinary(string $bytes, bool $swapTime = true): self
    {
        if (\strlen($bytes) !== 16) {
            throw new InvalidUidException('MySQL binary UUID must be exactly 16 bytes.');
        }

        if (!$swapTime) {
            return self::fromBinary($bytes);
        }

        $restored = \substr($bytes, 4, 4)
            . \substr($bytes, 2, 2)
            . \substr($bytes, 0, 2)
            . \substr($bytes, 8, 8);

        return self::fromBinary($restored);
    }

    public static function fromHex(string $hex): self
    {
        $clean = \trim($hex);
        if (\str_starts_with($clean, '0x') || \str_starts_with($clean, '0X')) {
            $clean = \substr($clean, 2);
        }

        if (\strlen($clean) !== 32 || !\ctype_xdigit($clean)) {
            throw new InvalidUidException("Invalid 32-character hexadecimal UUID: {$hex}");
        }

        /** @var string $bin */
        $bin = \hex2bin($clean);

        return self::fromBinary($bin);
    }

    public static function fromBase32(string $base32): self
    {
        return self::fromBinary(BaseCodec::decodeCrockford128($base32, lenient: false));
    }

    public static function fromBase58(string $base58): self
    {
        if (\strlen($base58) > 22) {
            throw new InvalidUidException('Base58 UUID cannot exceed 22 characters.');
        }

        return self::fromBinary(BaseCodec::decodeToBytes($base58, BaseCodec::BASE58_BITCOIN, 16));
    }

    public static function fromBase62(string $base62): self
    {
        if (\strlen($base62) > 22) {
            throw new InvalidUidException('Base62 UUID cannot exceed 22 characters.');
        }

        return self::fromBinary(BaseCodec::decodeToBytes($base62, BaseCodec::BASE62_ALPHANUM, 16));
    }

    public static function fromBase64Url(string $base64Url): self
    {
        return self::fromBinary(BaseCodec::decodeBase64Url($base64Url, 16));
    }

    public static function fromUrn(string $urn): self
    {
        $trimmed = \trim($urn);
        if (\stripos($trimmed, 'urn:uuid:') !== 0 || \strlen($trimmed) !== 45) {
            throw new InvalidUidException("Invalid UUID URN: {$urn}");
        }

        return new self(\substr($trimmed, 9));
    }

    public static function fromUlid(Ulid|string $ulid): self
    {
        $instance = $ulid instanceof Ulid ? $ulid : new Ulid($ulid);

        return self::fromBinary($instance->toBinary());
    }

    public static function fromTypeId(TypeId|string $typeId): self
    {
        $instance = $typeId instanceof TypeId ? $typeId : TypeId::fromString($typeId);

        return self::fromBinary($instance->toBinary());
    }

    /**
     * Validates a canonical UUID string, optionally requiring strict RFC 9562 variant/version or a specific `UuidVersion`.
     */
    public static function isValid(
        string $uuid,
        bool $checkVariant = false,
        ?UuidVersion $version = null,
        bool $allowNilAndMax = false,
    ): bool {
        if (\strlen($uuid) !== 36) {
            return false;
        }

        if (\preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $uuid) !== 1) {
            return false;
        }

        $lower = \strtolower($uuid);
        if ($allowNilAndMax && ($lower === self::NIL || $lower === self::MAX)) {
            return $version === null;
        }

        if (!$checkVariant && $version === null) {
            return true;
        }

        $verChar = $lower[14];
        $varChar = $lower[19];

        $validVar = \in_array($varChar, ['8', '9', 'a', 'b'], true);
        if (!$validVar) {
            return false;
        }

        if ($version !== null) {
            return $verChar === (string) $version->value;
        }

        return $verChar >= '1' && $verChar <= '8';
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

            return new self(\trim($value));
        }

        throw new InvalidUidException('Cannot hydrate Uuid from value of type ' . \get_debug_type($value));
    }

    #[\Override]
    public static function fromForm(mixed $value): static
    {
        return self::fromDatabase($value);
    }

    #[\Override]
    public function toDatabase(): string
    {
        return $this->toRfc9562();
    }

    #[\Override]
    public function toRfc9562(): string
    {
        $hex = \bin2hex($this->bytes);

        return \substr($hex, 0, 8)
            . '-' . \substr($hex, 8, 4)
            . '-' . \substr($hex, 12, 4)
            . '-' . \substr($hex, 16, 4)
            . '-' . \substr($hex, 20, 12);
    }

    #[\Override]
    public function toRfc4122(): string
    {
        return $this->toRfc9562();
    }

    #[\Override]
    public function toString(): string
    {
        return $this->toRfc9562();
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->toRfc9562();
    }

    #[\Override]
    public function toBinary(): string
    {
        return $this->bytes;
    }

    /**
     * Converts to 16-byte binary with optional time-field swapping matching MySQL `UUID_TO_BIN(uuid, 1)`.
     */
    public function toMysqlBinary(bool $swapTime = true): string
    {
        if (!$swapTime) {
            return $this->bytes;
        }

        return \substr($this->bytes, 6, 2)
            . \substr($this->bytes, 4, 2)
            . \substr($this->bytes, 0, 4)
            . \substr($this->bytes, 8, 8);
    }

    #[\Override]
    public function toHex(bool $prefixed = false): string
    {
        return ($prefixed ? '0x' : '') . \bin2hex($this->bytes);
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

    public function toUrn(): string
    {
        return 'urn:uuid:' . $this->toRfc9562();
    }

    public function toBraced(): string
    {
        return '{' . $this->toRfc9562() . '}';
    }

    public function toUlid(): Ulid
    {
        return Ulid::fromBinary($this->bytes);
    }

    public function toTypeId(string $prefix = ''): TypeId
    {
        return TypeId::fromBinary($prefix, $this->bytes);
    }

    /**
     * Returns the 16 raw bytes as a packed `list<int>` (`0..255`).
     *
     * @return list<int>
     */
    public function toBytesArray(): array
    {
        $out = [];
        for ($i = 0; $i < 16; $i++) {
            $out[] = \ord($this->bytes[$i]);
        }

        return $out;
    }

    /**
     * Decomposes the UUID into its classic RFC 9562 hexadecimal field segments.
     *
     * @return array{
     *     time_low: string,
     *     time_mid: string,
     *     time_hi_and_version: string,
     *     clock_seq_hi_and_reserved: string,
     *     clock_seq_low: string,
     *     node: string
     * }
     */
    public function fields(): array
    {
        $hex = \bin2hex($this->bytes);

        return [
            'time_low' => \substr($hex, 0, 8),
            'time_mid' => \substr($hex, 8, 4),
            'time_hi_and_version' => \substr($hex, 12, 4),
            'clock_seq_hi_and_reserved' => \substr($hex, 16, 2),
            'clock_seq_low' => \substr($hex, 18, 2),
            'node' => \substr($hex, 20, 12),
        ];
    }

    #[\Override]
    public function jsonSerialize(): string
    {
        return $this->toRfc9562();
    }

    public function isNil(): bool
    {
        return \hash_equals(\str_repeat("\x00", 16), $this->bytes);
    }

    public function isMax(): bool
    {
        return \hash_equals(\str_repeat("\xFF", 16), $this->bytes);
    }

    public function getVariant(): UuidVariant
    {
        return UuidVariant::fromVariantByte(\ord($this->bytes[8]));
    }

    public function isRfc9562(): bool
    {
        return $this->getVariant() === UuidVariant::Rfc9562 && $this->getVersion() !== null;
    }

    public function getVersionNumber(): ?int
    {
        if ($this->isNil() || $this->isMax() || $this->getVariant() !== UuidVariant::Rfc9562) {
            return null;
        }

        $ver = (\ord($this->bytes[6]) >> 4) & 0x0F;

        return ($ver >= 1 && $ver <= 8) ? $ver : null;
    }

    public function getVersion(): ?UuidVersion
    {
        $num = $this->getVersionNumber();

        return $num !== null ? UuidVersion::tryFrom($num) : null;
    }

    public function isTimeBased(): bool
    {
        return $this->getVersion()?->isTimeBased() ?? false;
    }

    #[\Override]
    public function getTimestampMs(): ?int
    {
        $ver = $this->getVersion();
        if ($ver === UuidVersion::V7) {
            return self::decode48BitInt($this->bytes);
        }

        if ($ver === UuidVersion::V1 || $ver === UuidVersion::V6) {
            $unixMicros = $this->extractGregorianUnixMicros($ver);
            return \intdiv($unixMicros, 1000);
        }

        return null;
    }

    #[\Override]
    public function getDateTime(): ?DateTimeImmutable
    {
        $ver = $this->getVersion();
        if ($ver === UuidVersion::V7) {
            $ms = self::decode48BitInt($this->bytes);
            return self::dateTimeFromUnixMicros($ms * 1000);
        }

        if ($ver === UuidVersion::V1 || $ver === UuidVersion::V6) {
            return self::dateTimeFromUnixMicros($this->extractGregorianUnixMicros($ver));
        }

        return null;
    }

    #[\Override]
    public function age(?DateTimeInterface $now = null): ?Duration
    {
        $created = $this->getDateTime();
        if ($created === null) {
            return null;
        }

        return self::computeAgeDuration($created, $now);
    }

    /**
     * Extracts the 26-bit shard / tenant ID from a UUID created via `Uuid::v8Sharded()`.
     */
    public function extractV8ShardId(): ?int
    {
        if ($this->getVersion() !== UuidVersion::V8) {
            return null;
        }

        $high12 = ((\ord($this->bytes[6]) & 0x0F) << 8) | \ord($this->bytes[7]);
        $low14 = ((\ord($this->bytes[8]) & 0x3F) << 8) | \ord($this->bytes[9]);

        return ($high12 << 14) | $low14;
    }

    /**
     * Extracts the 48-bit Unix millisecond timestamp from a UUID created via `Uuid::v8Sharded()`.
     */
    public function extractV8TimestampMs(): ?int
    {
        if ($this->getVersion() !== UuidVersion::V8) {
            return null;
        }

        return self::decode48BitInt($this->bytes);
    }

    /**
     * Extracts the UTC `DateTimeImmutable` from a UUID created via `Uuid::v8Sharded()`.
     */
    public function extractV8DateTime(): ?DateTimeImmutable
    {
        $ms = $this->extractV8TimestampMs();

        return $ms !== null ? self::dateTimeFromUnixMicros($ms * 1000) : null;
    }

    /**
     * Extracts the 12-character hexadecimal node identifier for `v1` and `v6` UUIDs.
     */
    public function getNodeHex(): ?string
    {
        $ver = $this->getVersion();
        if ($ver !== UuidVersion::V1 && $ver !== UuidVersion::V6) {
            return null;
        }

        return \bin2hex(\substr($this->bytes, 10, 6));
    }

    /**
     * Extracts the 14-bit clock sequence (`0..16383`) for `v1` and `v6` UUIDs.
     */
    public function getClockSequence(): ?int
    {
        $ver = $this->getVersion();
        if ($ver !== UuidVersion::V1 && $ver !== UuidVersion::V6) {
            return null;
        }

        return ((\ord($this->bytes[8]) & 0x3F) << 8) | \ord($this->bytes[9]);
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
     * Sorts a collection of `Uuid` instances using PHP 8.6 native `\SortDirection`.
     *
     * @param iterable<self> $uuids
     * @return list<self>
     */
    public static function sort(iterable $uuids, SortDirection $direction = SortDirection::Ascending): array
    {
        $list = [];
        foreach ($uuids as $item) {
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

    /**
     * @internal Shared helper for temporal UIDs in `Atom\Uuid`.
     */
    public static function dateTimeFromUnixMicros(int $unixMicros): DateTimeImmutable
    {
        $sec = \intdiv($unixMicros, 1_000_000);
        $remMicros = $unixMicros % 1_000_000;
        if ($remMicros < 0) {
            $sec--;
            $remMicros += 1_000_000;
        }

        $utc = new DateTimeZone('UTC');
        if ($sec >= 0) {
            $created = DateTimeImmutable::createFromFormat('U.u', \sprintf('%d.%06d', $sec, $remMicros), $utc);
            if ($created instanceof DateTimeImmutable) {
                return $created;
            }
        }

        return (new DateTimeImmutable('@' . $sec))->setTimezone($utc)->modify("+{$remMicros} microseconds");
    }

    /**
     * @internal Shared helper computing PHP 8.6 `\Time\Duration` age.
     */
    public static function computeAgeDuration(DateTimeImmutable $created, ?DateTimeInterface $now = null): Duration
    {
        $ref = $now !== null
            ? DateTimeImmutable::createFromInterface($now)
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $createdUs = ((int) $created->format('U')) * 1_000_000 + (int) $created->format('u');
        $refUs = ((int) $ref->format('U')) * 1_000_000 + (int) $ref->format('u');

        return Duration::fromMicroseconds($refUs - $createdUs);
    }

    /**
     * @internal Shared 48-bit unsigned big-endian encoder (`0 .. 281,474,976,710,655`).
     */
    public static function encode48BitInt(int $value): string
    {
        if ($value < 0 || $value > 0xFFFF_FFFF_FFFF) {
            throw new InvalidUidException('Timestamp milliseconds out of 48-bit unsigned range.');
        }

        return \chr(($value >> 40) & 0xFF)
            . \chr(($value >> 32) & 0xFF)
            . \chr(($value >> 24) & 0xFF)
            . \chr(($value >> 16) & 0xFF)
            . \chr(($value >> 8) & 0xFF)
            . \chr($value & 0xFF);
    }

    /**
     * @internal Shared 48-bit unsigned big-endian decoder from bytes `[0..5]`.
     */
    public static function decode48BitInt(string $bytes): int
    {
        return (\ord($bytes[0]) << 40)
            | (\ord($bytes[1]) << 32)
            | (\ord($bytes[2]) << 24)
            | (\ord($bytes[3]) << 16)
            | (\ord($bytes[4]) << 8)
            | \ord($bytes[5]);
    }

    /**
     * @internal Resolves `DateTimeInterface|int` into 48-bit Unix epoch milliseconds.
     */
    public static function resolveTimestampInputMs(DateTimeInterface|int $time): int
    {
        if (\is_int($time)) {
            return \clamp($time, 0, 0xFFFF_FFFF_FFFF);
        }

        $ms = ((int) $time->format('U')) * 1000 + \intdiv((int) $time->format('u'), 1000);

        return \clamp($ms, 0, 0xFFFF_FFFF_FFFF);
    }

    private static function generateV7Bytes(?DateTimeInterface $time, ?Randomizer $rng): string
    {
        [$ms, $randA12] = self::resolveUnixMsAndSubMsFraction($time);
        $tail8 = self::randomBytes(8, $rng);
        $tail8[0] = \chr((\ord($tail8[0]) & 0x3F) | 0x80);

        return self::encode48BitInt($ms)
            . \pack('n', 0x7000 | ($randA12 & 0x0FFF))
            . $tail8;
    }

    /**
     * @return array{0: int, 1: int} `[unixMs, subMs12BitFraction]`
     */
    private static function resolveUnixMsAndSubMsFraction(?DateTimeInterface $time): array
    {
        if ($time !== null) {
            $sec = (int) $time->format('U');
            $micros = (int) $time->format('u');
            $ms = \clamp(($sec * 1000) + \intdiv($micros, 1000), 0, 0xFFFF_FFFF_FFFF);
            $subMsMicros = $micros % 1000;
            $fraction12 = \clamp(\intdiv($subMsMicros * 4096, 1000), 0, 4095);

            return [$ms, $fraction12];
        }

        [$fracStr, $secStr] = \explode(' ', \microtime(false), 2);
        $sec = (int) $secStr;
        // Extract 9-digit nanoseconds from microtime() + high-res hrtime() sub-microsecond bits
        $nsFromMicro = (int) \substr(\str_pad(\substr($fracStr, 2), 9, '0'), 0, 9);
        $hrSubMicroNs = \hrtime(true) % 1000;
        $totalSubSecNs = $nsFromMicro + ($hrSubMicroNs - ($nsFromMicro % 1000));
        $totalSubSecNs = \clamp($totalSubSecNs, 0, 999_999_999);

        $ms = \clamp(($sec * 1000) + \intdiv($totalSubSecNs, 1_000_000), 0, 0xFFFF_FFFF_FFFF);
        $subMsNs = $totalSubSecNs % 1_000_000;
        $fraction12 = \clamp(\intdiv($subMsNs * 4096, 1_000_000), 0, 4095);

        return [$ms, $fraction12];
    }

    private static function resolveGregorian100NsTicks(?DateTimeInterface $time): int
    {
        if ($time !== null) {
            $sec = (int) $time->format('U');
            $micros = (int) $time->format('u');
            return ($sec * 10_000_000) + ($micros * 10) + self::GREGORIAN_OFFSET_100NS;
        }

        [$fracStr, $secStr] = \explode(' ', \microtime(false), 2);
        $sec = (int) $secStr;
        $ticks100Ns = (int) \substr(\str_pad(\substr($fracStr, 2), 7, '0'), 0, 7);

        return ($sec * 10_000_000) + $ticks100Ns + self::GREGORIAN_OFFSET_100NS;
    }

    private function extractGregorianUnixMicros(UuidVersion $version): int
    {
        $b = $this->bytes;
        if ($version === UuidVersion::V1) {
            $low = (\ord($b[0]) << 24) | (\ord($b[1]) << 16) | (\ord($b[2]) << 8) | \ord($b[3]);
            $mid = (\ord($b[4]) << 8) | \ord($b[5]);
            $hi = ((\ord($b[6]) & 0x0F) << 8) | \ord($b[7]);
            $ticks = ($hi << 48) | ($mid << 32) | $low;
        } else {
            $high = (\ord($b[0]) << 24) | (\ord($b[1]) << 16) | (\ord($b[2]) << 8) | \ord($b[3]);
            $mid = (\ord($b[4]) << 8) | \ord($b[5]);
            $low = ((\ord($b[6]) & 0x0F) << 8) | \ord($b[7]);
            $ticks = ($high << 28) | ($mid << 12) | $low;
        }

        return \intdiv($ticks - self::GREGORIAN_OFFSET_100NS, 10);
    }

    private static function resolveNodeBytes(?string $node, ?Randomizer $rng): string
    {
        if ($node === null || $node === '') {
            $rand = self::randomBytes(6, $rng);
            // Set IEEE 802 multicast bit per RFC 9562 Section 6.10 privacy guideline
            $rand[0] = \chr(\ord($rand[0]) | 0x01);
            return $rand;
        }

        $clean = \str_replace([':', '-'], '', \trim($node));
        if (\strlen($clean) !== 12 || !\ctype_xdigit($clean)) {
            throw new InvalidUidException("Invalid 48-bit hexadecimal node identifier: {$node}");
        }

        /** @var string $bin */
        $bin = \hex2bin($clean);

        return $bin;
    }

    private static function resolveNamespaceBytes(self|UuidNamespace|string $namespace): string
    {
        if ($namespace instanceof self) {
            return $namespace->bytes;
        }

        if ($namespace instanceof UuidNamespace) {
            return $namespace->toBinary();
        }

        return (new self($namespace))->bytes;
    }

    private static function stampVersionAndVariant(string $bytes, int $version): string
    {
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | (($version & 0x0F) << 4));
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return $bytes;
    }

    private static function parseCanonicalOrWrappedToBytes(string $raw): string
    {
        $candidate = \trim($raw);
        if ($candidate === '') {
            throw new InvalidUidException('UUID string cannot be empty.');
        }

        if (\stripos($candidate, 'urn:uuid:') === 0) {
            $candidate = \substr($candidate, 9);
        } elseif ($candidate[0] === '{' && \str_ends_with($candidate, '}')) {
            $candidate = \substr($candidate, 1, -1);
        } elseif (\str_starts_with($candidate, '0x') || \str_starts_with($candidate, '0X')) {
            $candidate = \substr($candidate, 2);
        }

        $len = \strlen($candidate);
        if ($len === 36) {
            if (\preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $candidate) !== 1) {
                throw new InvalidUidException("Invalid UUID format: {$raw}");
            }
            $hex = \str_replace('-', '', $candidate);
        } elseif ($len === 32 && \ctype_xdigit($candidate)) {
            $hex = $candidate;
        } else {
            throw new InvalidUidException("Invalid UUID format: {$raw}");
        }

        /** @var string $bin */
        $bin = \hex2bin($hex);

        return $bin;
    }

    private static function assertRfcVariantAndVersion(string $bytes): void
    {
        if (\hash_equals(\str_repeat("\x00", 16), $bytes) || \hash_equals(\str_repeat("\xFF", 16), $bytes)) {
            return;
        }

        $variant = UuidVariant::fromVariantByte(\ord($bytes[8]));
        if ($variant !== UuidVariant::Rfc9562) {
            throw new InvalidUidException('UUID variant does not conform to RFC 9562.');
        }

        $version = (\ord($bytes[6]) >> 4) & 0x0F;
        if ($version < 1 || $version > 8) {
            throw new InvalidUidException("Invalid RFC 9562 UUID version: {$version}.");
        }
    }

    /**
     * @param int<1, max> $length
     */
    private static function randomBytes(int $length, ?Randomizer $rng): string
    {
        if ($rng !== null) {
            return $rng->getBytes($length);
        }

        return (new Randomizer(new Secure()))->getBytes($length);
    }

    private static function randomInt16(?Randomizer $rng): int
    {
        if ($rng !== null) {
            return $rng->getInt(0, 0xFFFF);
        }

        return (new Randomizer(new Secure()))->getInt(0, 0xFFFF);
    }
}
