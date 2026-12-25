<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addForeignKey('connections_banned', 'server_id', 'servers', 'id', '{{prefix}}connections_banned_ibfk_2');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropForeignKey('connections_banned', '{{prefix}}connections_banned_ibfk_2');
    }
};
