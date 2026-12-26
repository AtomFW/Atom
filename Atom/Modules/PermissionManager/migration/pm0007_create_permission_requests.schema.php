<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('permission_requests', static function (TableDefinition $table): void {
            $table->comment('Changes of permissions that need the consent of a second person');
            $table->id();
            $table->string('state', 10)->collation(Collation::Ascii)->default('waiting')->comment('waiting, approved or rejected');
            $table->string('change_name', 40)->collation(Collation::Ascii);
            $table->text('arguments')->comment('JSON');
            $table->bigInteger('requester_id')->unsigned()->comment('id from users table');
            $table->string('requester_name', 120);
            $table->bigInteger('created_at')->unsigned()->comment('Unix time');
            $table->bigInteger('expires_at')->unsigned()->comment('Unix time');
            $table->bigInteger('decided_at')->unsigned()->nullable()->comment('Unix time');
            $table->bigInteger('decided_by')->unsigned()->nullable()->comment('id from users table, NULL = terminal or code');
            $table->string('decided_name', 120)->default('');
            $table->string('note')->default('');
            $table->index(['state', 'expires_at'], '{{prefix}}idx_permission_requests_state');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('permission_requests');
    }
};
