<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Atom\DataBase\Row;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;

/**
 * Reads the schema through the schema manager of Doctrine DBAL. Names are compared without regard to letter case.
 */
final readonly class SchemaInspector implements SchemaInspectorInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function tableExists(string $table): bool
    {
        return $table !== '' && self::contains($this->tableNames(), $table);
    }

    /**
     * Tables of the current schema.
     *
     * @return list<string>
     */
    public function tableNames(): array
    {
        $names = [];
        foreach ($this->manager()->introspectTableNames() as $name) {
            if ($name->getQualifier() === null) {
                $names[] = $name->getUnqualifiedName()->getValue();
            }
        }

        return $names;
    }

    #[\Override]
    public function columnExists(string $table, string $column): bool
    {
        return self::contains($this->columnNames($table), $column);
    }

    /**
     * Columns of the table, also the ones computed by the database.
     *
     * @return list<string>
     */
    public function columnNames(string $table): array
    {
        if ($table === '' || !$this->tableExists($table)) {
            return [];
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // Doctrine reads `table_info`, which leaves out generated columns. 1 marks internal columns of virtual tables.
            return \array_map(Row::toString(...), $this->connection->fetchFirstColumn(
                'SELECT name FROM pragma_table_xinfo(?) WHERE hidden <> 1 ORDER BY cid',
                [$table],
            ));
        }

        $names = [];
        foreach ($this->manager()->introspectTableColumnsByQuotedName($table) as $column) {
            $names[] = $column->getObjectName()->getIdentifier()->getValue();
        }

        return $names;
    }

    /**
     * Tells whether the column keeps texts rather than numbers or dates.
     */
    public function isTextColumn(string $table, string $column): bool
    {
        foreach ($table !== '' && $this->tableExists($table) ? $this->manager()->introspectTableColumnsByQuotedName($table) : [] as $found) {
            if (self::contains([$found->getObjectName()->getIdentifier()->getValue()], $column)) {
                return $found->getType() instanceof StringType || $found->getType() instanceof TextType;
            }
        }

        return false;
    }

    #[\Override]
    public function indexExists(string $table, string $index): bool
    {
        return self::contains($this->indexNames($table), $index);
    }

    /**
     * Names of the indexes of a table, without the primary key.
     *
     * @return list<string>
     */
    public function indexNames(string $table): array
    {
        if ($table === '' || !$this->tableExists($table)) {
            return [];
        }

        $names = [];
        foreach ($this->manager()->introspectTableIndexesByQuotedName($table) as $index) {
            $names[] = $index->getObjectName()->getIdentifier()->getValue();
        }

        return $names;
    }

    #[\Override]
    public function foreignKeyExists(string $table, string $constraint): bool
    {
        return self::contains(
            \array_map(static fn(ForeignKeyConstraint $key): string => self::foreignKeyName($key), $this->foreignKeys($table)),
            $constraint,
        );
    }

    #[\Override]
    public function relationExists(string $table, string $column, string $referencedTable, string $referencedColumn): bool
    {
        foreach ($this->foreignKeys($table) as $key) {
            if (
                self::matches(self::names($key->getReferencingColumnNames()), $column)
                && self::contains([$key->getReferencedTableName()->getUnqualifiedName()->getValue()], $referencedTable)
                && self::matches(self::names($key->getReferencedColumnNames()), $referencedColumn)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Names of the constraints that start in `$column`.
     *
     * @return list<string>
     */
    public function foreignKeysOfColumn(string $table, string $column): array
    {
        $names = [];
        foreach ($this->foreignKeys($table) as $key) {
            $name = self::foreignKeyName($key);
            if ($name !== '' && self::matches(self::names($key->getReferencingColumnNames()), $column)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Tables that `$table` points to with its foreign keys.
     *
     * @return list<string>
     */
    public function referencedTables(string $table): array
    {
        return \array_values(\array_unique(\array_map(
            static fn(ForeignKeyConstraint $key): string => $key->getReferencedTableName()->getUnqualifiedName()->getValue(),
            $this->foreignKeys($table),
        )));
    }

    #[\Override]
    public function hasOrphans(string $table, string $column, string $referencedTable, string $referencedColumn): bool
    {
        $child = 'c.' . $this->quote($column);
        $parent = 'p.' . $this->quote($referencedColumn);
        $query = $this->connection->createQueryBuilder();
        $result = $query
            ->select('1')
            ->from($this->quote($table), 'c')
            ->leftJoin('c', $this->quote($referencedTable), 'p', "{$parent} = {$child}")
            ->where($query->expr()->isNotNull($child))
            ->andWhere($query->expr()->isNull($parent))
            ->setMaxResults(1)
            ->executeQuery();

        try {
            return $result->fetchOne() !== false;
        } finally {
            $result->free();
        }
    }

    #[\Override]
    public function hasDuplicates(string $table, array $columns): bool
    {
        if ($columns === [] || !$this->tableExists($table)) {
            return false;
        }

        $quoted = \array_map($this->quote(...), $columns);
        $query = $this->connection->createQueryBuilder();
        $query->select('1')->from($this->quote($table))->groupBy(...$quoted)->having('COUNT(*) > 1')->setMaxResults(1);
        foreach ($quoted as $column) {
            $query->andWhere($query->expr()->isNotNull($column));
        }

        $result = $query->executeQuery();
        try {
            return $result->fetchOne() !== false;
        } finally {
            $result->free();
        }
    }

    /**
     * @return list<ForeignKeyConstraint>
     */
    private function foreignKeys(string $table): array
    {
        return $table !== '' && $this->tableExists($table)
            ? $this->manager()->introspectTableForeignKeyConstraintsByQuotedName($table)
            : [];
    }

    private static function foreignKeyName(ForeignKeyConstraint $key): string
    {
        return $key->getObjectName()?->getIdentifier()->getValue() ?? '';
    }

    /**
     * @param array<\Doctrine\DBAL\Schema\Name\UnqualifiedName> $names
     * @return list<string>
     */
    private static function names(array $names): array
    {
        return \array_values(\array_map(static fn($name): string => $name->getIdentifier()->getValue(), $names));
    }

    /**
     * @param list<string> $names
     */
    private static function matches(array $names, string $only): bool
    {
        return \count($names) === 1 && self::contains($names, $only);
    }

    /**
     * @param list<string> $names
     */
    private static function contains(array $names, string $wanted): bool
    {
        return \array_any($names, static fn(string $name): bool => \strcasecmp($name, $wanted) === 0);
    }

    private function quote(string $identifier): string
    {
        return $this->connection->quoteSingleIdentifier($identifier);
    }

    /**
     * @return AbstractSchemaManager<AbstractPlatform>
     */
    private function manager(): AbstractSchemaManager
    {
        SchemaTypes::teach($this->connection->getDatabasePlatform());

        return $this->connection->createSchemaManager();
    }
}
