<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->addUnique('allowed_values', ['table_name', 'column_name', 'value_key'], '{{prefix}}ux_table_column_key');
        $schema->addIndex('allowed_values', ['table_name', 'column_name', 'sort_order'], '{{prefix}}idx_table_column');
        $schema->addIndex('allowed_values', ['table_name', 'column_name', 'is_active'], '{{prefix}}idx_table_column_active');
        $schema->addIndex('allowed_values', ['value_key'], '{{prefix}}idx_value_key');
        $schema->addIndex('allowed_values', ['added_by'], '{{prefix}}idx_added_by');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropIndexes(
            'allowed_values',
            '{{prefix}}ux_table_column_key',
            '{{prefix}}idx_table_column',
            '{{prefix}}idx_table_column_active',
            '{{prefix}}idx_value_key',
            '{{prefix}}idx_added_by',
        );
    }
};
