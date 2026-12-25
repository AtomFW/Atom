<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\DefaultValue\BinaryUuidDefault;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('users', static function (TableDefinition $table): void {
            $table->comment('share all user data (account)');
            $table->id();
            $table->binary('user_uuid', 16)->default(new BinaryUuidDefault())->comment('UUID_TO_BIN(UUID())');
            $table->flag('is_online')->default(0)->comment('online = 1 also offline = 0');
            $table->string('username', 80)->collation(Collation::Sensitive)->comment('full username');
            $table->string('username_view', 80)->collation(Collation::Sensitive)->nullable()->comment('null = default, changed display nickname');
            $table->string('email')->collation(Collation::CaseInsensitive)->comment('e-mail must always be written in lowercase letters');
            $table->string('email_two')->collation(Collation::CaseInsensitive)->nullable()->comment('2 security email');
            $table->string('first_name', 100)->collation(Collation::Sensitive)->nullable()->comment('full first name');
            $table->string('last_name', 100)->collation(Collation::Sensitive)->nullable()->comment('full last name');
            $table->char('country', 2)->collation(Collation::Ascii)->comment('PL, CA, US...');
            $table->char('language', 2)->collation(Collation::Ascii)->comment('pl, ca, en....');
            $table->flag('gender')->default(1)->comment('0 = girl, 1 = boy');
            $table->smallInteger('account_type_id')->unsigned()->default(45)->comment('id from allowed_values table');
            $table->smallInteger('role_id')->unsigned()->default(111)->comment('role_id id from allowed_values table');
            $table->smallInteger('status_id')->unsigned()->default(70)->comment('All statuses are kept, such as pending verification, banned, etc. | id from allowed_values table');
            $table->string('phone', 25)->collation(Collation::Ascii)->nullable()->comment('with international prefix e.g. +48123456789');
            $table->string('avatar_uri', 512)->comment('full uri path to avatar');
            $table->flag('phone_verified')->default(0)->comment('verified = 1, not verified = 0');
            $table->flag('two_factor_enabled')->default(0)->comment('enabled = 1, disabled = 0');
            $table->integer('registration_ip_id')->unsigned()->comment('kept in connections_banned and we provide the record id');
            $table->integer('last_login_ip_id')->unsigned()->comment('id from connection_banned table');
            $table->string('password_hash')->collation(Collation::Ascii)->comment('hash is set in php according to the setting in config');
            $table->dateTime('date_of_birth')->nullable()->comment('date of birth to check whether the user is of legal age');
            $table->dateTime('created_at')->useCurrent()->comment('time when the account was created');
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('time when the data was updated');
            $table->dateTime('last_active_at')->comment('time when you were last online');
            $table->dateTime('last_login_at')->comment('last time you logged in');
            $table->json('active_sessions')->nullable()->comment('array of session objects: [{"id": "...", "ip": "...", "user_agent": "..."}]');
            $table->json('metadata')->nullable()->comment('timezone, preferences, company_name, vat_number, social_links, notes...');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('users');
    }
};
