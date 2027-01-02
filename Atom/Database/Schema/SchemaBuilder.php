<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Atom\Atom;
use Atom\DataBase\Database;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Changes the database schema from migrations.
 *
 * Table names are given without the prefix. Every step first checks what already exists, so a migration can be
 * repeated after a failure and never replaces existing tables or rows.
 */
final class SchemaBuilder
{
    /** @var list<string> Statements run (or, in a preview, only collected) so far */
    public private(set) array $statements = [];

    private readonly SchemaCompiler $compiler;

    private readonly ?SchemaInspector $inspector;

    private function __construct(
        AbstractPlatform $platform,
        private readonly ?Database $database,
        public readonly MigrationContext $context,
        string $prefix,
    ) {
        $this->compiler = new SchemaCompiler($platform, $prefix);
        $this->inspector = $database !== null ? new SchemaInspector($database) : null;
    }

    public static function forDatabase(Database $database, ?MigrationContext $context = null): self
    {
        return new self(
            $database->getDatabasePlatform(),
            $database,
            $context ?? new MigrationContext(),
            $database->getTablePrefix(),
        );
    }

    /**
     * Collects the statements for an empty database of the given kind without connecting to it. Rows are left out.
     */
    public static function preview(AbstractPlatform $platform, string $prefix = '', ?MigrationContext $context = null): self
    {
        return new self($platform, null, $context ?? new MigrationContext(), $prefix);
    }

    /**
     * Database of this migration for steps that this class does not cover.
     */
    public function database(): Database
    {
        return $this->database ?? throw new \LogicException('A schema preview has no database.');
    }

    /**
     * @phpstan-impure Another process may create the table at any moment.
     */
    public function hasTable(string $table): bool
    {
        return $this->inspector?->tableExists($this->compiler->tableName($table)) ?? false;
    }

    public function hasColumn(string $table, string $column): bool
    {
        return $this->inspector?->columnExists($this->compiler->tableName($table), $column) ?? false;
    }

    public function hasIndex(string $table, string $name): bool
    {
        return $this->storedIndexName($table, $name) !== null;
    }

    /**
     * Creates a table with its indexes. An existing table stays as it is.
     *
     * @param callable(TableDefinition): mixed $describe
     */
    public function createTable(string $table, callable $describe): void
    {
        if ($this->hasTable($table)) {
            return;
        }

        $definition = new TableDefinition();
        $describe($definition);

        try {
            $this->runAll($this->compiler->createTable($table, $definition));
        } catch (TableExistsException) {
            // Another process created it in the meantime.
            return;
        } catch (UniqueConstraintViolationException $e) {
            // PostgreSQL reports it this way when both processes create the table at the same moment.
            if ($this->hasTable($table)) {
                return;
            }

            throw $e;
        }

        try {
            foreach ($definition->allIndexes() as $index) {
                if ($this->compiler->supportsIndex($index)) {
                    $this->run($this->compiler->createIndex($table, $index));
                }
            }
        } catch (\Throwable $e) {
            // Without this the next attempt would find the table and never add the missing indexes.
            $this->run($this->compiler->dropTable($table));

            throw $e;
        }
    }

    public function dropTable(string $table): void
    {
        if ($this->isPreview() || $this->hasTable($table)) {
            $this->run($this->compiler->dropTable($table));
        }
    }

    /**
     * Adds the columns described in the callback that the table does not have yet.
     *
     * @param callable(TableDefinition): mixed $describe
     */
    public function addColumns(string $table, callable $describe): void
    {
        if (!$this->isPreview() && !$this->hasTable($table)) {
            return;
        }

        $definition = new TableDefinition();
        $describe($definition);

        foreach ($definition->columns as $column) {
            if (!$this->hasColumn($table, $column->name)) {
                $this->runAll($this->compiler->addColumn($table, $column, $definition->collation));
            }
        }
    }

    public function dropColumns(string $table, string ...$columns): void
    {
        foreach ($columns as $column) {
            if ($this->isPreview() || $this->hasColumn($table, $column)) {
                $this->run($this->compiler->dropColumn($table, $column));
            }
        }
    }

    /**
     * Adds an index. When the application has removed one of its columns, the table stays without it and the log
     * gets a warning.
     *
     * @param array<int|string, string|int|\SortDirection> $columns see `IndexDefinition`
     */
    public function addIndex(string $table, array $columns, string $name): void
    {
        $this->createIndex($table, new IndexDefinition($columns, $name));
    }

    /**
     * Adds a unique index. A table that already repeats these values stays without it, the same as in `addIndex()`.
     *
     * @param array<int|string, string|int|\SortDirection> $columns see `IndexDefinition`
     */
    public function addUnique(string $table, array $columns, string $name): void
    {
        $this->createIndex($table, new IndexDefinition($columns, $name, isUnique: true));
    }

    /**
     * Adds an index for searching by place on databases that have one.
     */
    public function addSpatialIndex(string $table, string $column, string $name): void
    {
        $this->createIndex($table, new IndexDefinition([$column], $name, isSpatial: true));
    }

    public function dropIndexes(string $table, string ...$names): void
    {
        foreach ($names as $name) {
            $storedName = $this->isPreview() ? $this->compiler->namedIndex($table, $name) : $this->storedIndexName($table, $name);
            if ($storedName !== null) {
                $this->run($this->compiler->dropIndex($table, $storedName));
            }
        }
    }

    /**
     * Adds a relation between tables. It is left out when the same relation exists, when rows without a match
     * would break it, and on SQLite, which takes relations only while a table is being created.
     */
    public function addForeignKey(
        string $table,
        string $column,
        string $referencedTable,
        string $referencedColumn,
        string $name,
    ): void {
        if (!$this->compiler->supportsForeignKeyChanges()) {
            return;
        }

        if ($this->inspector !== null) {
            $from = $this->compiler->tableName($table);
            $to = $this->compiler->tableName($referencedTable);
            if (
                !$this->inspector->tableExists($from)
                || !$this->inspector->tableExists($to)
                || $this->inspector->foreignKeyExists($from, $this->compiler->interpolate($name))
                || $this->inspector->relationExists($from, $column, $to, $referencedColumn)
                || $this->inspector->hasOrphans($from, $column, $to, $referencedColumn)
            ) {
                return;
            }
        }

        $this->run($this->compiler->addForeignKey(
            $table,
            new ForeignKeyDefinition($column, $referencedTable, $referencedColumn, $name),
        ));
    }

    public function dropForeignKey(string $table, string $name): void
    {
        $storedName = $this->compiler->interpolate($name);
        if (
            $this->compiler->supportsForeignKeyChanges()
            && ($this->inspector?->foreignKeyExists($this->compiler->tableName($table), $storedName) ?? true)
        ) {
            $this->run($this->compiler->dropForeignKey($table, $storedName));
        }
    }

    /**
     * Drops every relation that starts in `$column`, whatever its name is.
     */
    public function dropForeignKeysOfColumn(string $table, string $column): void
    {
        if ($this->inspector === null || !$this->compiler->supportsForeignKeyChanges()) {
            return;
        }

        foreach ($this->inspector->foreignKeysOfColumn($this->compiler->tableName($table), $column) as $storedName) {
            $this->run($this->compiler->dropForeignKey($table, $storedName));
        }
    }

    /**
     * Adds the rows that are not in the table yet and returns their number.
     *
     * A row counts as present when any of `$uniqueKeys` (lists of columns) already has the same values.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<list<string>> $uniqueKeys
     * @param array<string, string|Type> $types Doctrine types of columns, see `Database::insertRow()`
     * @param string|null $idColumn automatically numbered column whose values are given in the rows
     */
    public function insertMissing(
        string $table,
        array $rows,
        array $uniqueKeys,
        array $types = [],
        ?string $idColumn = null,
    ): int {
        if ($this->database === null) {
            return 0;
        }

        if ($this->database->exists($table)) {
            $rows = \array_values(\array_filter(
                $rows,
                fn(array $row): bool => !$this->isPresent($table, $row, $uniqueKeys, $types),
            ));
        }

        if ($rows === []) {
            return 0;
        }

        $around = $idColumn !== null
            ? $this->compiler->aroundExplicitIds($table, $idColumn)
            : ['before' => [], 'after' => []];

        $this->runAll($around['before']);
        try {
            $inserted = $this->database->insertBatch($table, $rows, types: $types);
        } finally {
            $this->runAll($around['after']);
        }

        return $inserted;
    }

    /**
     * @param array<string, mixed> $criteria see `Database::deleteRows()`
     */
    public function deleteRows(string $table, array $criteria): int
    {
        return $this->database !== null && $this->hasTable($table)
            ? $this->database->deleteRows($table, $criteria)
            : 0;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $criteria see `Database::updateRows()`
     */
    public function updateRows(string $table, array $data, array $criteria): int
    {
        return $this->database !== null && $this->hasTable($table)
            ? $this->database->updateRows($table, $data, $criteria)
            : 0;
    }

    /**
     * @param array<string, mixed> $criteria
     */
    public function hasRow(string $table, array $criteria): bool
    {
        return $this->database !== null && $this->hasTable($table) && $this->database->exists($table, $criteria);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<list<string>> $uniqueKeys
     * @param array<string, string|Type> $types
     */
    private function isPresent(string $table, array $row, array $uniqueKeys, array $types): bool
    {
        foreach ($uniqueKeys as $columns) {
            $criteria = [];
            foreach ($columns as $column) {
                $criteria[$column] = $row[$column] ?? null;
            }

            if (!\in_array(null, $criteria, true) && $this->database()->exists($table, $criteria, $types)) {
                return true;
            }
        }

        return false;
    }

    private function createIndex(string $table, IndexDefinition $index): void
    {
        if (!$this->compiler->supportsIndex($index)) {
            return;
        }

        if ($this->inspector !== null) {
            $fullTable = $this->compiler->tableName($table);
            if (
                !$this->inspector->tableExists($fullTable)
                || $this->storedIndexName($table, (string) $index->name) !== null
            ) {
                return;
            }

            $missing = $this->missingColumns($fullTable, $index->columnNames());
            if ($missing !== []) {
                self::warn(\sprintf(
                    "Index '%s' was left out, because the table '%s' has no column: %s.",
                    $this->compiler->namedIndex($table, (string) $index->name),
                    $fullTable,
                    \implode(', ', $missing),
                ));

                return;
            }

            if ($index->isUnique && $this->inspector->hasDuplicates($fullTable, $index->columnNames())) {
                return;
            }
        }

        $this->run($this->compiler->createIndex($table, $index));
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function missingColumns(string $fullTable, array $columns): array
    {
        $existing = \array_map(\strtolower(...), $this->inspector?->columnNames($fullTable) ?? []);

        return \array_values(\array_filter(
            $columns,
            static fn(string $column): bool => !\in_array(\strtolower($column), $existing, true),
        ));
    }

    /**
     * Commands of the terminal run migrations without the application, so there the warning goes to the log of PHP.
     */
    private static function warn(string $message): void
    {
        if (isset(Atom::$app->log)) {
            Atom::$app->log->warning('Migrations: ' . $message);
        } else {
            \error_log('Migrations: ' . $message);
        }
    }

    /**
     * Name under which the index exists. Databases migrated by Atom 3 keep the names without the table in front.
     */
    private function storedIndexName(string $table, string $name): ?string
    {
        if ($this->inspector === null) {
            return null;
        }

        $existing = $this->inspector->indexNames($this->compiler->tableName($table));

        return \array_find(
            $existing,
            fn(string $stored): bool => \strcasecmp($stored, $this->compiler->namedIndex($table, $name)) === 0
                || \strcasecmp($stored, $this->compiler->interpolate($name)) === 0,
        );
    }

    private function isPreview(): bool
    {
        return $this->database === null;
    }

    /**
     * @param list<string> $statements
     */
    private function runAll(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->run($sql);
        }
    }

    private function run(string $sql): void
    {
        $this->statements[] = $sql;
        $this->database?->executeStatement($sql);
    }
}
