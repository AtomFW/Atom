<?php

declare(strict_types=1);

namespace Atom\Uuid\Contract;

/**
 * Contract for 128-bit (16-byte) binary-compatible identifiers (`Uuid` and `Ulid`).
 */
interface Binary128UidInterface extends UidInterface
{
    /**
     * Returns the canonical 36-character lowercase RFC 9562 (`8-4-4-4-12`) representation.
     */
    public function toRfc9562(): string;

    /**
     * Alias of `toRfc9562()` preserved for RFC 4122 / legacy caller compatibility.
     */
    public function toRfc4122(): string;

    /**
     * Returns the 26-character uppercase Crockford Base32 representation.
     */
    public function toBase32(): string;

    /**
     * Returns the 26-character lowercase Crockford Base32 representation.
     */
    public function toBase32Lower(): string;

    /**
     * Returns the 22-character Bitcoin-alphabet Base58 representation.
     */
    public function toBase58(): string;

    /**
     * Returns the 22-character alphanumeric Base62 representation.
     */
    public function toBase62(): string;

    /**
     * Returns the unpadded 22-character URL-safe Base64 representation.
     */
    public function toBase64Url(): string;

    /**
     * Lexicographically compares the underlying 128-bit unsigned value (`-1`, `0`, `1`).
     */
    public function compare(self $other): int;
}
