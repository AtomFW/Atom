<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Atom\DataBase\Database;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;

/**
 * Turns table descriptions into SQL of one database with the platform classes of Doctrine DBAL.
 *
 * It only builds statements and never connects, so SQL of a database can be checked without a server.
 */
final readonly class SchemaCompiler
{
    /** Longest text SQL Server and Oracle keep in an ordinary text column. */
    private const int LONGEST_INLINE_TEXT = 4000;

    private string $prefix;

    public function __construct(
        private AbstractPlatform $platform,
        string $prefix = '',
    ) {
        $this->prefix = Database::sanitizePrefix($prefix);
        SchemaTypes::teach($this->platform);
    }

    /**
     * @return non-empty-string
     */
    public function tableName(string $name): string
    {
        return $this->prefix . $this->identifier($name);
    }

    /**
     * Name of an index as this database stores it.
     *
     * MySQL, MariaDB and SQL Server keep index names per table. Elsewhere a name is unique in the whole schema,
     * so it gets the table name in front; otherwise `idx_country` of a second table would clash with the first one.
     */
    public function indexName(string $table, IndexDefinition $index): string
    {
        if ($index->name === null) {
            $columns = \implode('_', $index->columnNames());

            return $this->hasIndexNamesPerTable() ? $columns : $this->shorten("{$this->tableName($table)}_{$columns}");
        }

        return $this->namedIndex($table, $index->name);
    }

    /**
     * Same as `indexName()` for an index known only by its name.
     */
    public function namedIndex(string $table, string $name): string
    {
        if ($this->hasIndexNamesPerTable()) {
            return $this->interpolate($name);
        }

        $short = $this->identifier(\str_replace('{{prefix}}', '', $name));

        return $this->shorten("{$this->tableName($table)}_{$short}");
    }

    /**
     * Replaces `{{prefix}}` and checks that the result is a safe name.
     *
     * @return non-empty-string
     */
    public function interpolate(string $name): string
    {
        return $this->identifier(\str_replace('{{prefix}}', $this->prefix, $name));
    }

    /**
     * Statements that create a table with its foreign keys, without the indexes.
     *
     * @return list<string>
     */
    public function createTable(string $name, TableDefinition $definition): array
    {
        $editor = Table::editor()
            ->setQuotedName($this->tableName($name))
            ->setComment($definition->comment);

        $primary = [];
        foreach ($definition->columns as $column) {
            $editor->addColumn($this->column($column, $definition->collation));
            if ($column->isPrimary) {
                $primary[] = $this->identifier($column->name);
            }
        }

        if ($primary !== []) {
            $editor->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setQuotedColumnNames(...$primary)->create(),
            );
        }

        foreach ($definition->foreignKeys as $foreignKey) {
            $editor->addForeignKeyConstraint($this->constraint($foreignKey));
        }

        if ($this->platform instanceof AbstractMySQLPlatform) {
            $editor->setOptions([
                'engine' => 'InnoDB',
                'charset' => 'utf8mb4',
                'collation' => $definition->collation->nameFor($this->platform),
            ]);
        }

        return $this->platform->getCreateTableSQL($editor->create());
    }

    public function dropTable(string $name): string
    {
        return $this->platform->getDropTableSQL($this->quote($this->tableName($name)));
    }

    /**
     * @return list<string>
     */
    public function addColumn(string $table, ColumnDefinition $column, Collation $collation = Collation::Binary): array
    {
        $description = $this->column($column, $collation)->toArray(true);
        if ($this->platform instanceof SQLitePlatform) {
            // SQLite keeps this text as a part of the table, and a comment at its end hides the closing bracket.
            $description['comment'] = '';
        }
        $declaration = $this->platform->getColumnDeclarationSQL($this->quote($column->name), $description);
        $statements = ["ALTER TABLE {$this->quote($this->tableName($table))} ADD {$declaration}"];
        if ($column->comment !== '' && $this->platform->supportsCommentOnStatement()) {
            $statements[] = $this->platform->getCommentOnColumnSQL(
                $this->quote($this->tableName($table)),
                $this->quote($column->name),
                $column->comment,
            );
        }

        return $statements;
    }

    public function dropColumn(string $table, string $column): string
    {
        return "ALTER TABLE {$this->quote($this->tableName($table))} DROP COLUMN {$this->quote($column)}";
    }

    /**
     * Doctrine cannot describe the direction of an index column, so this statement is built here.
     */
    public function createIndex(string $table, IndexDefinition $index): string
    {
        $isMySql = $this->platform instanceof AbstractMySQLPlatform;
        $parts = [];
        foreach ($index->columns as $column => $option) {
            $parts[] = $this->quote($column) . match (true) {
                \is_int($option) => $isMySql ? "({$option})" : '',
                $option === \SortDirection::Descending => ' DESC',
                default => '',
            };
        }

        $kind = match (true) {
            $index->isUnique => 'UNIQUE ',
            $index->isSpatial && $isMySql => 'SPATIAL ',
            default => '',
        };
        $method = $index->isSpatial && $this->platform instanceof PostgreSQLPlatform ? ' USING gist' : '';

        $sql = \sprintf(
            'CREATE %sINDEX %s ON %s%s (%s)',
            $kind,
            $this->quote($this->indexName($table, $index)),
            $this->quote($this->tableName($table)),
            $method,
            \implode(', ', $parts),
        );

        if ($index->isUnique && $this->platform instanceof SQLServerPlatform) {
            // SQL Server treats NULL values as equal; every other database allows many of them.
            $filled = \array_map(fn(string $column): string => "{$this->quote($column)} IS NOT NULL", $index->columnNames());
            $sql .= ' WHERE ' . \implode(' AND ', $filled);
        }

        return $sql;
    }

    /**
     * Spatial indexes exist in MySQL, MariaDB and PostgreSQL; SQL Server needs known limits of the coordinates.
     */
    public function supportsIndex(IndexDefinition $index): bool
    {
        return !$index->isSpatial
            || $this->platform instanceof AbstractMySQLPlatform
            || $this->platform instanceof PostgreSQLPlatform;
    }

    public function dropIndex(string $table, string $storedName): string
    {
        return $this->platform->getDropIndexSQL($this->quote($storedName), $this->quote($this->tableName($table)));
    }

    /**
     * SQLite accepts foreign keys only while a table is being created.
     */
    public function supportsForeignKeyChanges(): bool
    {
        return !$this->platform instanceof SQLitePlatform;
    }

    public function addForeignKey(string $table, ForeignKeyDefinition $foreignKey): string
    {
        return $this->platform->getCreateForeignKeySQL(
            $this->constraint($foreignKey),
            $this->quote($this->tableName($table)),
        );
    }

    public function dropForeignKey(string $table, string $storedName): string
    {
        return $this->platform->getDropForeignKeySQL($this->quote($storedName), $this->quote($this->tableName($table)));
    }

    /**
     * Statements needed before and after adding rows with chosen numbers to an automatically numbered column.
     *
     * @return array{before: list<string>, after: list<string>}
     */
    public function aroundExplicitIds(string $table, string $column): array
    {
        $quotedTable = $this->quote($this->tableName($table));

        return match (true) {
            $this->platform instanceof PostgreSQLPlatform => [
                'before' => [],
                'after' => [\sprintf(
                    'SELECT setval(pg_get_serial_sequence(%s, %s), (SELECT MAX(%s) FROM %s))',
                    $this->platform->quoteStringLiteral($quotedTable),
                    $this->platform->quoteStringLiteral($column),
                    $this->quote($column),
                    $quotedTable,
                )],
            ],
            $this->platform instanceof SQLServerPlatform => [
                'before' => ["SET IDENTITY_INSERT {$quotedTable} ON"],
                'after' => ["SET IDENTITY_INSERT {$quotedTable} OFF"],
            ],
            default => ['before' => [], 'after' => []],
        };
    }

    private function hasIndexNamesPerTable(): bool
    {
        return $this->platform instanceof AbstractMySQLPlatform || $this->platform instanceof SQLServerPlatform;
    }

    private function constraint(ForeignKeyDefinition $foreignKey): ForeignKeyConstraint
    {
        return ForeignKeyConstraint::editor()
            ->setQuotedName($this->interpolate($foreignKey->name))
            ->setQuotedReferencingColumnNames($this->identifier($foreignKey->column))
            ->setQuotedReferencedTableName($this->tableName($foreignKey->referencedTable))
            ->setQuotedReferencedColumnNames($this->identifier($foreignKey->referencedColumn))
            ->create();
    }

    private function column(ColumnDefinition $column, Collation $tableCollation): Column
    {
        $editor = Column::editor()
            ->setQuotedName($this->identifier($column->name))
            ->setTypeName($this->typeName($column))
            ->setNotNull(!$column->isNullable)
            ->setAutoincrement($column->isAutoIncrement)
            ->setUnsigned($column->isUnsigned && $this->platform instanceof AbstractMySQLPlatform)
            ->setFixed($column->kind === ColumnKind::Char || $column->kind === ColumnKind::Binary)
            ->setLength($column->length)
            ->setComment($column->comment);

        if ($column->kind === ColumnKind::Decimal) {
            $editor->setPrecision($column->precision)->setScale($column->scale);
        }
        if ($column->defaultValue !== null) {
            $editor->setDefaultValue($column->defaultValue);
        }
        if ($column->kind->isText()) {
            $editor->setCollation(($column->collation ?? $tableCollation)->nameFor($this->platform));
        }

        $definition = $editor->create();
        if ($column->isGenerated()) {
            return $definition->edit()->setColumnDefinition($this->generatedColumn($column, $definition))->create();
        }

        return $definition;
    }

    private function typeName(ColumnDefinition $column): string
    {
        if ($column->kind->isInteger()) {
            return $this->platform instanceof AbstractMySQLPlatform
                ? self::mySqlInteger($column->kind)
                : self::integerWithSameRange($column->kind, $column->isUnsigned);
        }

        return match ($column->kind) {
            ColumnKind::Decimal => Types::DECIMAL,
            ColumnKind::Double => Types::FLOAT,
            ColumnKind::Char => Types::STRING,
            ColumnKind::String => $this->isTooLongForString($column) ? Types::TEXT : Types::STRING,
            ColumnKind::Text => Types::TEXT,
            ColumnKind::Binary, ColumnKind::VarBinary => Types::BINARY,
            ColumnKind::DateTime => SchemaTypes::dateTime($column->precision, $column->refreshesOnUpdate),
            ColumnKind::Json => $this->platform instanceof PostgreSQLPlatform ? Types::JSONB : Types::JSON,
            ColumnKind::Point => SchemaTypes::POINT,
            default => throw new \LogicException("Column kind '{$column->kind->name}' has no type."),
        };
    }

    private static function mySqlInteger(ColumnKind $kind): string
    {
        return match ($kind) {
            ColumnKind::TinyInteger => SchemaTypes::TINYINT,
            ColumnKind::Flag => SchemaTypes::FLAG,
            ColumnKind::SmallInteger => Types::SMALLINT,
            ColumnKind::MediumInteger => SchemaTypes::MEDIUMINT,
            ColumnKind::BigInteger => Types::BIGINT,
            default => Types::INTEGER,
        };
    }

    /**
     * Other databases have no unsigned numbers, so the next bigger type holds the same values.
     */
    private static function integerWithSameRange(ColumnKind $kind, bool $isUnsigned): string
    {
        return match ($kind) {
            ColumnKind::TinyInteger, ColumnKind::Flag => Types::SMALLINT,
            ColumnKind::SmallInteger => $isUnsigned ? Types::INTEGER : Types::SMALLINT,
            ColumnKind::MediumInteger => Types::INTEGER,
            ColumnKind::Integer => $isUnsigned ? Types::BIGINT : Types::INTEGER,
            default => Types::BIGINT,
        };
    }

    private function isTooLongForString(ColumnDefinition $column): bool
    {
        return ($column->length ?? 0) > self::LONGEST_INLINE_TEXT
            && ($this->platform instanceof SQLServerPlatform || $this->platform instanceof OraclePlatform);
    }

    /**
     * @return non-empty-string
     */
    private function generatedColumn(ColumnDefinition $column, Column $definition): string
    {
        $isMySql = $this->platform instanceof AbstractMySQLPlatform;
        $type = Type::getType($definition->getTypeName())
            ->getSQLDeclaration($definition->toArray(true), $this->platform);

        $expression = $column->nullStateOf !== null
            ? $this->nullStateExpression($this->quote($column->nullStateOf))
            : $this->sha256Expression($this->quote((string) $column->sha256Of));

        $sql = match (true) {
            $this->platform instanceof SQLServerPlatform => "AS ({$expression}) PERSISTED",
            $this->platform instanceof OraclePlatform => "{$type} GENERATED ALWAYS AS ({$expression}) VIRTUAL",
            default => "{$type} GENERATED ALWAYS AS ({$expression}) STORED",
        };

        return $isMySql && $column->comment !== ''
            ? $sql . ' COMMENT ' . $this->platform->quoteStringLiteral($column->comment)
            : $sql;
    }

    private function nullStateExpression(string $column): string
    {
        return $this->platform instanceof AbstractMySQLPlatform || $this->platform instanceof SQLitePlatform
            ? "({$column} IS NULL)"
            : "CASE WHEN {$column} IS NULL THEN 1 ELSE 0 END";
    }

    private function sha256Expression(string $column): string
    {
        return match (true) {
            $this->platform instanceof SQLitePlatform => $column,
            // The replacement keeps backslashes of the text from being read as escape sequences.
            $this->platform instanceof PostgreSQLPlatform => "sha256(CAST(replace({$column}, '\\', '\\\\') AS BYTEA))",
            $this->platform instanceof SQLServerPlatform => "CONVERT(BINARY(32), HASHBYTES('SHA2_256', {$column}))",
            $this->platform instanceof OraclePlatform => "STANDARD_HASH({$column}, 'SHA256')",
            default => "UNHEX(SHA2({$column}, 256))",
        };
    }

    private function shorten(string $name): string
    {
        $limit = $this->platform->getMaxIdentifierLength();

        return \strlen($name) <= $limit
            ? $name
            : \substr($name, 0, $limit - 9) . '_' . \hash('crc32b', $name);
    }

    private function quote(string $identifier): string
    {
        return $this->platform->quoteSingleIdentifier($identifier);
    }

    /**
     * @return non-empty-string
     */
    private function identifier(string $name): string
    {
        if (\preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Unsafe or invalid SQL identifier: '{$name}'.");
        }

        return $name;
    }
}
