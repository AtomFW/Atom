<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addForeignKey('system_events', 'server_id', 'servers', 'id', '{{prefix}}system_events_ibfk_1');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropForeignKey('system_events', '{{prefix}}system_events_ibfk_1');
    }
};
