<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Migration described in PHP instead of SQL, so one file works on every database supported by Doctrine DBAL.
 *
 * A file named `<name>.schema.php` returns an object of this interface.
 */
interface SchemaMigration
{
    public function up(SchemaBuilder $schema): void;

    public function down(SchemaBuilder $schema): void;
}
