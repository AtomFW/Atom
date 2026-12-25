<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addIndex('connections', ['server_id', 'datetime' => \SortDirection::Descending], '{{prefix}}idx_server_datetime');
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
        $schema->dropIndexes(
            'connections',
            '{{prefix}}idx_server_datetime',
            '{{prefix}}idx_datetime',
            '{{prefix}}idx_country',
            '{{prefix}}idx_country_city',
            '{{prefix}}idx_country_datetime',
            '{{prefix}}idx_ip',
            '{{prefix}}idx_unique_id',
            '{{prefix}}idx_browser_sec',
            '{{prefix}}idx_user_agent',
            '{{prefix}}idx_isp',
            '{{prefix}}idx_lang',
            '{{prefix}}idx_coordinates',
            '{{prefix}}idx_region',
        );
    }
};
