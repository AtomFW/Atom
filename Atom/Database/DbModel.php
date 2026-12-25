<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Atom\Atom;
use Atom\Filter\TypeCaster;
use Atom\Model;
use Atom\Types\Point;
use Generator;
use PDOStatement;
use RuntimeException;
use SortDirection;

use function array_keys;
use function clamp;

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
        $readTypes = $db::prioritizeTheMoppingArrayOfTypes($rawTypes, false);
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
        return self::requireDatabase()->insertBatch(static::tableName(), $rows, $chunkSize);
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
        return $db->updateRows(
            static::tableName(),
            self::mapCriteriaColumns($db, $data),
            self::mapCriteriaColumns($db, $where),
        );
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
     * @param array<string, mixed> $input
     * @return array<string, mixed>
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
     * Inserts the current model instance into the database using non-destructive type extraction.
     */
    public function save(): bool
    {
        $db = self::requireDatabase();
        $tableName = static::tableName();
        $attributes = static::attributes();
        $rawTypes = static::attributesTypes();

        $writeTypes = $db::prioritizeTheMoppingArrayOfTypes($rawTypes, true);
        $attributesKeys = $db->resolveKeys($attributes);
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

        $probe = isset(Atom::$app) ? Atom::$app->probe : null;
        $dbSpan = $probe !== null
            ? $probe->startSpan('db.insert:' . $tableName, 'database', __FILE__, __LINE__, ['table' => $tableName, 'model' => static::class])
            : '';

        try {
            $db->insertRow($tableName, $row);
        } finally {
            if ($probe !== null && $dbSpan !== '') {
                $probe->endSpan($dbSpan);
            }
        }

        return true;
    }

    /**
     * Prepares a parameterized SQL statement on the active PDO connection.
     */
    public static function prepare(string $sql): PDOStatement
    {
        return self::requireDatabase()->pdo->prepare($sql);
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
            $readTypes = $db::prioritizeTheMoppingArrayOfTypes($rawTypes, false);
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
        $readTypes = $db::prioritizeTheMoppingArrayOfTypes($rawTypes, false);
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
                $db->quoteIdentifier($orderBy),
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
