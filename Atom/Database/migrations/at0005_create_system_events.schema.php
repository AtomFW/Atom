<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\ColumnKind;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('system_events', static function (TableDefinition $table): void {
            $table->comment('System event log / audit log – all important actions in the application');
            $table->id(ColumnKind::Integer);
            $table->dateTime('event_time')->useCurrent()->comment('time when log event was added');
            $table->smallInteger('event_type_id')->unsigned()->comment('np. server_created, server_deleted, post_created, post_deleted, user_banned, data_purged, backup_started.... | id from allowed_values');
            $table->smallInteger('severity_id')->unsigned()->default(34)->comment('what type of event is it? | id from allowed_values');
            $table->string('entity_type', 50)->comment('server, post, user, file, ban, comment, etc.');
            $table->integer('entity_id')->unsigned()->nullable()->comment('Record ID from the target table (if any)');
            $table->smallInteger('actor_type_id')->unsigned()->default(44)->comment('who the event came from, user, admin, cron, api, etc. | id from allowed_values');
            $table->integer('actor_id')->unsigned()->comment('user_id or server_id if it\'s the system | server or users table id');
            $table->string('actor_name', 120)->nullable()->comment('login, cron name, etc.');
            $table->integer('ip_address_id')->unsigned()->comment('INET6_ATON() | id from connections table');
            $table->string('description')->collation(Collation::Insensitive)->comment('description of the event, what happened, short news');
            $table->json('old_values')->nullable()->comment('what was before the change (for UPDATE/DELETE)');
            $table->json('new_values')->nullable()->comment('what is after the change (for CREATE/UPDATE)');
            $table->mediumInteger('server_id')->unsigned()->comment('server id from the sr column | id from servers table');
            $table->tinyInteger('is_add_from_server')->unsigned()->default(1)->comment('1 = add for server, 0 = add from user');
            $table->json('metadata')->nullable()->comment('other metadata for a given event');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('system_events');
    }
};
