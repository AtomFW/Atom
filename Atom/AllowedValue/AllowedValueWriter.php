<?php

declare(strict_types=1);

namespace Atom\AllowedValue;

use Atom\DataBase\Database;
use Atom\DataBase\Row;

/**
 * Adds rows to the table `allowed_values`. It checks nothing; applications use the module `AllowedValueManager`.
 */
final readonly class AllowedValueWriter
{
    /** Numbers below are left for values that later versions of the framework add. */
    public const int FIRST_OWN_ID = 10_001;

    public function __construct(private Database $database)
    {
    }

    /**
     * Call it in a transaction. When two processes add a value at the same moment, one of them gets
     * `UniqueConstraintViolationException` and has to start the transaction again.
     *
     * @param string $list Table and column, such as `users.status_id`
     * @return int Number of the new value
     */
    public function add(string $list, string $key, string $label, string $description = '', int $sortOrder = 100, ?int $addedBy = null): int
    {
        [$table, $column] = \explode('.', $list, 2);
        $last = $this->database->rawQuery("SELECT MAX(id) AS last_id FROM {$this->database->quotedTable('allowed_values')}")[0]['last_id'] ?? 0;
        $id = \max(self::FIRST_OWN_ID, Row::toInt($last) + 1);
        $this->database->insertRow('allowed_values', [
            'id' => $id,
            'table_name' => $table,
            'column_name' => $column,
            'value_key' => $key,
            'value_label' => $label,
            'description' => $description,
            'sort_order' => $sortOrder,
            'is_active' => 1,
            'is_system' => 0,
            'added_by' => $addedBy,
        ]);

        return $id;
    }
}
