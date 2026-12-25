<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('cluster_config_revisions', static function (TableDefinition $table): void {
            $table->id();
            $table->string('cluster_id', 120);
            $table->integer('revision');
            $table->string('config_namespace', 64);
            $table->string('supervisor_node_id', 120);
            $table->text('encrypted_frame');
            $table->string('applied_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('cluster_config_revisions');
    }
};
