<?php

declare(strict_types=1);

namespace Atom\Uuid;

use Atom\Uuid\Contract\UidInterface;
use Atom\Uuid\Exception\InvalidUidException;
use DateTimeImmutable;
use DateTimeInterface;
use Random\Engine\Secure;
use Random\Randomizer;
use Time\Duration;

/**
 * Unbiased, URL-safe, cryptographically secure compact string identifier (`NanoID`).
 *
 * Uses exact bit-mask rejection sampling over CSPRNG bytes to guarantee 0% modulo bias.
 */
final readonly class NanoId implements UidInterface
{
    public const int DEFAULT_SIZE = 21;
    public const string ALPHABET_URL_SAFE = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz-';
    public const string ALPHABET_ALPHANUMERIC = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    public const string ALPHABET_NO_LOOKALIKES = '346789ABCDEFGHJKLMNPQRTUVWXYabcdefghijkmnpqrtwxyz';
    public const string ALPHABET_LOWERCASE = '0123456789abcdefghijklmnopqrstuvwxyz';
    public const string ALPHABET_CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const string ALPHABET_HEX = '0123456789abcdef';

    public string $value;

    public function __construct(?string $nanoId = null, int $size = self::DEFAULT_SIZE, string $alphabet = self::ALPHABET_URL_SAFE)
    {
        if ($nanoId === null) {
            $this->value = self::string($size, $alphabet);
            return;
        }

        if ($nanoId === '' || \preg_match('/[\x00-\x1F\x7F\s]/', $nanoId) === 1) {
            throw new InvalidUidException('NanoId value must be a non-empty printable token without whitespace.');
        }

        $this->value = $nanoId;
    }

    /**
     * Generates a `NanoId` value object using unbiased bit-masked CSPRNG sampling.
     */
    public static function generate(
        int $size = self::DEFAULT_SIZE,
        string $alphabet = self::ALPHABET_URL_SAFE,
        ?Randomizer $rng = null,
    ): self {
        return new self(self::string($size, $alphabet, $rng));
    }

    /**
     * Generates a raw NanoID string directly without object wrapper overhead.
     */
    public static function string(
        int $size = self::DEFAULT_SIZE,
        string $alphabet = self::ALPHABET_URL_SAFE,
        ?Randomizer $rng = null,
    ): string {
        if ($size < 1 || $size > 4096) {
            throw new InvalidUidException('NanoId size must be between 1 and 4096 characters.');
        }

        $alphabetLen = \strlen($alphabet);
        if ($alphabetLen < 2 || $alphabetLen > 256) {
            throw new InvalidUidException('NanoId alphabet must contain between 2 and 256 ASCII characters.');
        }

        $randomizer = $rng ?? new Randomizer(new Secure());

        // Fast path when alphabet size is an exact power of two (e.g. 64 URL_SAFE, 32 CROCKFORD, 16 HEX)
        if (($alphabetLen & ($alphabetLen - 1)) === 0) {
            $mask = $alphabetLen - 1;
            $bytes = $randomizer->getBytes($size);
            $id = '';
            for ($i = 0; $i < $size; $i++) {
                $id .= $alphabet[\ord($bytes[$i]) & $mask];
            }
            return $id;
        }

        $mask = (2 << (int) \floor(\log($alphabetLen - 1, 2))) - 1;
        $step = \clamp((int) \ceil((1.6 * $mask * $size) / $alphabetLen), 1, 8192);
        $id = '';

        while (\strlen($id) < $size) {
            $bytes = $randomizer->getBytes($step);
            for ($i = 0; $i < $step; $i++) {
                $idx = \ord($bytes[$i]) & $mask;
                if ($idx < $alphabetLen) {
                    $id .= $alphabet[$idx];
                    if (\strlen($id) === $size) {
                        return $id;
                    }
                }
            }
        }

        return $id;
    }

    /**
     * Computes the Shannon entropy in bits (`size * log2(|alphabet|)`) for collision analysis.
     */
    public static function entropyBits(int $size = self::DEFAULT_SIZE, string $alphabet = self::ALPHABET_URL_SAFE): float
    {
        $uniqueChars = \count(\array_unique(\str_split($alphabet)));
        if ($size < 1 || $uniqueChars < 2) {
            return 0.0;
        }

        return $size * \log($uniqueChars, 2);
    }

    /**
     * Validates that `$value` fits length bounds and exclusively uses characters from `$alphabet`.
     */
    public static function isValid(
        string $value,
        int $minLength = 1,
        int $maxLength = 255,
        string $alphabet = self::ALPHABET_URL_SAFE,
    ): bool {
        $len = \strlen($value);
        if ($len < $minLength || $len > $maxLength) {
            return false;
        }

        return \strspn($value, $alphabet) === $len;
    }

    #[\Override]
    public static function fromDatabase(mixed $value): static
    {
        if ($value instanceof self) {
            return $value;
        }

        if (\is_string($value)) {
            $trimmed = \trim($value);
            return $trimmed === '' ? new self() : new self($trimmed);
        }

        throw new InvalidUidException('Cannot hydrate NanoId from value of type ' . \get_debug_type($value));
    }

    #[\Override]
    public static function fromForm(mixed $value): static
    {
        return self::fromDatabase($value);
    }

    #[\Override]
    public function toDatabase(): string
    {
        return $this->value;
    }

    #[\Override]
    public function toBinary(): string
    {
        return $this->value;
    }

    #[\Override]
    public function toHex(bool $prefixed = false): string
    {
        return ($prefixed ? '0x' : '') . \bin2hex($this->value);
    }

    #[\Override]
    public function toString(): string
    {
        return $this->value;
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->value;
    }

    #[\Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }

    #[\Override]
    public function getTimestampMs(): ?int
    {
        return null;
    }

    #[\Override]
    public function getDateTime(): ?DateTimeImmutable
    {
        return null;
    }

    #[\Override]
    public function age(?DateTimeInterface $now = null): ?Duration
    {
        return null;
    }

    #[\Override]
    public function equals(mixed $other): bool
    {
        if ($other instanceof self) {
            return \hash_equals($this->value, $other->value);
        }

        if (\is_string($other)) {
            return \hash_equals($this->value, $other);
        }

        return false;
    }
}
