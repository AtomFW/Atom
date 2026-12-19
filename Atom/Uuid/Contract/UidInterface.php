<?php

declare(strict_types=1);

namespace Atom\Uuid\Contract;

use Atom\Filter\TypeConvertibleInterface;
use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;
use Stringable;
use Time\Duration;

/**
 * Base contract for all immutable Atom unique identifier value objects
 * (`Uuid`, `Ulid`, `TypeId`, `Ksuid`, `NanoId`, `SnowflakeId`).
 */
interface UidInterface extends TypeConvertibleInterface, Stringable, JsonSerializable
{
    /**
     * Returns the raw binary byte representation of the identifier.
     */
    public function toBinary(): string;

    /**
     * Returns the lowercase hexadecimal representation (optionally prefixed with `0x`).
     */
    public function toHex(bool $prefixed = false): string;

    /**
     * Returns the canonical human-readable string representation.
     */
    public function toString(): string;

    /**
     * Performs a constant-time equality check against another identifier or raw string.
     */
    public function equals(mixed $other): bool;

    /**
     * Returns the embedded Unix epoch timestamp in milliseconds, or `null` for non-temporal IDs.
     */
    public function getTimestampMs(): ?int;

    /**
     * Returns the embedded UTC creation timestamp, or `null` for non-temporal IDs.
     */
    public function getDateTime(): ?DateTimeImmutable;

    /**
     * Computes the elapsed PHP 8.6 `\Time\Duration` between the embedded timestamp and `$now`.
     */
    public function age(?DateTimeInterface $now = null): ?Duration;
}
