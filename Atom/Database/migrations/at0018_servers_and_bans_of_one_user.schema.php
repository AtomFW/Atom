<?php

/**
 * Lets one user own many servers and give many bans: older versions kept `user_id` unique in both tables, so the second
 * row of the same user was refused. It also corrects the dictionary ids of the first server, which pointed to
 * entries with another meaning.
 */

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    /** Values stored by older versions of `at0011_insert_servers` and what they were meant to be */
    private const array FIRST_SERVER = [
        'location_id' => [13, 0],
        'provider_id' => [120, 123],
        'environment_id' => [0, 16],
        'main_service_type_id' => [120, 114],
        'server_role_id' => [0, 19],
        'type_id' => [1, 94],
    ];

    public function up(SchemaBuilder $schema): void
    {
        // The new index comes first, because MySQL does not give up an index that a relation still needs.
        $schema->addIndex('servers', ['user_id'], '{{prefix}}ix_servers_user');
        $schema->dropIndexes('servers', '{{prefix}}at_user_id');
        $schema->addIndex('connections_banned', ['user_id'], '{{prefix}}ix_banned_user');
        $schema->dropIndexes('connections_banned', '{{prefix}}cb_user_id');

        // Only a row that nobody has changed since it was added.
        $schema->updateRows(
            'servers',
            \array_map(static fn(array $ids): int => $ids[1], self::FIRST_SERVER),
            ['id' => 1, ...\array_map(static fn(array $ids): int => $ids[0], self::FIRST_SERVER)],
        );
    }

    /**
     * The unique indexes do not come back, because by now a user may have more than one row.
     */
    public function down(SchemaBuilder $schema): void
    {
        $schema->dropIndexes('servers', '{{prefix}}ix_servers_user');
        $schema->dropIndexes('connections_banned', '{{prefix}}ix_banned_user');
    }
};
