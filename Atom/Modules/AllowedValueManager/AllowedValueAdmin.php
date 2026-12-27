<?php

declare(strict_types=1);

namespace Atom\Modules\AllowedValueManager;

use Atom\AllowedValue\AllowedList;
use Atom\AllowedValue\AllowedValue;
use Atom\AllowedValue\AllowedValues;
use Atom\AllowedValue\AllowedValueWriter;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\DataBase\Schema\SchemaInspector;
use Atom\Modules\PermissionManager\PermissionActor;
use Closure;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use LogicException;
use SortDirection;

/**
 * Changes of the table `allowed_values` made on behalf of one actor:
 *
 * - seeing needs the permission `values.view`, a change needs `values.edit`;
 * - people cannot switch off or delete a value that the framework needs (`is_system`);
 * - a value that some row has cannot be deleted, only switched off;
 * - the name used in code never changes;
 * - roles are changed only by the module `PermissionManager`, which checks what they give.
 */
final readonly class AllowedValueAdmin
{
    private const string ROLES = 'users.role_id';
    private const int MAX_TRIES = 5;

    /**
     * @param array<array-key, mixed> $usedIn List => other columns with its values
     * @param list<string> $needed Values named in the configuration, as `list.key`
     * @param (Closure(string): bool)|null $can Tells whether the person has a permission; null for a trusted actor
     */
    public function __construct(
        private Database $database,
        private AllowedValues $values,
        private PermissionActor $actor,
        private array $usedIn = [],
        private array $needed = [],
        private ?Closure $can = null,
    ) {
        if ($can === null && !$actor->isTrusted()) {
            throw new LogicException('A person needs a way of checking permissions.');
        }
    }

    /**
     * @return array<string, int> List => number of its values that may be chosen
     */
    public function lists(): array
    {
        $this->assertMay('values.view');
        $lists = [];
        foreach ($this->values->names() as $name) {
            $lists[$name] = \count(\array_filter($this->values->list($name)->all(), static fn(AllowedValue $value): bool => $value->isActive));
        }

        return $lists;
    }

    /**
     * @return list<array{id: int, key: string, label: string, description: string, sort_order: int, is_active: bool, is_system: bool}>
     */
    public function values(string $list): array
    {
        $this->assertMay('values.view');

        return \array_map(static fn(AllowedValue $value): array => [
            'id' => $value->id,
            'key' => $value->key,
            'label' => $value->label,
            'description' => $value->description,
            'sort_order' => $value->sortOrder,
            'is_active' => $value->isActive,
            'is_system' => $value->isSystem,
        ], $this->known($list)->all());
    }

    /**
     * Adds a value, also to a new list when the table and the column exist.
     *
     * @param string $key Name used in code; it cannot be changed later
     * @param string $label Name for people; the key when empty
     * @return int Number of the value
     */
    public function add(string $list, string $key, string $label = '', string $description = '', int $sortOrder = 100): int
    {
        $this->assertMayChange($list);
        [$table, $column] = $this->split($list);
        if (\preg_match('/^[a-z][a-z0-9_-]{0,79}$/D', $key) !== 1) {
            throw AllowedValueChangeException::invalid("\"{$key}\" is not a name for code. Use up to 80 small letters, digits, _ and -, with a letter first.");
        }
        $label = self::text($label === '' ? $key : $label, 120);
        $description = self::text($description, 255);
        $sortOrder = self::order($sortOrder);

        for ($try = 1; true; $try++) {
            if ($this->database->exists('allowed_values', ['table_name' => $table, 'column_name' => $column, 'value_key' => $key])) {
                throw AllowedValueChangeException::invalid("{$list} already has the value \"{$key}\". It may be switched off.");
            }
            try {
                return $this->changed(function () use ($list, $key, $label, $description, $sortOrder): int {
                    $id = new AllowedValueWriter($this->database)->add($list, $key, $label, $description, $sortOrder, $this->actor->userId);
                    $this->record('add', $list, $key, ['id' => $id, 'value_label' => $label, 'description' => $description, 'sort_order' => $sortOrder]);

                    return $id;
                });
            } catch (UniqueConstraintViolationException $e) {
                // Somebody else took the number or the name at the same moment.
                if ($try >= self::MAX_TRIES) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Changes what people see. Null leaves a part as it was.
     */
    public function change(string $list, string $key, ?string $label = null, ?string $description = null, ?int $sortOrder = null): void
    {
        $this->assertMayChange($list);
        $value = $this->value($list, $key);
        $new = \array_filter([
            'value_label' => $label === null ? null : self::text($label, 120),
            'description' => $description === null ? null : self::text($description, 255),
            'sort_order' => $sortOrder === null ? null : self::order($sortOrder),
        ], static fn(string|int|null $part): bool => $part !== null);
        if ($new === []) {
            throw AllowedValueChangeException::invalid('Give a new label, description or order.');
        }
        if (($new['value_label'] ?? 'x') === '') {
            throw AllowedValueChangeException::invalid('The label must not be empty.');
        }

        $old = ['value_label' => $value->label, 'description' => $value->description, 'sort_order' => $value->sortOrder];
        $this->changed(function () use ($value, $list, $key, $new, $old): void {
            $this->database->updateRows('allowed_values', $new, ['id' => $value->id]);
            $this->record('change', $list, $key, ['old' => \array_intersect_key($old, $new), 'new' => $new]);
        });
    }

    /**
     * Stops offering the value. Rows that have it keep it.
     */
    public function switchOff(string $list, string $key): void
    {
        $this->setActive($list, $key, false);
    }

    public function switchOn(string $list, string $key): void
    {
        $this->setActive($list, $key, true);
    }

    /**
     * Deletes a value that no row has.
     */
    public function delete(string $list, string $key): void
    {
        $this->assertMayChange($list);
        $value = $this->value($list, $key);
        if ($value->isSystem) {
            throw AllowedValueChangeException::invalid("\"{$key}\" is needed by the framework, so it cannot be deleted.");
        }
        if (\in_array("{$list}.{$key}", $this->needed, true)) {
            throw AllowedValueChangeException::invalid("\"{$key}\" is named in \"automaticRoles\" in config/permission.php. Remove it there first.");
        }

        $this->changed(function () use ($value, $list, $key): void {
            $places = $this->placesOf($value);
            if ($places !== []) {
                throw AllowedValueChangeException::invalid("\"{$key}\" is used in " . \implode(', ', $places) . '. Switch it off instead.');
            }
            $this->database->deleteRows('allowed_values', ['id' => $value->id]);
            $this->record('delete', $list, $key, ['id' => $value->id, 'value_label' => $value->label, 'description' => $value->description]);
        });
    }

    /**
     * @return list<array{happened_at: int, actor_id: ?int, actor_name: string, action: string, list: string, key: string, details: mixed}>
     *     Changes from the newest one
     */
    public function history(string $list = '', int $limit = 50, int $offset = 0): array
    {
        $this->assertMay('values.view');

        return $this->withTable(fn(): array => \array_map(static fn(array $row): array => [
            'happened_at' => Row::toInt($row['happened_at']),
            'actor_id' => $row['actor_id'] === null ? null : Row::toInt($row['actor_id']),
            'actor_name' => Row::toString($row['actor_name']),
            'action' => Row::toString($row['action']),
            'list' => Row::toString($row['list_name']),
            'key' => Row::toString($row['value_key']),
            'details' => \json_decode(Row::toString($row['details']), true, 8, \JSON_THROW_ON_ERROR),
        ], $this->database->fetchRows(
            'allowed_value_history',
            $list === '' ? [] : ['list_name' => $list],
            orderBy: 'id',
            direction: SortDirection::Descending,
            limit: \clamp($limit, 1, 200),
            offset: \max(0, $offset),
        )));
    }

    private function setActive(string $list, string $key, bool $isActive): void
    {
        $this->assertMayChange($list);
        $value = $this->value($list, $key);
        if ($value->isSystem && !$isActive && !$this->actor->isTrusted()) {
            throw AllowedValueChangeException::forbidden("\"{$key}\" is needed by the framework, so it can be switched off only in the terminal.");
        }
        if ($value->isActive === $isActive) {
            return;
        }
        $this->changed(function () use ($value, $list, $key, $isActive): void {
            $this->database->updateRows('allowed_values', ['is_active' => (int) $isActive], ['id' => $value->id]);
            $this->record($isActive ? 'switch-on' : 'switch-off', $list, $key, []);
        });
    }

    /**
     * @return list<string> Columns that have the value
     */
    private function placesOf(AllowedValue $value): array
    {
        $inspector = new SchemaInspector($this->database);
        $columns = [$value->list, ...Settings::texts((array) ($this->usedIn[$value->list] ?? []))];

        return \array_values(\array_filter(\array_unique($columns), function (string $place) use ($inspector, $value): bool {
            [$table, $column] = $this->split($place, isNew: false);
            if (!$inspector->columnExists($this->database->table($table), $column)) {
                return $place === $value->list
                    ? false
                    : throw AllowedValueChangeException::invalid("The database has no column {$place}, named in \"usedIn\" in config/database.php.");
            }
            // Some tables keep the name instead of the number.
            $wanted = $inspector->isTextColumn($this->database->table($table), $column) ? [(string) $value->id, $value->key] : [$value->id];

            return $this->database->exists($table, [$column => $wanted]);
        }));
    }

    /**
     * @return array{string, string}
     */
    private function split(string $list, bool $isNew = true): array
    {
        if (\preg_match('/^([A-Za-z_]\w{0,63})\.([A-Za-z_]\w{0,63})$/D', $list, $parts) !== 1) {
            throw AllowedValueChangeException::invalid("\"{$list}\" is not a name of a list. Write the table and the column, for example orders.status_id.");
        }
        $isKnown = !$isNew || isset($this->values->ofTable($parts[1])[$parts[2]]) || isset($this->usedIn[$list]);
        if (!$isKnown && !new SchemaInspector($this->database)->columnExists($this->database->table($parts[1]), $parts[2])) {
            throw AllowedValueChangeException::invalid("There is no list {$list} and the database has no such column.");
        }

        return [$parts[1], $parts[2]];
    }

    private function known(string $list): AllowedList
    {
        [$table, $column] = $this->split($list, isNew: false);

        return $this->values->ofTable($table)[$column]
            ?? throw AllowedValueChangeException::notFound("There is no list {$list}.");
    }

    private function value(string $list, string $key): AllowedValue
    {
        // A change must not start from what the cache remembers.
        $this->values->forget();

        return \array_find($this->known($list)->all(), static fn(AllowedValue $value): bool => $value->key === $key)
            ?? throw AllowedValueChangeException::notFound("{$list} has no value \"{$key}\".");
    }

    private function assertMayChange(string $list): void
    {
        $this->assertMay('values.edit');
        if ($list === self::ROLES && !$this->actor->isTrusted()) {
            throw AllowedValueChangeException::forbidden('Roles are changed with the module PermissionManager, which checks what they give.');
        }
    }

    private function assertMay(string $permission): void
    {
        if ($this->can !== null && !($this->can)($permission)) {
            throw AllowedValueChangeException::forbidden("This needs the permission {$permission}.");
        }
    }

    private static function text(string $text, int $length): string
    {
        $text = \trim($text);
        if (!\mb_check_encoding($text, 'UTF-8') || \mb_strlen($text) > $length || \preg_match('/\p{Cc}/u', $text) === 1) {
            throw AllowedValueChangeException::invalid("A text may have up to {$length} characters, without new lines.");
        }

        return $text;
    }

    private static function order(int $order): int
    {
        return $order >= 0 && $order <= 65_535 ? $order : throw AllowedValueChangeException::invalid('The order must be a number from 0 to 65535.');
    }

    /**
     * @template T
     * @param Closure(): T $write
     * @return T
     */
    private function changed(Closure $write): mixed
    {
        $result = $this->withTable(fn(): mixed => $this->database->transactional($write));
        $this->values->forget();

        return $result;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function record(string $action, string $list, string $key, array $details): void
    {
        $this->database->insertRow('allowed_value_history', [
            'happened_at' => \time(),
            'actor_id' => $this->actor->userId,
            'actor_name' => $this->actor->name,
            'action' => $action,
            'list_name' => $list,
            'value_key' => $key,
            'details' => \json_encode($details, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function withTable(Closure $work): mixed
    {
        try {
            return $work();
        } catch (TableNotFoundException $e) {
            throw new LogicException(
                'The table of the history of allowed values does not exist. Run: php atom.php module:migrate AllowedValueManager',
                previous: $e,
            );
        }
    }
}
