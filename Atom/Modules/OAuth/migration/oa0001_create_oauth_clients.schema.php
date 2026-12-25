<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('oauth_clients', static function (TableDefinition $table): void {
            $table->id();
            $table->string('client_id', 120)->unique();
            $table->string('client_secret_hash')->nullable();
            $table->string('name', 160);
            $table->text('redirect_uris');
            $table->text('allowed_scopes');
            $table->tinyInteger('is_confidential')->unsigned()->default(1);
            $table->tinyInteger('is_active')->unsigned()->default(1);
            $table->string('created_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('oauth_clients');
    }
};
