<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('traffic_traces', static function (TableDefinition $table): void {
            $table->id();
            $table->string('trace_id', 64)->unique();
            $table->string('http_method', 16);
            $table->string('request_url', 512);
            $table->string('client_ip', 45)->default('127.0.0.1');
            $table->string('intent_code', 64);
            $table->integer('status_code')->default(200);
            $table->double('duration_ms')->default(0);
            $table->text('trace_json');
            $table->string('created_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('traffic_traces');
    }
};
