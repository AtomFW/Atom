<?php

declare(strict_types=1);

namespace Atom\Uuid\Enum;

/**
 * RFC 9562 Section 4.1 UUID variant classifications.
 */
enum UuidVariant: string
{
    case Ncs = 'ncs';
    case Rfc9562 = 'rfc9562';
    case Microsoft = 'microsoft';
    case Future = 'future';

    /**
     * Resolves the UUID variant from byte index 8 (`clock_seq_hi_and_reserved`).
     */
    public static function fromVariantByte(int $byte): self
    {
        $unsigned = $byte & 0xFF;

        if (($unsigned & 0x80) === 0x00) {
            return self::Ncs;
        }

        if (($unsigned & 0xC0) === 0x80) {
            return self::Rfc9562;
        }

        if (($unsigned & 0xE0) === 0xC0) {
            return self::Microsoft;
        }

        return self::Future;
    }

    /**
     * Returns true when this variant conforms to RFC 9562 / RFC 4122 (`0b10xx`).
     */
    public function isRfcStandard(): bool
    {
        return $this === self::Rfc9562;
    }
}
