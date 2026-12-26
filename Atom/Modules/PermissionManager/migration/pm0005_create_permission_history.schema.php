<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('permission_history', static function (TableDefinition $table): void {
            $table->comment('Every change of roles and permissions');
            $table->id();
            $table->bigInteger('happened_at')->unsigned()->comment('Unix time');
            $table->bigInteger('actor_id')->unsigned()->nullable()->comment('id from users table, NULL = terminal or code');
            $table->string('actor_name', 120);
            $table->string('action', 40)->collation(Collation::Ascii);
            $table->bigInteger('user_id')->unsigned()->nullable()->comment('person whose permissions were changed');
            $table->string('role_name', 80)->collation(Collation::Ascii)->default('');
            $table->string('permission', 120)->collation(Collation::Ascii)->default('');
            $table->string('scope', 120)->collation(Collation::Ascii)->default('');
            $table->text('details')->comment('JSON');
            $table->index(['user_id'], '{{prefix}}idx_permission_history_user');
            $table->index(['role_name'], '{{prefix}}idx_permission_history_role');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('permission_history');
    }
};
