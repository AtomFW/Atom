<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\Uuid\Uuid;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->insertMissing(
            'servers',
            [[
                'id' => 1,
                'server_uuid' => Uuid::v7()->toBinary(),
                'hostname' => \mb_substr($schema->context->hostname, 0, 255),
                'os_name' => \mb_substr($schema->context->osName, 0, 100),
                'os_version' => \mb_substr($schema->context->osVersion, 0, 25),
                'ip_address' => \inet_pton($schema->context->serverAddress),
                'location_id' => 13,
                'provider_id' => 120,
                'is_active' => 1,
                'environment_id' => 0,
                'main_service_type_id' => 120,
                'server_role_id' => 0,
                'type_id' => 1,
                'user_id' => 1,
                'last_online_at' => $schema->context->now,
                'updated_at' => $schema->context->now,
                'added_at' => $schema->context->now,
            ]],
            uniqueKeys: [['id'], ['user_id']],
            types: ['server_uuid' => 'binary', 'ip_address' => 'binary'],
            idColumn: 'id',
        );
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->deleteRows('servers', ['id' => 1]);
    }
};
