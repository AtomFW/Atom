<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Description of a new table, filled in by a migration.
 *
 * Index and foreign key names may contain `{{prefix}}`; it is replaced by the table prefix.
 */
final class TableDefinition
{
    /** @var array<string, ColumnDefinition> */
    public private(set) array $columns = [];

    /** @var list<IndexDefinition> */
    public private(set) array $indexes = [];

    /** @var list<ForeignKeyDefinition> */
    public private(set) array $foreignKeys = [];

    public private(set) string $comment = '';

    /** Comparison of text columns that have no own collation. */
    public private(set) Collation $collation = Collation::Binary;

    /**
     * Adds an unsigned, automatically numbered primary key.
     */
    public function id(ColumnKind $kind = ColumnKind::BigInteger, string $name = 'id'): ColumnDefinition
    {
        return $this->add($name, $kind)->unsigned()->autoIncrement();
    }

    public function tinyInteger(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::TinyInteger);
    }

    public function smallInteger(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::SmallInteger);
    }

    public function mediumInteger(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::MediumInteger);
    }

    public function integer(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Integer);
    }

    public function bigInteger(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::BigInteger);
    }

    /**
     * Number 0 or 1.
     */
    public function flag(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Flag);
    }

    public function decimal(string $name, int $precision, int $scale): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Decimal, precision: $precision, scale: $scale);
    }

    public function double(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Double);
    }

    public function char(string $name, int $length): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Char, $length);
    }

    public function string(string $name, int $length = 255): ColumnDefinition
    {
        return $this->add($name, ColumnKind::String, $length);
    }

    /**
     * Text without a declared length. `$length` picks the size of the MySQL type (65535 bytes = `TEXT`).
     */
    public function text(string $name, int $length = 65535): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Text, $length);
    }

    /**
     * Binary data of a constant length.
     */
    public function binary(string $name, int $length): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Binary, $length);
    }

    /**
     * Binary data up to `$length` bytes.
     */
    public function varBinary(string $name, int $length): ColumnDefinition
    {
        return $this->add($name, ColumnKind::VarBinary, $length);
    }

    /**
     * UTC date and time; `$precision` is the number of digits after the second.
     */
    public function dateTime(string $name, int $precision = 3): ColumnDefinition
    {
        return $this->add($name, ColumnKind::DateTime, precision: \clamp($precision, 0, 6));
    }

    public function json(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Json);
    }

    /**
     * Point with two coordinates, see `Type\PointType`.
     */
    public function point(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnKind::Point);
    }

    /**
     * @param array<int|string, string|int|\SortDirection> $columns see `IndexDefinition`
     */
    public function index(array $columns, string $name): self
    {
        $this->indexes[] = new IndexDefinition($columns, $name);

        return $this;
    }

    /**
     * @param array<int|string, string|int|\SortDirection> $columns see `IndexDefinition`
     */
    public function unique(array $columns, string $name): self
    {
        $this->indexes[] = new IndexDefinition($columns, $name, isUnique: true);

        return $this;
    }

    public function foreign(string $column, string $referencedTable, string $referencedColumn, string $name): self
    {
        $this->foreignKeys[] = new ForeignKeyDefinition($column, $referencedTable, $referencedColumn, $name);

        return $this;
    }

    public function comment(string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    public function collation(Collation $collation): self
    {
        $this->collation = $collation;

        return $this;
    }

    /**
     * Every index of the table, together with the ones requested by `ColumnDefinition::unique()`.
     *
     * @return list<IndexDefinition>
     */
    public function allIndexes(): array
    {
        $fromColumns = [];
        foreach ($this->columns as $column) {
            if ($column->isUnique) {
                $fromColumns[] = new IndexDefinition([$column->name], isUnique: true);
            }
        }

        return [...$fromColumns, ...$this->indexes];
    }

    private function add(
        string $name,
        ColumnKind $kind,
        ?int $length = null,
        int $precision = 0,
        int $scale = 0,
    ): ColumnDefinition {
        if (isset($this->columns[$name])) {
            throw new \InvalidArgumentException("Column '{$name}' is already defined.");
        }

        return $this->columns[$name] = new ColumnDefinition($name, $kind, $length, $precision, $scale);
    }
}
