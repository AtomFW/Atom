ALTER TABLE `{{prefix}}allowed_values`
    DROP KEY `{{prefix}}ux_table_column_key`,
    DROP KEY `{{prefix}}idx_table_column`,
    DROP KEY `{{prefix}}idx_table_column_active`,
    DROP KEY `{{prefix}}idx_value_key`,
    DROP KEY `{{prefix}}idx_added_by`;
