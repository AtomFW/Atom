<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Stringable;
use UnexpectedValueException;

/**
 * Reads values of a known type from a row of the database. Null gives an empty text or zero.
 */
final readonly class Row
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(private array $values)
    {
    }

    public function string(string $column): string
    {
        return self::toString($this->values[$column]);
    }

    public function int(string $column): int
    {
        return self::toInt($this->values[$column]);
    }

    public function intOrNull(string $column): ?int
    {
        return $this->values[$column] === null ? null : $this->int($column);
    }

    /**
     * Yes or no kept as `true`, `1` or `'1'`, depending on the database.
     */
    public function isYes(string $column): bool
    {
        return $this->int($column) === 1;
    }

    /**
     * @throws UnexpectedValueException When the value is not a number, a text, yes or no
     */
    public static function toString(mixed $value): string
    {
        return $value === null || \is_scalar($value) || $value instanceof Stringable ? (string) $value : throw self::unexpected($value);
    }

    /**
     * @throws UnexpectedValueException When the value is not a number, a text, yes or no
     */
    public static function toInt(mixed $value): int
    {
        return $value === null || \is_scalar($value) ? (int) $value : throw self::unexpected($value);
    }

    private static function unexpected(mixed $value): UnexpectedValueException
    {
        return new UnexpectedValueException('The database gave a value of an unexpected type: ' . \get_debug_type($value) . '.');
    }
}
