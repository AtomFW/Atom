<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('permission_api_keys', static function (TableDefinition $table): void {
            $table->comment('Keys with which programs act for a person, each with only some of the permissions');
            $table->id();
            $table->bigInteger('user_id')->unsigned()->comment('id from users table');
            $table->string('name', 80);
            $table->string('key_hash', 64)->collation(Collation::Ascii)->comment('SHA-256 of the secret part');
            $table->text('permissions')->comment('names or groups such as articles.*, separated by commas');
            $table->bigInteger('created_at')->unsigned()->comment('Unix time');
            $table->bigInteger('expires_at')->unsigned()->nullable()->comment('Unix time');
            $table->bigInteger('last_used_at')->unsigned()->nullable()->comment('Unix time, correct to a few minutes');
            $table->index(['user_id'], '{{prefix}}idx_permission_api_keys_user');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('permission_api_keys');
    }
};
