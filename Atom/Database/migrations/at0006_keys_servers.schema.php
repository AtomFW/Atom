<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addUnique('servers', ['server_uuid'], '{{prefix}}ux_server_uuid');
        $schema->addUnique('servers', ['user_id'], '{{prefix}}at_user_id');
        $schema->addIndex('servers', ['ip_address'], '{{prefix}}ix_ip_address');
        $schema->addIndex('servers', ['provider_id', 'is_active'], '{{prefix}}ix_provider_active');
        $schema->addIndex('servers', ['server_role_id', 'environment_id'], '{{prefix}}ix_role_environment');
        $schema->addIndex('servers', ['last_online_at'], '{{prefix}}ix_last_online');
        $schema->addIndex('servers', ['updated_at' => \SortDirection::Descending], '{{prefix}}ix_updated_at');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropIndexes(
            'servers',
            '{{prefix}}ux_server_uuid',
            '{{prefix}}at_user_id',
            '{{prefix}}ix_ip_address',
            '{{prefix}}ix_provider_active',
            '{{prefix}}ix_role_environment',
            '{{prefix}}ix_last_online',
            '{{prefix}}ix_updated_at',
        );
    }
};
