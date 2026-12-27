<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\ServerColumn;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('connections', static function (TableDefinition $table): void {
            $table->comment('all requests made to servers');
            $table->collation(Collation::Insensitive);
            $table->id()->comment('unique id');
            $table->varBinary('ip', 16)->comment('connection ip');
            $table->string('isp')->comment('internet provider');
            $table->char('lang', 2)->collation(Collation::Binary)->comment('connection language');
            $table->string('city', 100)->comment('city name');
            $table->string('country', 100)->comment('country connection');
            $table->string('user_agent', 300)->comment('user agent http');
            $table->string('browser_sec', 100)->collation(Collation::Binary)->nullable()->comment('date browser (HTTP_SEC_CH_UA)');
            $table->point('coordinates')->comment('connection coordinates');
            $table->mediumInteger('area_code')->nullable()->comment('area code connection');
            $table->mediumInteger('dma_code')->nullable()->comment('region code');
            $table->mediumInteger('region')->comment('id region');
            $table->string('unique_id', 30)->collation(Collation::Ascii)->comment('unique id connection');
            ServerColumn::add($table);
            $table->dateTime('datetime', 0)->useCurrent()->comment('datetime added');
            $table->json('raw_details')->nullable()->comment('other connection data');
        });

        ServerColumn::replaceServerId($schema, 'connections', '{{prefix}}idx_server_datetime');

        $schema->addIndex('connections', ['server_uuid', 'datetime' => \SortDirection::Descending], '{{prefix}}idx_server_datetime');
        $schema->addIndex('connections', ['datetime' => \SortDirection::Descending], '{{prefix}}idx_datetime');
        $schema->addIndex('connections', ['country'], '{{prefix}}idx_country');
        $schema->addIndex('connections', ['country', 'city'], '{{prefix}}idx_country_city');
        $schema->addIndex('connections', ['country', 'datetime' => \SortDirection::Descending], '{{prefix}}idx_country_datetime');
        $schema->addIndex('connections', ['ip'], '{{prefix}}idx_ip');
        $schema->addIndex('connections', ['unique_id'], '{{prefix}}idx_unique_id');
        $schema->addIndex('connections', ['browser_sec'], '{{prefix}}idx_browser_sec');
        $schema->addIndex('connections', ['user_agent' => 100], '{{prefix}}idx_user_agent');
        $schema->addIndex('connections', ['isp' => 50], '{{prefix}}idx_isp');
        $schema->addIndex('connections', ['lang'], '{{prefix}}idx_lang');
        $schema->addIndex('connections', ['region'], '{{prefix}}idx_region');
        $schema->addSpatialIndex('connections', 'coordinates', '{{prefix}}idx_coordinates');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('connections');
    }
};
