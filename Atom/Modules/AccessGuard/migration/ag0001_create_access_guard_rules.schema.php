<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('access_guard_rules', static function (TableDefinition $table): void {
            $table->id();
            $table->string('rule_type', 32);
            $table->string('rule_value');
            $table->string('action', 16)->default('block');
            $table->string('reason')->default('policy_block');
            $table->tinyInteger('is_active')->unsigned()->default(1);
            $table->string('expires_at', 32)->nullable();
            $table->string('created_at', 32);
            $table->index(['is_active', 'rule_type', 'rule_value'], 'idx_{{prefix}}access_guard_active_type');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('access_guard_rules');
    }
};
