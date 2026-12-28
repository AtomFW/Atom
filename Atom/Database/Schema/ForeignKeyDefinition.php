<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Relation of one column to a column of another table. `$referencedTable` has no prefix.
 */
final readonly class ForeignKeyDefinition
{
    public function __construct(
        public string $column,
        public string $referencedTable,
        public string $referencedColumn,
        public string $name,
    ) {
    }
}
