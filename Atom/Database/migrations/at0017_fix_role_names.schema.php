<?php

/**
 * Corrects the misspelled role names that older versions of `at0012_insert_allowed_values` stored.
 */

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    private const array RENAMED_ROLES = [
        'ovner' => 'owner',
        'datap_rotection_officer' => 'data_protection_officer',
    ];

    public function up(SchemaBuilder $schema): void
    {
        foreach (self::RENAMED_ROLES as $old => $new) {
            $role = ['table_name' => 'users', 'column_name' => 'role_id'];

            // The label and the description may have been changed by hand, so only the old name is replaced in them.
            foreach (['value_label', 'description'] as $column) {
                $schema->updateRows('allowed_values', [$column => $new], [...$role, 'value_key' => $old, $column => $old]);
            }

            if (!$schema->hasRow('allowed_values', [...$role, 'value_key' => $new])) {
                $schema->updateRows('allowed_values', ['value_key' => $new], [...$role, 'value_key' => $old]);
            }
        }
    }

    /**
     * The correct names stay, because the older version of the application does not use them.
     */
    public function down(SchemaBuilder $schema): void
    {
    }
};
