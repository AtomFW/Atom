<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Atom\AllowedValue\AllowedList;
use Atom\AllowedValue\AllowedValueException;
use Atom\Atom;
use Atom\Filter\TypeCaster;
use Atom\Model;
use Atom\Types\Point;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Generator;
use LogicException;
use PDOStatement;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use SortDirection;

use function array_diff_key;
use function array_fill_keys;
use function array_intersect_key;
use function array_keys;
use function clamp;
use function implode;

/**
 * Base Active Record model for database-backed entities with automatic,
 * reflection-cached type casting via `Atom\Filter\TypeCaster`.
 */
abstract class DbModel extends Model
{
    private static function requireDatabase(): Database
    {
        if (!isset(Atom::$app) || Atom::$app->db === null || Atom::$app->isNoDbMode()) {
            throw new RuntimeException('Database operations are disabled in stateless noDB / microservice mode.');
        }

        return Atom::$app->db;
    }
    /**
     * Name of the database table for the model.
     */
    abstract public static function tableName(): string;

    /**
     * Optional explicit column/property type mapping overrides.
     * Properties with native PHP 8.6 types or `#[Cast]` attributes are handled automatically
     * even when omitted from `attributesTypes()`.
     *
     * @return array<string, string|array<int, string>>
     */
    public static function attributesTypes(): array
    {
        return [];
    }

    /**
     * Primary key property/column name.
     */
    public static function primaryKey(): string
    {
        return 'id';
    }

    /**
     * Returns the configured database table prefix on the active connection.
     */
    public static function tablePrefix(): string
    {
        return self::requireDatabase()->getPrefix();
    }

    /**
     * Returns the full prefixed database table name for this model (`prefix` + `tableName()`).
     */
    public static function prefixedTableName(): string
    {
        return self::requireDatabase()->table(static::tableName());
    }

    /**
     * Fast `SELECT 1 ... LIMIT 1` existence check for records matching `$where`.
     *
     * @param array<string, mixed> $where
     */
    public static function exists(array $where = []): bool
    {
        $db = self::requireDatabase();
        return $db->exists(static::tableName(), self::mapCriteriaColumns($db, $where));
    }

    /**
     * Counts records matching `$where` via parameterized `SELECT COUNT(*)`.
     *
     * @param array<string, mixed> $where
     */
    public static function count(array $where = []): int
    {
        $db = self::requireDatabase();
        return $db->countRows(static::tableName(), self::mapCriteriaColumns($db, $where));
    }

    /**
     * Streams hydrated model instances in `O(1)` memory using a PHP `Generator`.
     *
     * @param array<string, mixed> $where
     * @return Generator<int, static>
     */
    public static function streamAll(
        array $where = [],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
        int $limit = 0,
    ): Generator {
        $db = self::requireDatabase();
        $rawTypes = static::attributesTypes();
        $readTypes = $db::prioritizeTheMappingArrayOfTypes($rawTypes, false);
        $mappedCriteria = self::mapCriteriaColumns($db, $where);
        $mappedOrder = $orderBy !== null && $orderBy !== ''
            ? (string) ($db->propertyToColumnName([$orderBy => $orderBy])[$orderBy] ?? $orderBy)
            : null;

        foreach ($db->streamTable(static::tableName(), $mappedCriteria, ['*'], $mappedOrder, $direction, $limit) as $index => $row) {
            $normalizedData = $db->columnNameToProperty($row);
            /** @var static $hydrated */
            $hydrated = TypeCaster::hydrateFromDatabase(static::class, $normalizedData, $readTypes);
            yield $index => $hydrated;
        }
    }

    /**
     * High-speed batch insert into the model's table.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function insertBatch(array $rows, int $chunkSize = 500): int
    {
        $db = self::requireDatabase();
        foreach ($rows as $row) {
            self::assertAllowed($row);
        }

        return $db->insertBatch(static::tableName(), $rows, $chunkSize);
    }

    /**
     * Parameterized bulk update matching `$where`.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public static function updateWhere(array $data, array $where): int
    {
        $db = self::requireDatabase();
        $row = self::mapCriteriaColumns($db, $data);
        self::assertAllowed($row);

        return $db->updateRows(static::tableName(), $row, self::mapCriteriaColumns($db, $where));
    }

    /**
     * Parameterized bulk delete matching `$where`.
     *
     * @param array<string, mixed> $where
     */
    public static function deleteWhere(array $where): int
    {
        $db = self::requireDatabase();
        return $db->deleteRows(static::tableName(), self::mapCriteriaColumns($db, $where));
    }

    /**
     * @template TValue
     * @param array<string, TValue> $input
     * @return array<string, TValue>
     */
    private static function mapCriteriaColumns(Database $db, array $input): array
    {
        if ($input === []) {
            return [];
        }

        $keys = $db->resolveKeys(array_keys($input));
        $colMap = $db->propertyToColumnName($keys);
        $mapped = [];
        foreach ($input as $prop => $val) {
            $colName = (string) ($colMap[$prop] ?? $prop);
            $mapped[$colName] = $val;
        }

        return $mapped;
    }

    /**
     * A record of the database accepts from a visitor only the fields that have validation rules or are described
     * in `form()`. Override this method to choose the fields yourself.
     *
     * @return list<string>
     */
    #[\Override]
    public function fillable(): array
    {
        $described = [...$this->form(), ...$this->rules()];
        unset($described['base']);

        return array_keys($described);
    }

    /**
     * Names the lists from the table `allowed_values` for columns that do not have their own one, for example
     * `['approver_status_id' => 'users.status_id']`. The list `orders.status_id` is found without it.
     *
     * @return array<string, string> Property or column => list
     */
    public static function allowedLists(): array
    {
        return [];
    }

    /**
     * Values given by name to a new record whose property is null, for example `['statusId' => 'active']`.
     *
     * @return array<string, string> Property => name of the value
     */
    public static function allowedDefaults(): array
    {
        return [];
    }

    #[\Override]
    public function allowedList(string $attribute): ?AllowedList
    {
        if (!isset(Atom::$app) || Atom::$app->allowedValues === null || Atom::$app->db === null) {
            return null;
        }
        $db = Atom::$app->db;
        $attributes = $db->resolveKeys(static::attributes());
        $column = $db->propertyToColumnName([$attribute => $attributes[$attribute] ?? $attribute])[$attribute] ?? $attribute;

        return self::listsOfColumns()[$column] ?? null;
    }

    /**
     * Inserts the current model instance into the database using non-destructive type extraction.
     *
     * @throws AllowedValueException When a value is not on the list of its column
     * @throws UniqueConstraintViolationException When another record already has a value that must not repeat
     */
    public function save(): bool
    {
        $db = self::requireDatabase();
        foreach (static::allowedDefaults() as $property => $name) {
            $this->{$property} ??= ($this->allowedList($property)
                ?? throw new LogicException(static::class . "::allowedDefaults() names \"{$property}\", which has no list in the table allowed_values."))
                ->id($name);
        }
        $row = $this->rowForDatabase($db);
        self::assertAllowed($row);
        // An empty key is left out, because PostgreSQL does not replace NULL with the next number.
        foreach (\array_keys(self::mapCriteriaColumns($db, [static::primaryKey() => null])) as $key) {
            if (\count($row) > 1 && !isset($row[$key])) {
                unset($row[$key]);
            }
        }
        $id = self::measured('insert', static fn(): int|string => $db->insertRow(static::tableName(), $row));
        $this->rememberId($id);

        return true;
    }

    /**
     * Gives a new record the number that the database has just assigned to it. A key set by the application stays.
     */
    private function rememberId(int|string $id): void
    {
        $primaryKey = static::primaryKey();
        if ((int) $id === 0 || !empty($this->{$primaryKey}) || !\property_exists($this, $primaryKey)) {
            return;
        }

        $property = new ReflectionProperty($this, $primaryKey);
        if ($property->isReadOnly() || $property->isStatic()) {
            return;
        }

        $type = $property->getType();
        $isText = $type instanceof ReflectionNamedType && $type->getName() === 'string';
        $property->setValue($this, $isText || !\is_numeric($id) ? (string) $id : (int) $id);
    }

    /**
     * Writes the properties of a record that is already in the database, found by its primary key.
     *
     * @param string ...$properties Only these properties; all of them when none is given
     * @return int Number of changed rows; MySQL returns 0 when the values were the same
     */
    public function saveChanges(string ...$properties): int
    {
        $db = self::requireDatabase();
        $primaryKey = static::primaryKey();
        $id = $this->{$primaryKey} ?? null;
        if ($id === null || $id === '') {
            throw new LogicException(static::class . '::saveChanges() needs the primary key; use save() for a new record.');
        }

        $criteria = self::mapCriteriaColumns($db, [$primaryKey => $id]);
        $row = $this->rowForDatabase($db);
        if ($properties !== []) {
            $columns = self::mapCriteriaColumns($db, array_fill_keys($properties, true));
            $unknown = array_diff_key($columns, $row);
            if ($unknown !== []) {
                throw new LogicException(static::class . ' does not store: ' . implode(', ', array_keys($unknown)) . '.');
            }
            $row = array_intersect_key($row, $columns);
        }
        $row = array_diff_key($row, $criteria);
        self::assertAllowed($row, $criteria);

        return $row === []
            ? 0
            : self::measured('update', static fn(): int => $db->updateRows(static::tableName(), $row, $criteria));
    }

    /**
     * Refuses a value that is not on the list of its column. Null is left to the database.
     *
     * @param array<string, mixed> $row Column => value
     * @param array<string, mixed>|null $criteria Finds the changed record, which may keep a value that was switched off
     */
    private static function assertAllowed(array $row, ?array $criteria = null): void
    {
        if (!isset(Atom::$app) || Atom::$app->allowedValues?->checksModels !== true) {
            return;
        }

        foreach (array_intersect_key(self::listsOfColumns(), $row) as $column => $list) {
            $value = $row[$column];
            if ($value === null) {
                continue;
            }
            $found = \is_int($value) || \is_string($value) ? $list->find($value) : null;
            if ($found?->isActive === true) {
                continue;
            }
            $isKept = $found !== null && $criteria !== null
                && Row::toString(self::requireDatabase()->fetchValue(static::tableName(), $column, $criteria)) === Row::toString($value);
            if (!$isKept) {
                throw $list->unknown(\is_scalar($value) ? (string) $value : \get_debug_type($value));
            }
        }
    }

    /**
     * @return array<string, AllowedList> Column => list
     */
    private static function listsOfColumns(): array
    {
        $allowed = Atom::$app->allowedValues;
        if ($allowed === null) {
            return [];
        }
        $lists = $allowed->ofTable(static::tableName());
        foreach (self::mapCriteriaColumns(self::requireDatabase(), static::allowedLists()) as $column => $name) {
            $lists[$column] = $allowed->list($name);
        }

        return $lists;
    }

    /**
     * @return array<string, mixed> Values ready to be stored, by the name of the column
     */
    private function rowForDatabase(Database $db): array
    {
        $rawTypes = static::attributesTypes();

        $writeTypes = $db::prioritizeTheMappingArrayOfTypes($rawTypes, true);
        $attributesKeys = $db->resolveKeys(static::attributes());
        $filteredKeys = $db::filterIgnoredTypes($attributesKeys, $writeTypes);

        // Preserve column mapping from attributes() rather than overwriting with type names
        $activePropertyMap = [];
        foreach ($attributesKeys as $prop => $col) {
            if (isset($filteredKeys[$prop])) {
                $activePropertyMap[$prop] = $col;
            }
        }

        $propertyToColumnName = $db->propertyToColumnName($activePropertyMap);
        $extractedValues = TypeCaster::extractForDatabase($this, $activePropertyMap, $rawTypes);
        $row = [];
        foreach ($db->bindValuesToProperty($propertyToColumnName, $extractedValues) as $property => $value) {
            // The database layer writes points in the way each database expects.
            $row[$propertyToColumnName[$property]] = ($this->{$property} ?? null) instanceof Point ? $this->{$property} : $value;
        }

        return $row;
    }

    /**
     * @template T
     * @param callable(): T $query
     * @return T
     */
    private static function measured(string $operation, callable $query): mixed
    {
        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        $table = static::tableName();
        $dbSpan = $probe !== null
            ? $probe->startSpan("db.{$operation}:{$table}", 'database', __FILE__, __LINE__, ['table' => $table, 'model' => static::class])
            : '';

        try {
            return $query();
        } finally {
            if ($probe !== null && $dbSpan !== '') {
                $probe->endSpan($dbSpan);
            }
        }
    }

    /**
     * Prepares a parameterized SQL statement on the active PDO connection.
     */
    public static function prepare(string $sql): PDOStatement
    {
        $db = self::requireDatabase();

        return $db->getPdo()->prepare($db->interpolatePrefix($sql));
    }

    /**
     * Fetches a single record matching `$where` and hydrates it into `static`.
     *
     * @param array<string, mixed> $where
     */
    public static function findOne(array $where): static|false
    {
        $db = self::requireDatabase();
        $tableName = static::tableName();
        $whereKeys = $db->resolveKeys(array_keys($where));
        $selectList = static::attributes();
        $rawTypes = static::attributesTypes();
        $readTypes = null;
        $selectColumnsMap = null;

        if ($selectList !== []) {
            $readTypes = $db::prioritizeTheMappingArrayOfTypes($rawTypes, false);
            $selectKeys = $db->resolveKeys($selectList);
            $selectColumnsMap = $db->propertyToColumnName($selectKeys);
            $selectExpressions = $db->mapColumnFromTypes($selectColumnsMap, $readTypes);
            $qb = $db->selectFrom($tableName, $selectExpressions);
        } else {
            $qb = $db->selectFrom($tableName);
        }

        $whereColumnMap = $db->propertyToColumnName($whereKeys);
        $whereParams = $db->bindValuesToProperty($whereColumnMap, $where);

        $qb = $db->attributesToAutoBindsComparisonsProperty($qb, $whereColumnMap);
        $qb->setParameters($whereParams)->setMaxResults(1);

        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        $dbSpan = $probe !== null
            ? $probe->startSpan('db.findOne:' . $tableName, 'database', __FILE__, __LINE__, ['table' => $tableName, 'model' => static::class])
            : '';

        try {
            $row = $db->fetchBuilt($qb)[0] ?? false;
        } finally {
            if ($probe !== null && $dbSpan !== '') {
                $probe->endSpan($dbSpan, ['hit' => isset($row) && $row !== false]);
            }
        }

        if ($row === false) {
            return false;
        }

        if ($selectColumnsMap !== null) {
            $mappedRow = [];
            foreach ($selectColumnsMap as $propKey => $colName) {
                if (\array_key_exists($colName, $row)) {
                    $mappedRow[$propKey] = $row[$colName];
                }
            }
            $normalizedData = $mappedRow;
        } else {
            $normalizedData = $db->columnNameToProperty($row);
        }

        /** @var static */
        return TypeCaster::hydrateFromDatabase(static::class, $normalizedData, $readTypes);
    }

    /**
     * Fetches multiple records with optional ordering (via PHP 8.6 `\SortDirection`) and clamped limit.
     *
     * @param array<string, mixed> $where
     * @return list<static>
     */
    public static function findAll(
        array $where = [],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
        int $limit = 100,
        int $offset = 0,
    ): array {
        $db = self::requireDatabase();
        $tableName = static::tableName();
        $selectList = static::attributes();
        $rawTypes = static::attributesTypes();
        $readTypes = $db::prioritizeTheMappingArrayOfTypes($rawTypes, false);
        $selectColumnsMap = null;

        if ($selectList !== []) {
            $selectKeys = $db->resolveKeys($selectList);
            $selectColumnsMap = $db->propertyToColumnName($selectKeys);
            $selectExpressions = $db->mapColumnFromTypes($selectColumnsMap, $readTypes);
            $qb = $db->selectFrom($tableName, $selectExpressions);
        } else {
            $qb = $db->selectFrom($tableName);
        }

        if ($where !== []) {
            $whereKeys = $db->resolveKeys(array_keys($where));
            $whereColumnMap = $db->propertyToColumnName($whereKeys);
            $whereParams = $db->bindValuesToProperty($whereColumnMap, $where);
            $qb = $db->attributesToAutoBindsComparisonsProperty($qb, $whereColumnMap);
            $qb->setParameters($whereParams);
        }

        if ($orderBy !== null && $orderBy !== '') {
            $qb->orderBy(
                $db->quoteIdentifier((string) ($db->propertyToColumnName([$orderBy => $orderBy])[$orderBy] ?? $orderBy)),
                $direction === SortDirection::Descending ? 'DESC' : 'ASC',
            );
        }

        $qb->setMaxResults(clamp($limit, 1, 10_000))
            ->setFirstResult(clamp($offset, 0, \PHP_INT_MAX));

        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        $dbSpan = $probe !== null
            ? $probe->startSpan('db.findAll:' . $tableName, 'database', __FILE__, __LINE__, ['table' => $tableName, 'model' => static::class, 'limit' => $limit])
            : '';

        try {
            $rows = $db->fetchBuilt($qb);
        } finally {
            if ($probe !== null && $dbSpan !== '') {
                $probe->endSpan($dbSpan, ['rows' => isset($rows) ? \count($rows) : 0]);
            }
        }

        $models = [];
        foreach ($rows as $row) {
            if ($selectColumnsMap !== null) {
                $mappedRow = [];
                foreach ($selectColumnsMap as $propKey => $colName) {
                    if (\array_key_exists($colName, $row)) {
                        $mappedRow[$propKey] = $row[$colName];
                    }
                }
                $normalizedData = $mappedRow;
            } else {
                $normalizedData = $db->columnNameToProperty($row);
            }

            /** @var static $hydrated */
            $hydrated = TypeCaster::hydrateFromDatabase(static::class, $normalizedData, $readTypes);
            $models[] = $hydrated;
        }

        return $models;
    }
}
