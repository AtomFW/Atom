<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('permission_user_roles', static function (TableDefinition $table): void {
            $table->comment('Roles of people besides the main one from users.role_id');
            $table->id();
            $table->bigInteger('user_id')->unsigned()->comment('id from users table');
            $table->string('role_name', 80)->collation(Collation::Ascii);
            $table->string('scope', 120)->collation(Collation::Ascii)->default('')->comment('place such as forum:3, empty = everywhere');
            $table->bigInteger('expires_at')->unsigned()->nullable()->comment('Unix time');
            $table->string('note')->default('');
            $table->string('granted_by', 120)->default('');
            $table->bigInteger('created_at')->unsigned()->comment('Unix time');
            $table->unique(['user_id', 'role_name', 'scope'], '{{prefix}}ux_permission_user_role');
            $table->index(['role_name'], '{{prefix}}idx_permission_user_role_name');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('permission_user_roles');
    }
};
