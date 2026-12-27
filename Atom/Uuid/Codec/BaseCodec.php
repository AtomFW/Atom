<?php

declare(strict_types=1);

namespace Atom\Uuid\Codec;

use Atom\Uuid\Exception\InvalidUidException;

/**
 * Stateless, zero-extension 64-bit integer & arbitrary-byte base conversion engine
 * supporting Crockford Base32 (upper & lower), Bitcoin Base58, Base62, and URL-safe Base64.
 */
final readonly class BaseCodec
{
    public const string CROCKFORD_UPPER = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const string CROCKFORD_LOWER = '0123456789abcdefghjkmnpqrstvwxyz';
    public const string BASE58_BITCOIN = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    public const string BASE62_ALPHANUM = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /**
     * @var array<int|string, int>
     */
    private const array CROCKFORD_STRICT_MAP = [
        '0' => 0, '1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7,
        '8' => 8, '9' => 9,
        'A' => 10, 'B' => 11, 'C' => 12, 'D' => 13, 'E' => 14, 'F' => 15, 'G' => 16, 'H' => 17,
        'J' => 18, 'K' => 19, 'M' => 20, 'N' => 21, 'P' => 22, 'Q' => 23, 'R' => 24, 'S' => 25,
        'T' => 26, 'V' => 27, 'W' => 28, 'X' => 29, 'Y' => 30, 'Z' => 31,
        'a' => 10, 'b' => 11, 'c' => 12, 'd' => 13, 'e' => 14, 'f' => 15, 'g' => 16, 'h' => 17,
        'j' => 18, 'k' => 19, 'm' => 20, 'n' => 21, 'p' => 22, 'q' => 23, 'r' => 24, 's' => 25,
        't' => 26, 'v' => 27, 'w' => 28, 'x' => 29, 'y' => 30, 'z' => 31,
    ];

    /**
     * @var array<string, int>
     */
    private const array CROCKFORD_LENIENT_ALIASES = [
        'I' => 1, 'i' => 1,
        'L' => 1, 'l' => 1,
        'O' => 0, 'o' => 0,
    ];

    /**
     * Encodes 16 raw big-endian bytes (128 bits) into 26 Crockford Base32 characters in O(1) bit shifts.
     */
    public static function encodeCrockford128(string $bytes, bool $lowercase = false): string
    {
        if (\strlen($bytes) !== 16) {
            throw new InvalidUidException('Crockford 128-bit encoding requires exactly 16 bytes.');
        }

        $alphabet = $lowercase ? self::CROCKFORD_LOWER : self::CROCKFORD_UPPER;

        $v0 = (\ord($bytes[0]) << 40)
            | (\ord($bytes[1]) << 32)
            | (\ord($bytes[2]) << 24)
            | (\ord($bytes[3]) << 16)
            | (\ord($bytes[4]) << 8)
            | \ord($bytes[5]);

        $v1 = (\ord($bytes[6]) << 32)
            | (\ord($bytes[7]) << 24)
            | (\ord($bytes[8]) << 16)
            | (\ord($bytes[9]) << 8)
            | \ord($bytes[10]);

        $v2 = (\ord($bytes[11]) << 32)
            | (\ord($bytes[12]) << 24)
            | (\ord($bytes[13]) << 16)
            | (\ord($bytes[14]) << 8)
            | \ord($bytes[15]);

        return $alphabet[($v0 >> 45) & 0x1F]
            . $alphabet[($v0 >> 40) & 0x1F]
            . $alphabet[($v0 >> 35) & 0x1F]
            . $alphabet[($v0 >> 30) & 0x1F]
            . $alphabet[($v0 >> 25) & 0x1F]
            . $alphabet[($v0 >> 20) & 0x1F]
            . $alphabet[($v0 >> 15) & 0x1F]
            . $alphabet[($v0 >> 10) & 0x1F]
            . $alphabet[($v0 >> 5) & 0x1F]
            . $alphabet[$v0 & 0x1F]
            . $alphabet[($v1 >> 35) & 0x1F]
            . $alphabet[($v1 >> 30) & 0x1F]
            . $alphabet[($v1 >> 25) & 0x1F]
            . $alphabet[($v1 >> 20) & 0x1F]
            . $alphabet[($v1 >> 15) & 0x1F]
            . $alphabet[($v1 >> 10) & 0x1F]
            . $alphabet[($v1 >> 5) & 0x1F]
            . $alphabet[$v1 & 0x1F]
            . $alphabet[($v2 >> 35) & 0x1F]
            . $alphabet[($v2 >> 30) & 0x1F]
            . $alphabet[($v2 >> 25) & 0x1F]
            . $alphabet[($v2 >> 20) & 0x1F]
            . $alphabet[($v2 >> 15) & 0x1F]
            . $alphabet[($v2 >> 10) & 0x1F]
            . $alphabet[($v2 >> 5) & 0x1F]
            . $alphabet[$v2 & 0x1F];
    }

    /**
     * Decodes a 26-character Crockford Base32 string into 16 raw big-endian bytes.
     */
    public static function decodeCrockford128(
        string $encoded,
        bool $lenient = false,
        bool $requireLowercase = false,
    ): string {
        $normalized = $lenient ? \str_replace('-', '', \trim($encoded)) : $encoded;
        if (\strlen($normalized) !== 26) {
            throw new InvalidUidException("Invalid Crockford Base32 length: expected 26 characters, got " . \strlen($normalized) . '.');
        }

        if ($requireLowercase && \strtolower($normalized) !== $normalized) {
            throw new InvalidUidException('Lowercase Crockford Base32 required.');
        }

        $d = [];
        for ($i = 0; $i < 26; $i++) {
            $ch = $normalized[$i];
            $val = self::CROCKFORD_STRICT_MAP[$ch]
                ?? ($lenient ? (self::CROCKFORD_LENIENT_ALIASES[$ch] ?? null) : null);

            if ($val === null) {
                throw new InvalidUidException("Invalid Crockford Base32 character '{$ch}' at index {$i}.");
            }
            $d[] = $val;
        }

        if ($d[0] > 7) {
            throw new InvalidUidException('Crockford Base32 value overflows 128 bits (leading character > 7).');
        }

        $v0 = ($d[0] << 45)
            | ($d[1] << 40)
            | ($d[2] << 35)
            | ($d[3] << 30)
            | ($d[4] << 25)
            | ($d[5] << 20)
            | ($d[6] << 15)
            | ($d[7] << 10)
            | ($d[8] << 5)
            | $d[9];

        $v1 = ($d[10] << 35)
            | ($d[11] << 30)
            | ($d[12] << 25)
            | ($d[13] << 20)
            | ($d[14] << 15)
            | ($d[15] << 10)
            | ($d[16] << 5)
            | $d[17];

        $v2 = ($d[18] << 35)
            | ($d[19] << 30)
            | ($d[20] << 25)
            | ($d[21] << 20)
            | ($d[22] << 15)
            | ($d[23] << 10)
            | ($d[24] << 5)
            | $d[25];

        return \chr(($v0 >> 40) & 0xFF)
            . \chr(($v0 >> 32) & 0xFF)
            . \chr(($v0 >> 24) & 0xFF)
            . \chr(($v0 >> 16) & 0xFF)
            . \chr(($v0 >> 8) & 0xFF)
            . \chr($v0 & 0xFF)
            . \chr(($v1 >> 32) & 0xFF)
            . \chr(($v1 >> 24) & 0xFF)
            . \chr(($v1 >> 16) & 0xFF)
            . \chr(($v1 >> 8) & 0xFF)
            . \chr($v1 & 0xFF)
            . \chr(($v2 >> 32) & 0xFF)
            . \chr(($v2 >> 24) & 0xFF)
            . \chr(($v2 >> 16) & 0xFF)
            . \chr(($v2 >> 8) & 0xFF)
            . \chr($v2 & 0xFF);
    }

    /**
     * Encodes arbitrary big-endian bytes into `$alphabet` (e.g. Base58 or Base62).
     */
    public static function encodeBytes(string $bytes, string $alphabet, int $fixedLength = 0): string
    {
        $base = \strlen($alphabet);
        if ($base < 2) {
            throw new InvalidUidException('Codec alphabet must contain at least 2 symbols.');
        }

        if ($bytes === '') {
            return $fixedLength > 0 ? \str_repeat($alphabet[0], $fixedLength) : '';
        }

        /** @var list<int> $digits */
        $digits = [0];
        $byteLen = \strlen($bytes);

        for ($i = 0; $i < $byteLen; $i++) {
            $carry = \ord($bytes[$i]);
            $digitCount = \count($digits);
            for ($j = 0; $j < $digitCount; $j++) {
                $carry += $digits[$j] * 256;
                $digits[$j] = $carry % $base;
                $carry = \intdiv($carry, $base);
            }
            while ($carry > 0) {
                $digits[] = $carry % $base;
                $carry = \intdiv($carry, $base);
            }
        }

        $usedDigits = \count($digits);
        if ($fixedLength > 0) {
            if ($usedDigits > $fixedLength) {
                throw new InvalidUidException("Encoded value exceeds fixed target length of {$fixedLength} characters.");
            }
            $out = '';
            for ($k = $fixedLength - 1; $k >= 0; $k--) {
                $out .= $alphabet[$digits[$k] ?? 0];
            }
            return $out;
        }

        $leadingZeros = 0;
        for ($i = 0; $i < $byteLen && $bytes[$i] === "\x00"; $i++) {
            $leadingZeros++;
        }

        $isAllZero = ($usedDigits === 1 && $digits[0] === 0);
        $out = \str_repeat($alphabet[0], $isAllZero ? $byteLen : $leadingZeros);
        if (!$isAllZero) {
            for ($k = $usedDigits - 1; $k >= 0; $k--) {
                $out .= $alphabet[$digits[$k]];
            }
        }

        return $out;
    }

    /**
     * Decodes a Base-N string (`$alphabet`) into an exact `$targetByteLength` big-endian byte string.
     */
    public static function decodeToBytes(string $encoded, string $alphabet, int $targetByteLength): string
    {
        $base = \strlen($alphabet);
        if ($base < 2 || $targetByteLength < 1) {
            throw new InvalidUidException('Invalid alphabet or target byte length.');
        }

        if ($encoded === '') {
            throw new InvalidUidException('Cannot decode empty encoded identifier.');
        }

        /** @var list<int> $bytes */
        $bytes = [0];
        $inLen = \strlen($encoded);

        for ($i = 0; $i < $inLen; $i++) {
            $ch = $encoded[$i];
            $val = \strpos($alphabet, $ch);
            if ($val === false) {
                throw new InvalidUidException("Invalid character '{$ch}' at index {$i} for base-{$base} alphabet.");
            }

            $carry = $val;
            $bCount = \count($bytes);
            for ($j = 0; $j < $bCount; $j++) {
                $carry += $bytes[$j] * $base;
                $bytes[$j] = $carry & 0xFF;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $bytes[] = $carry & 0xFF;
                $carry >>= 8;
            }
        }

        $actualBytes = \count($bytes);
        if ($actualBytes > $targetByteLength) {
            throw new InvalidUidException("Decoded base-{$base} value overflows {$targetByteLength}-byte width.");
        }

        $out = '';
        for ($k = $targetByteLength - 1; $k >= 0; $k--) {
            $out .= \chr(($bytes[$k] ?? 0) & 0xFF);
        }

        return $out;
    }

    /**
     * Encodes a non-negative 63-bit integer into compact Base62 / Base58 without byte padding.
     */
    public static function encodeInt64(int $value, string $alphabet = self::BASE62_ALPHANUM): string
    {
        if ($value < 0) {
            throw new InvalidUidException('Unsigned 63-bit integer expected for encodeInt64().');
        }

        $base = \strlen($alphabet);
        if ($base < 2) {
            throw new InvalidUidException('Alphabet must contain at least 2 symbols.');
        }

        if ($value === 0) {
            return $alphabet[0];
        }

        $out = '';
        $rem = $value;
        while ($rem > 0) {
            $out = $alphabet[$rem % $base] . $out;
            $rem = \intdiv($rem, $base);
        }

        return $out;
    }

    /**
     * Decodes a Base62 / Base58 string back into a non-negative 63-bit PHP integer with overflow detection.
     */
    public static function decodeInt64(string $encoded, string $alphabet = self::BASE62_ALPHANUM): int
    {
        $base = \strlen($alphabet);
        if ($encoded === '' || $base < 2) {
            throw new InvalidUidException('Invalid encoded integer or alphabet.');
        }

        $maxBeforeMul = \intdiv(\PHP_INT_MAX, $base);
        $acc = 0;
        $len = \strlen($encoded);

        for ($i = 0; $i < $len; $i++) {
            $ch = $encoded[$i];
            $digit = \strpos($alphabet, $ch);
            if ($digit === false) {
                throw new InvalidUidException("Invalid character '{$ch}' in encoded 64-bit ID.");
            }

            if ($acc > $maxBeforeMul || ($acc === $maxBeforeMul && $digit > (\PHP_INT_MAX % $base))) {
                throw new InvalidUidException('Encoded integer overflows signed 64-bit PHP_INT_MAX.');
            }

            $acc = ($acc * $base) + $digit;
        }

        return $acc;
    }

    /**
     * Encodes raw bytes into unpadded RFC 4648 URL-safe Base64.
     */
    public static function encodeBase64Url(string $bytes): string
    {
        return $bytes
            |> \base64_encode(...)
            |> \strtr(?, '+/', '-_')
            |> \rtrim(?, '=');
    }

    /**
     * Decodes an unpadded URL-safe Base64 string into `$expectedBytes` raw bytes.
     */
    public static function decodeBase64Url(string $encoded, int $expectedBytes = 16): string
    {
        if (\preg_match('/^[A-Za-z0-9_-]+$/', $encoded) !== 1) {
            throw new InvalidUidException('Invalid URL-safe Base64 characters.');
        }

        $padLen = (4 - (\strlen($encoded) % 4)) % 4;
        $padded = \strtr($encoded, '-_', '+/') . \str_repeat('=', $padLen);
        $decoded = \base64_decode($padded, true);

        if ($decoded === false || \strlen($decoded) !== $expectedBytes) {
            throw new InvalidUidException("Invalid Base64Url length: expected {$expectedBytes} decoded bytes.");
        }

        if (self::encodeBase64Url($decoded) !== $encoded) {
            throw new InvalidUidException('Non-canonical trailing bits in Base64Url identifier.');
        }

        return $decoded;
    }
}
