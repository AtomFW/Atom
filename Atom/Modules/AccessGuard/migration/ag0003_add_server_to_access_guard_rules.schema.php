<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\ServerColumn;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addColumns('access_guard_rules', ServerColumn::add(...));
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropColumns('access_guard_rules', 'server_uuid');
    }
};
