<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\Uuid\Uuid;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $now = $schema->context->now;
        // Ids of `allowed_values`: 45 = private, 112 = system, 70 = active. Without a password nobody can sign in here.
        $user = [
            'id' => 1,
            'user_uuid' => Uuid::v7()->toBinary(),
            'is_online' => 1,
            'username' => 'Atom',
            'email' => 'atom@localhost',
            'country' => 'PL',
            'language' => 'pl',
            'gender' => 1,
            'account_type_id' => 45,
            'role_id' => 112,
            'status_id' => 70,
            'avatar_uri' => $schema->context->domain . '/resources/image/atom.webp',
            'phone_verified' => 0,
            'two_factor_enabled' => 0,
            'registration_ip_id' => 0,
            'last_login_ip_id' => 0,
            'password_hash' => '',
            'created_at' => $now,
            'updated_at' => $now,
            'last_active_at' => $now,
            'last_login_at' => $now,
        ];

        // An application may have removed columns that it does not need. The same row is added without them.
        $user = \array_filter(
            $user,
            static fn(string $column): bool => $schema->hasColumn('users', $column),
            \ARRAY_FILTER_USE_KEY,
        );

        $schema->insertMissing(
            'users',
            [$user],
            uniqueKeys: [['id'], ['username'], ['email']],
            types: ['user_uuid' => 'binary'],
            idColumn: 'id',
        );
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->deleteRows('users', ['id' => 1]);
    }
};
