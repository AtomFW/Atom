<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\Modules\Cron\Store\DatabaseCronStore;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('cron_tasks', DatabaseCronStore::describeTable(...));
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('cron_tasks');
    }
};
