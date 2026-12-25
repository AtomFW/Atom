<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('atom_exchange_peers', static function (TableDefinition $table): void {
            $table->id();
            $table->string('node_id', 120)->unique();
            $table->string('endpoint_url', 512);
            $table->string('public_key_hex', 128);
            $table->string('key_id', 64)->default('atmx-k1');
            $table->tinyInteger('is_trusted')->unsigned()->default(1);
            $table->string('last_seen_at', 32)->nullable();
            $table->string('created_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('atom_exchange_peers');
    }
};
