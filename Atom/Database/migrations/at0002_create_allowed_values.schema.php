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
        $schema->createTable('allowed_values', static function (TableDefinition $table): void {
            $table->comment('Dynamic allowed values/enums for all tables in the system');
            $table->id(ColumnKind::Integer);
            $table->string('table_name', 64)->collation(Collation::Ascii)->comment('np. users, temp_blocks, system_events, visit_logs');
            $table->string('column_name', 64)->collation(Collation::Ascii)->comment('np. role, status, block_type, event_type');
            $table->string('value_key', 80)->comment('SHORT SUMMARY – what will be saved in the database and used in PHP (user, admin, headadmin, over)');
            $table->string('value_label', 120)->comment('FULL NAME – to be displayed in the admin panel/dropdowns');
            $table->smallInteger('sort_order')->unsigned()->default(100)->comment('settings in what order the value should be set');
            $table->tinyInteger('is_active')->unsigned()->default(1)->comment('1 = active, 0 = deactive value');
            $table->tinyInteger('is_system')->unsigned()->default(0)->comment('TRUE = system value, cannot be edited/deleted by user');
            $table->string('description')->collation(Collation::Insensitive)->nullable()->comment('what is the property for?');
            $table->bigInteger('added_by')->unsigned()->nullable()->comment('users.id | id from users table');
            $table->dateTime('added_at')->useCurrent()->comment('time when the data was added');
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('time when the data was updated');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('allowed_values');
    }
};
