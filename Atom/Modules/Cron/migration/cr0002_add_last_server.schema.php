<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\Modules\Cron\Store\DatabaseCronStore;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addColumns('cron_tasks', DatabaseCronStore::describeServerColumn(...));
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropColumns('cron_tasks', 'last_server_uuid');
    }
};
