<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('cluster_nodes', static function (TableDefinition $table): void {
            $table->id();
            $table->string('cluster_id', 120);
            $table->string('node_id', 120)->unique();
            $table->string('endpoint_url', 512);
            $table->string('role', 32)->default('worker');
            $table->double('cpu_load')->default(0);
            $table->double('used_ram_mb')->default(0);
            $table->double('total_ram_mb')->default(1024);
            $table->integer('active_connections')->default(0);
            $table->double('clock_offset_ms')->default(0);
            $table->integer('weight')->default(100);
            $table->tinyInteger('is_healthy')->unsigned()->default(1);
            $table->bigInteger('last_heartbeat_ns')->default(0);
            $table->string('updated_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('cluster_nodes');
    }
};
