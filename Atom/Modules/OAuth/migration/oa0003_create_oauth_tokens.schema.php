<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('oauth_tokens', static function (TableDefinition $table): void {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->string('token_type', 24);
            $table->string('user_id', 64);
            $table->string('client_id', 120);
            $table->text('scopes');
            $table->bigInteger('expires_at');
            $table->tinyInteger('revoked')->unsigned()->default(0);
            $table->string('created_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('oauth_tokens');
    }
};
