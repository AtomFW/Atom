<?php

declare(strict_types=1);

namespace Atom\AllowedValue;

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
            (int) $row['id'],
            "{$row['table_name']}.{$row['column_name']}",
            (string) $row['value_key'],
            (string) ($row['value_label'] ?? $row['value_key']),
            (string) ($row['description'] ?? ''),
            (int) ($row['sort_order'] ?? 100),
            (int) ($row['is_active'] ?? 1) === 1,
            (int) ($row['is_system'] ?? 0) === 1,
        );
    }
}
