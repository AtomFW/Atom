<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addIndex('system_events', ['event_time' => \SortDirection::Descending], '{{prefix}}idx_event_time');
        $schema->addIndex('system_events', ['event_type_id', 'event_time' => \SortDirection::Descending], '{{prefix}}idx_event_type');
        $schema->addIndex('system_events', ['severity_id', 'event_time' => \SortDirection::Descending], '{{prefix}}idx_severity');
        $schema->addIndex('system_events', ['entity_type', 'entity_id', 'event_time' => \SortDirection::Descending], '{{prefix}}idx_entity');
        $schema->addIndex('system_events', ['actor_type_id', 'actor_id', 'event_time' => \SortDirection::Descending], '{{prefix}}idx_actor');
        $schema->addIndex('system_events', ['server_id', 'event_time' => \SortDirection::Descending], '{{prefix}}idx_server_event');
        $schema->addIndex('system_events', ['event_time', 'event_type_id'], '{{prefix}}idx_event_time_type');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropIndexes(
            'system_events',
            '{{prefix}}idx_event_time',
            '{{prefix}}idx_event_type',
            '{{prefix}}idx_severity',
            '{{prefix}}idx_entity',
            '{{prefix}}idx_actor',
            '{{prefix}}idx_server_event',
            '{{prefix}}idx_event_time_type',
        );
    }
};
