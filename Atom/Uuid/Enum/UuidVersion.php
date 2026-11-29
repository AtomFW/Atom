<?php

declare(strict_types=1);

namespace Atom\Uuid\Enum;

/**
 * RFC 9562 UUID version numbers (`1` through `8`).
 */
enum UuidVersion: int
{
    case V1 = 1;
    case V2 = 2;
    case V3 = 3;
    case V4 = 4;
    case V5 = 5;
    case V6 = 6;
    case V7 = 7;
    case V8 = 8;

    /**
     * Returns true if the version carries a standard RFC 9562 timestamp (`v1`, `v6`, `v7`).
     */
    public function isTimeBased(): bool
    {
        return match ($this) {
            self::V1, self::V6, self::V7 => true,
            default => false,
        };
    }

    /**
     * Returns true if the version is deterministic name-based (`v3`, `v5`).
     */
    public function isNameBased(): bool
    {
        return $this === self::V3 || $this === self::V5;
    }

    /**
     * Returns true if the version is purely random (`v4`).
     */
    public function isRandomBased(): bool
    {
        return $this === self::V4;
    }

    /**
     * Returns true if the version is lexicographically K-sortable by creation time (`v6`, `v7`).
     */
    public function isKOrdered(): bool
    {
        return $this === self::V6 || $this === self::V7;
    }

    /**
     * Returns a concise RFC 9562 description of the UUID version.
     */
    public function description(): string
    {
        return match ($this) {
            self::V1 => 'Gregorian time-based UUID',
            self::V2 => 'DCE Security UUID',
            self::V3 => 'MD5 name-based UUID',
            self::V4 => 'CSPRNG random UUID',
            self::V5 => 'SHA-1 name-based UUID',
            self::V6 => 'Reordered Gregorian K-sortable UUID',
            self::V7 => 'Unix Epoch millisecond K-sortable UUID',
            self::V8 => 'Custom / Cryptographic / Sharded UUID',
        };
    }
}
