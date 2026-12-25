<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('mcp_audit_logs', static function (TableDefinition $table): void {
            $table->id();
            $table->string('method', 120);
            $table->string('tool_or_resource', 160)->nullable();
            $table->string('client_ip', 45)->default('127.0.0.1');
            $table->tinyInteger('is_allowed')->unsigned()->default(1);
            $table->string('created_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('mcp_audit_logs');
    }
};
