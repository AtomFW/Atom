<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Doctrine\DBAL\Schema\DefaultExpression;

/**
 * One column of a table. Columns are `NOT NULL` unless `nullable()` was called.
 */
final class ColumnDefinition
{
    public private(set) bool $isUnsigned = false;

    public private(set) bool $isNullable = false;

    public private(set) bool $isAutoIncrement = false;

    public private(set) bool $isPrimary = false;

    /** Adds a unique index named by the database. */
    public private(set) bool $isUnique = false;

    /** MySQL and MariaDB refresh the value on every update; elsewhere the writing code sets it. */
    public private(set) bool $refreshesOnUpdate = false;

    public private(set) int|float|string|DefaultExpression|null $defaultValue = null;

    public private(set) ?Collation $collation = null;

    public private(set) string $comment = '';

    /** Column whose `NULL` state (1 or 0) the database stores here. */
    public private(set) ?string $nullStateOf = null;

    /** Text column whose SHA-256 the database stores here. */
    public private(set) ?string $sha256Of = null;

    public function __construct(
        public readonly string $name,
        public readonly ColumnKind $kind,
        public readonly ?int $length = null,
        public readonly int $precision = 0,
        public readonly int $scale = 0,
    ) {
    }

    public function unsigned(): self
    {
        $this->isUnsigned = true;

        return $this;
    }

    public function nullable(): self
    {
        $this->isNullable = true;

        return $this;
    }

    public function autoIncrement(): self
    {
        $this->isAutoIncrement = true;
        $this->isPrimary = true;

        return $this;
    }

    /**
     * Makes the column (or, when used on many columns, all of them together) the primary key.
     */
    public function primary(): self
    {
        $this->isPrimary = true;

        return $this;
    }

    public function unique(): self
    {
        $this->isUnique = true;

        return $this;
    }

    public function default(int|float|string|DefaultExpression $value): self
    {
        $this->defaultValue = $value;

        return $this;
    }

    /**
     * Fills the column with the current UTC time when a row is added.
     */
    public function useCurrent(): self
    {
        $this->defaultValue = new DefaultValue\CurrentTimestampDefault($this->precision);

        return $this;
    }

    /**
     * Refreshes the column on every update (MySQL and MariaDB only).
     */
    public function useCurrentOnUpdate(): self
    {
        $this->refreshesOnUpdate = true;

        return $this;
    }

    public function collation(Collation $collation): self
    {
        $this->collation = $collation;

        return $this;
    }

    public function comment(string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Makes the database store `1` when `$column` is `NULL` and `0` otherwise.
     */
    public function storedNullStateOf(string $column): self
    {
        $this->nullStateOf = $column;
        $this->isNullable = true;

        return $this;
    }

    /**
     * Makes the database store the binary SHA-256 of `$column`.
     *
     * SQLite has no hashing function and keeps the text itself, which is enough for a unique index.
     */
    public function storedSha256Of(string $column): self
    {
        $this->sha256Of = $column;
        $this->isNullable = true;

        return $this;
    }

    public function isGenerated(): bool
    {
        return $this->nullStateOf !== null || $this->sha256Of !== null;
    }
}
