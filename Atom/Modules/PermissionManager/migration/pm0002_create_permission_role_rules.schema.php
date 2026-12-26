<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('permission_role_rules', static function (TableDefinition $table): void {
            $table->comment('What roles may do, besides the rules from config/permission.php');
            $table->id();
            $table->string('role_name', 80)->collation(Collation::Ascii);
            $table->string('permission', 120)->collation(Collation::Ascii)->comment('articles.edit, articles.* or *');
            $table->flag('is_allowed')->comment('0 = refusal, which wins over every permission');
            $table->unique(['role_name', 'permission'], '{{prefix}}ux_permission_role_rule');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('permission_role_rules');
    }
};
