<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addUnique('connections_banned', ['user_id'], '{{prefix}}cb_user_id');
        $schema->addUnique('connections_banned', ['entity_type_id', 'entity_hash'], '{{prefix}}ux_entity');
        $schema->addIndex('connections_banned', ['expires_at'], '{{prefix}}ix_expires_at');
        $schema->addIndex('connections_banned', ['banned_at' => \SortDirection::Descending], '{{prefix}}ix_banned_at');
        $schema->addIndex('connections_banned', ['is_bot', 'ban_reason_id'], '{{prefix}}ix_is_bot_reason');
        $schema->addIndex('connections_banned', ['server_id'], '{{prefix}}connections_banned_ibfk_2');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropIndexes(
            'connections_banned',
            '{{prefix}}cb_user_id',
            '{{prefix}}ux_entity',
            '{{prefix}}ix_expires_at',
            '{{prefix}}ix_banned_at',
            '{{prefix}}ix_is_bot_reason',
            '{{prefix}}connections_banned_ibfk_2',
        );
    }
};
