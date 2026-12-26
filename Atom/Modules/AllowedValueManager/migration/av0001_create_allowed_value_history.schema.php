<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('allowed_value_history', static function (TableDefinition $table): void {
            $table->comment('Every change of the table allowed_values made with the module AllowedValueManager');
            $table->id();
            $table->bigInteger('happened_at')->unsigned()->comment('Unix time');
            $table->bigInteger('actor_id')->unsigned()->nullable()->comment('id from users table, NULL = terminal or code');
            $table->string('actor_name', 120);
            $table->string('action', 20)->collation(Collation::Ascii);
            $table->string('list_name', 130)->collation(Collation::Ascii)->comment('users.status_id');
            $table->string('value_key', 80);
            $table->text('details')->comment('JSON: old and new content');
            $table->index(['list_name'], '{{prefix}}idx_allowed_value_history_list');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('allowed_value_history');
    }
};
