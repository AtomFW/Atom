<?php

/**
 * Puts the roles made in the application on the list `users.role_id`, so they can also be main roles.
 */

declare(strict_types=1);

use Atom\AllowedValue\AllowedValueWriter;
use Atom\DataBase\Row;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        if (!$schema->hasTable('allowed_values') || !$schema->hasTable('permission_roles')) {
            return;
        }

        $database = $schema->database();
        foreach ($database->fetchRows('permission_roles', orderBy: 'id', limit: 0) as $role) {
            $row = new Row($role);
            if (!$schema->hasRow('allowed_values', ['table_name' => 'users', 'column_name' => 'role_id', 'value_key' => $role['name']])) {
                new AllowedValueWriter($database)->add('users.role_id', $row->string('name'), $row->string('label'), $row->string('description'));
            }
        }
    }

    /**
     * The roles stay, because people may already have them.
     */
    public function down(SchemaBuilder $schema): void
    {
    }
};
