<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('permission_roles', static function (TableDefinition $table): void {
            $table->comment('Roles created while the application works; the others are in config/permission.php');
            $table->id();
            $table->string('name', 80)->collation(Collation::Ascii)->unique();
            $table->string('label', 120);
            $table->string('description')->default('');
            $table->text('inherits')->comment('names of roles separated by commas');
            $table->bigInteger('created_at')->unsigned()->comment('Unix time');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('permission_roles');
    }
};
