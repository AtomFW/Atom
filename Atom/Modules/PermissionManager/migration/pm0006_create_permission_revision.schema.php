<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('permission_revision', static function (TableDefinition $table): void {
            $table->comment('One row locked during every change, so changes are made one after another');
            $table->tinyInteger('id')->unsigned()->primary();
            $table->bigInteger('revision')->unsigned();
        });
        $schema->insertMissing('permission_revision', [['id' => 1, 'revision' => 0]], [['id']]);
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('permission_revision');
    }
};
