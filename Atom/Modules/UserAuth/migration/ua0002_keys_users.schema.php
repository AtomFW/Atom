<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addUnique('users', ['user_uuid'], '{{prefix}}ux_user_uuid');
        $schema->addUnique('users', ['username'], '{{prefix}}ux_username');
        $schema->addUnique('users', ['email'], '{{prefix}}ux_email');
        $schema->addIndex('users', ['status_id'], '{{prefix}}idx_status');
        $schema->addIndex('users', ['role_id'], '{{prefix}}idx_role');
        $schema->addIndex('users', ['account_type_id'], '{{prefix}}idx_account_type');
        $schema->addIndex('users', ['last_active_at' => \SortDirection::Descending], '{{prefix}}idx_last_active');
        $schema->addIndex('users', ['last_login_at' => \SortDirection::Descending], '{{prefix}}idx_last_login');
        $schema->addIndex('users', ['country'], '{{prefix}}idx_country');
        $schema->addIndex('users', ['is_online'], '{{prefix}}idx_is_online');
        $schema->addIndex('users', ['last_name', 'first_name'], '{{prefix}}idx_name');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropIndexes(
            'users',
            '{{prefix}}ux_user_uuid',
            '{{prefix}}ux_username',
            '{{prefix}}ux_email',
            '{{prefix}}idx_status',
            '{{prefix}}idx_role',
            '{{prefix}}idx_account_type',
            '{{prefix}}idx_last_active',
            '{{prefix}}idx_last_login',
            '{{prefix}}idx_country',
            '{{prefix}}idx_is_online',
            '{{prefix}}idx_name',
        );
    }
};
