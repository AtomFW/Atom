<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Answers what already exists in the database. Table names are complete (with the prefix).
 */
interface SchemaInspectorInterface
{
    public function tableExists(string $table): bool;

    public function columnExists(string $table, string $column): bool;

    public function indexExists(string $table, string $index): bool;

    public function foreignKeyExists(string $table, string $constraint): bool;

    /**
     * Checks whether `$column` already points to the given column, whatever the name of the constraint is.
     */
    public function relationExists(string $table, string $column, string $referencedTable, string $referencedColumn): bool;

    /**
     * Checks whether `$column` has values without a matching row in the other table; a foreign key could not be added then.
     */
    public function hasOrphans(string $table, string $column, string $referencedTable, string $referencedColumn): bool;

    /**
     * Checks whether rows repeat a combination of `$columns`; a unique index could not be added then.
     *
     * @param list<string> $columns
     */
    public function hasDuplicates(string $table, array $columns): bool;
}
