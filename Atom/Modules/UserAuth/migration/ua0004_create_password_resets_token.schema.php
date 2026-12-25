<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('password_resets_token', static function (TableDefinition $table): void {
            $table->comment('Password reset tokens managed by UserAuth module');
            $table->id();
            $table->string('email')->collation(Collation::CaseInsensitive);
            $table->string('token_hash', 128)->collation(Collation::Ascii);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('expires_at');
            $table->index(['email'], '{{prefix}}idx_password_resets_email');
            $table->index(['expires_at'], '{{prefix}}idx_password_resets_expires');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('password_resets_token');
    }
};
