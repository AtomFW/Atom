<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('error_debugger_snapshots', static function (TableDefinition $table): void {
            $table->id();
            $table->string('exception_class');
            $table->text('message');
            $table->string('file_path', 512);
            $table->integer('line_number');
            $table->integer('column_number')->default(1);
            $table->string('created_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('error_debugger_snapshots');
    }
};
