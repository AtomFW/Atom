<?php

declare(strict_types=1);

namespace Atom\AllowedValue;

use Atom\DataBase\Row;

/**
 * One value from the table `allowed_values`, for example the status `active` of a person.
 */
final readonly class AllowedValue
{
    /**
     * @param int $id Number kept in other tables
     * @param string $list Table and column the value is for, such as `users.status_id`
     * @param string $key Name used in code
     * @param string $label Name for people, used when there is no translation
     * @param bool $isActive False when it cannot be chosen any more; rows that already have it keep it
     * @param bool $isSystem True when the framework needs it
     */
    public function __construct(
        public int $id,
        public string $list,
        public string $key,
        public string $label,
        public string $description = '',
        public int $sortOrder = 100,
        public bool $isActive = true,
        public bool $isSystem = false,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::toInt($row['id']),
            Row::toString($row['table_name']) . '.' . Row::toString($row['column_name']),
            Row::toString($row['value_key']),
            Row::toString($row['value_label'] ?? $row['value_key']),
            Row::toString($row['description'] ?? ''),
            Row::toInt($row['sort_order'] ?? 100),
            Row::toInt($row['is_active'] ?? 1) === 1,
            Row::toInt($row['is_system'] ?? 0) === 1,
        );
    }
}
