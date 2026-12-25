<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('oauth_identities', static function (TableDefinition $table): void {
            $table->id();
            $table->bigInteger('user_id');
            $table->string('provider', 64);
            $table->string('provider_user_id', 191);
            $table->string('email')->nullable();
            $table->string('avatar_url', 512)->nullable();
            $table->string('created_at', 32);
            $table->string('updated_at', 32);
            $table->unique(['provider', 'provider_user_id'], 'ux_{{prefix}}oauth_provider_user');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('oauth_identities');
    }
};
