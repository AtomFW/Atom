<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Atom\DateTime\DateTime;
use Atom\Filter\TypeCaster;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver as Drivers;
use Doctrine\DBAL\Driver\PDO\Connection as PDOConnection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySQLDriver;
use Doctrine\DBAL\Driver\PDO\OCI\Driver as OCIDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PGSQLDriver;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver as SQLiteDriver;
use Doctrine\DBAL\Driver\PDO\SQLSrv\Driver as SQLSrvDriver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Type;
use Generator;
use InvalidArgumentException;
use PDO;
use ReflectionClass;
use RuntimeException;
use SortDirection;

use function array_chunk;
use function array_combine;
use function array_diff;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace_recursive;
use function array_values;
use function clamp;
use function count;
use function ctype_digit;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function lcfirst;
use function preg_match;
use function preg_replace;
use function property_exists;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strlen;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;
use function ucwords;

/**
 * Database connection & query builder abstraction extending Doctrine DBAL Connection.
 */
class Database extends Connection
{
    public PDO $pdo;

    /** @var array<string, mixed> */
    private array $config = [];

    private Migrations $migrations;

    public Database $smartConnection;

    /** @var array<string, mixed> */
    private array $appConfig = [];

    public string $tablePrefix = '';

    /**
     * Read-only property hook exposing configured table prefix without allowing mutation via `$db->prefix`.
     */
    public string $prefix {
        get => $this->tablePrefix;
    }

    private bool $autoTranslateTypes = true;

    /** @var array<string, string> */
    private array $typeMap = [
        'datetime' => 'datetime_immutable',
        'datetimeimmutable' => 'datetime_immutable',
        'date' => 'date_immutable',
        'dateimmutable' => 'date_immutable',
        'time' => 'time_immutable',
        'timeimmutable' => 'time_immutable',
        'json' => 'json',
        'array' => 'json',
        'bool' => 'boolean',
        'boolean' => 'boolean',
        'int' => 'integer',
        'integer' => 'integer',
        'float' => 'float',
        'double' => 'float',
        'string' => 'string',
        'guid' => 'guid',
        'uuid' => 'guid',
        'ulid' => 'guid',
    ];

    /**
     * @param DateTime|array<string, mixed> $datetime
     * @param array<string, mixed>|Drivers $dbConfig
     */
    public function __construct(
        DateTime|array $datetime,
        #[\SensitiveParameter]
        array|Drivers $dbConfig = [],
        ?Configuration $config = null,
    ) {
        if (!$datetime instanceof DateTime) {
            /** @var Drivers $dbConfig */
            parent::__construct($datetime, $dbConfig, $config);
            return;
        }

        /** @var array<string, mixed> $dbConfig */
        $this->config = $dbConfig;
        $this->tablePrefix = self::sanitizePrefix((string) ($dbConfig['prefix'] ?? ''));
        $this->config['prefix'] = $this->tablePrefix;

        $dbDsn = (string) ($dbConfig['dsn'] ?? '');
        $username = (string) ($dbConfig['user'] ?? '');
        $password = (string) ($dbConfig['password'] ?? '');
        $options = isset($dbConfig['options']) && is_array($dbConfig['options']) ? $dbConfig['options'] : [];

        $this->pdo = new PDO($dbDsn, $username, $password, $options);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->smartConnection = static::fromExistingPdo($this->pdo);
        $this->smartConnection->setTablePrefix($this->tablePrefix);

        $this->migrations = new Migrations($this, $datetime);
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    public function getMigrations(): Migrations
    {
        return $this->migrations;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'builder', 'bulider', 'build', 'sql', 'query' => $this->qb(),
            'connect' => $this->smartConnection ?? $this,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromAppConfig(#[\SensitiveParameter] array $config): static
    {
        $params = $config;
        $params['wrapperClass'] = static::class;

        $dbalConfig = new Configuration();

        /** @var static $connection */
        $connection = DriverManager::getConnection($params, $dbalConfig);
        $connection->smartConnection = $connection;

        return $connection->boot($config);
    }

    /**
     * Sanitizes a raw SQL table prefix so only safe SQL identifier characters (`[a-zA-Z0-9_]`) remain.
     */
    public static function sanitizePrefix(string $prefix): string
    {
        return preg_replace('/[^a-zA-Z0-9_]/', '', $prefix) ?? '';
    }

    /**
     * Resolves a configured `Database` subclass from `config/database.php` (`wrapperClass` or `driver.wrapperClass`).
     *
     * @param array<string, mixed> $dbConfig
     * @return class-string<self>
     */
    public static function resolveWrapperClass(array $dbConfig): string
    {
        $driverBlock = isset($dbConfig['driver']) && is_array($dbConfig['driver']) ? $dbConfig['driver'] : [];
        $candidate = $driverBlock['wrapperClass'] ?? $dbConfig['wrapperClass'] ?? static::class;

        if (is_string($candidate) && $candidate !== '' && \is_a($candidate, self::class, true)) {
            return $candidate;
        }

        return static::class;
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    public function boot(array $appConfig): static
    {
        $this->appConfig = $appConfig;
        $this->tablePrefix = self::sanitizePrefix((string) ($appConfig['table_prefix'] ?? $appConfig['prefix'] ?? ''));
        $this->autoTranslateTypes = (bool) ($appConfig['auto_translate_types'] ?? true);

        if (isset($appConfig['type_map']) && is_array($appConfig['type_map'])) {
            $this->typeMap = [...$this->typeMap, ...$appConfig['type_map']];
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAppConfig(): array
    {
        return $this->appConfig;
    }

    public function getPrefix(): string
    {
        return $this->tablePrefix;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * Returns the configured table prefix when `$tableName` is `null` or empty,
     * or returns the prefixed table name when `$tableName` is provided.
     */
    public function prefix(?string $tableName = null, bool $alreadyPrefixed = false): string
    {
        if ($tableName === null || trim($tableName) === '') {
            return $this->tablePrefix;
        }

        return $this->table($tableName, alreadyPrefixed: $alreadyPrefixed);
    }

    public function hasPrefix(): bool
    {
        return $this->tablePrefix !== '';
    }

    /**
     * Strips the active (or overridden) table prefix from `$tableName` when present.
     */
    public function stripPrefix(string $tableName, ?string $prefixOverride = null): string
    {
        $prefix = $prefixOverride !== null ? self::sanitizePrefix($prefixOverride) : $this->tablePrefix;
        if ($prefix !== '' && str_starts_with($tableName, $prefix)) {
            return substr($tableName, strlen($prefix));
        }

        return $tableName;
    }

    /**
     * Replaces `{{prefix}}` tokens in SQL templates using an identifier-sanitized table prefix.
     */
    public function interpolatePrefix(string $sql, ?string $prefixOverride = null): string
    {
        if (!\str_contains($sql, '{{prefix}}')) {
            return $sql;
        }

        $safePrefix = $prefixOverride !== null ? self::sanitizePrefix($prefixOverride) : $this->tablePrefix;

        return str_replace('{{prefix}}', $safePrefix, $sql);
    }

    public function setTablePrefix(string $prefix): static
    {
        $sanitized = self::sanitizePrefix($prefix);
        $this->tablePrefix = $sanitized;
        $this->config['prefix'] = $sanitized;
        if (isset($this->smartConnection) && $this->smartConnection !== $this) {
            $this->smartConnection->tablePrefix = $sanitized;
            $this->smartConnection->config['prefix'] = $sanitized;
        }

        return $this;
    }

    public function enableAutoTypeTranslation(bool $enabled = true): static
    {
        $this->autoTranslateTypes = $enabled;
        return $this;
    }

    public function isAutoTypeTranslationEnabled(): bool
    {
        return $this->autoTranslateTypes;
    }

    /**
     * @param array<string, mixed> $overrideParams
     */
    public function switchDatabase(#[\SensitiveParameter] array $overrideParams): static
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive($this->appConfig, $overrideParams);

        return self::fromAppConfig($merged);
    }

    public function table(string $tableName, ?string $prefixOverride = null, bool $alreadyPrefixed = false): string
    {
        $prefix = $prefixOverride !== null ? self::sanitizePrefix($prefixOverride) : $this->tablePrefix;

        if ($prefix === '' || $alreadyPrefixed) {
            return $tableName;
        }

        return $prefix . $tableName;
    }

    /**
     * @return array{table: string, alias: string}
     */
    public function tableAlias(string $tableName, string $alias, ?string $prefixOverride = null): array
    {
        return [
            'table' => $this->table($tableName, $prefixOverride),
            'alias' => $alias,
        ];
    }

    public function qb(): QueryBuilder
    {
        return isset($this->smartConnection)
            ? $this->smartConnection->createQueryBuilder()
            : $this->createQueryBuilder();
    }

    /**
     * @param array<int|string, string>|string $columns
     */
    public function selectFrom(
        string $table,
        array|string $columns = ['*'],
        ?string $alias = null,
        ?string $prefixOverride = null,
    ): QueryBuilder {
        $qb = $this->qb();
        $qb->select(...(array) $columns);
        $qb->from($this->table($table, $prefixOverride), $alias ?? 't');

        return $qb;
    }

    public function insertInto(string $table, ?string $prefixOverride = null): QueryBuilder
    {
        $qb = $this->qb();
        $qb->insert($this->table($table, $prefixOverride));

        return $qb;
    }

    public function updateTable(string $table, ?string $prefixOverride = null): QueryBuilder
    {
        $qb = $this->qb();
        $qb->update($this->table($table, $prefixOverride));

        return $qb;
    }

    public function deleteFrom(string $table, ?string $prefixOverride = null): QueryBuilder
    {
        $qb = $this->qb();
        $qb->delete($this->table($table, $prefixOverride));

        return $qb;
    }

    public function transactionalFast(callable $callback): mixed
    {
        return $this->transactional($callback);
    }

    public function convertToDatabaseValue(mixed $value, string $type): mixed
    {
        $resolvedType = $this->typeMap[$type] ?? $type;
        if (!Type::hasType($resolvedType)) {
            return TypeCaster::castToDatabase($value, $type);
        }

        return Type::getType($resolvedType)->convertToDatabaseValue($value, $this->getDatabasePlatform());
    }

    public function convertToPhpValue(mixed $value, string $type): mixed
    {
        $resolvedType = $this->typeMap[$type] ?? $type;
        if (!Type::hasType($resolvedType)) {
            return TypeCaster::castFromDatabase($value, $type);
        }

        return Type::getType($resolvedType)->convertToPHPValue($value, $this->getDatabasePlatform());
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $resultTypes
     * @return array<string, mixed>
     */
    public function translateRowToPhp(array $row, array $resultTypes): array
    {
        foreach ($resultTypes as $column => $type) {
            if (!array_key_exists($column, $row)) {
                continue;
            }

            $row[$column] = $this->convertToPhpValue($row[$column], (string) $type);
        }

        return $row;
    }

    public function registerPhpTypeMap(string $phpClassOrScalar, string $dbalType): static
    {
        $this->typeMap[$phpClassOrScalar] = $dbalType;
        return $this;
    }

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        if (isset($this->smartConnection) && $this->smartConnection !== $this) {
            return $this->smartConnection->quoteSingleIdentifier($identifier);
        }

        return $this->quoteSingleIdentifier($identifier);
    }

    /**
     * Resolves and quotes a prefixed table name (`$db->quotedTable('users')` -> `` `at_users` ``).
     */
    public function quotedTable(string $tableName, ?string $prefixOverride = null, bool $alreadyPrefixed = false): string
    {
        $resolved = $this->table($this->assertSafeIdentifier($tableName), $prefixOverride, $alreadyPrefixed);

        return $this->quoteIdentifier($this->assertSafeIdentifier($resolved));
    }

    public static function fromExistingPdo(PDO $pdo): Database
    {
        $params = ['pdo' => $pdo];
        $config = new Configuration();

        $driver = match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => new MySQLDriver(),
            'sqlite' => new SQLiteDriver(),
            'pgsql' => new PGSQLDriver(),
            'sqlsrv' => new SQLSrvDriver(),
            'oci' => new OCIDriver(),
            default => throw new RuntimeException('Unsupported PDO database driver.', 1),
        };

        $instance = new static($params, $driver, $config);
        $instance->pdo = $pdo;
        $instance->smartConnection = $instance;
        $driverConnection = new PDOConnection($pdo);

        $reflection = new ReflectionClass(Connection::class);
        $propName = property_exists(Connection::class, '_conn') ? '_conn' : 'connection';
        $property = $reflection->getProperty($propName);
        $property->setValue($instance, $driverConnection);

        return $instance;
    }

    /**
     * Returns the underlying PDO handle regardless of whether `Database` was booted via DSN, PDO, or DBAL config.
     */
    public function getPdo(): PDO
    {
        if (isset($this->pdo)) {
            return $this->pdo;
        }

        $native = $this->activeDbal()->getNativeConnection();
        if ($native instanceof PDO) {
            $this->pdo = $native;
            return $native;
        }

        throw new RuntimeException('Underlying PDO connection is not available on this Database instance.');
    }

    /**
     * Returns the lowercase database driver name (`'mysql'`, `'sqlite'`, `'pgsql'`, `'sqlsrv'`, `'oci'`).
     */
    public function driverName(): string
    {
        if (isset($this->pdo)) {
            return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        }

        $native = $this->activeDbal()->getNativeConnection();
        if ($native instanceof PDO) {
            $this->pdo = $native;
            return strtolower((string) $native->getAttribute(PDO::ATTR_DRIVER_NAME));
        }

        $platformClass = strtolower($this->activeDbal()->getDatabasePlatform()::class);
        return match (true) {
            \str_contains($platformClass, 'sqlite') => 'sqlite',
            \str_contains($platformClass, 'postgres'), \str_contains($platformClass, 'pgsql') => 'pgsql',
            \str_contains($platformClass, 'sqlserver'), \str_contains($platformClass, 'mssql') => 'sqlsrv',
            \str_contains($platformClass, 'oracle'), \str_contains($platformClass, 'oci') => 'oci',
            default => 'mysql',
        };
    }

    /**
     * Executes a parameterized SELECT query (interpolating `{{prefix}}`) and returns all associative rows,
     * deterministically freeing the cursor in `finally`.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function rawQuery(string $sql, array $params = []): array
    {
        $dbal = $this->activeDbal();
        $result = $dbal->executeQuery($this->interpolatePrefix($sql), $params, $this->inferDbalParamTypes($params));
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = $result->fetchAllAssociative();
        } finally {
            $result->free();
        }

        return $rows;
    }

    /**
     * Executes a parameterized write statement (interpolating `{{prefix}}`) and returns affected row count.
     *
     * @param array<int|string, mixed> $params
     */
    public function rawExecute(string $sql, array $params = []): int
    {
        $dbal = $this->activeDbal();

        return (int) $dbal->executeStatement($this->interpolatePrefix($sql), $params, $this->inferDbalParamTypes($params));
    }

    /**
     * Streams associative rows one-by-one (`O(1)` memory) using a PHP `Generator` and frees the DB cursor in `finally`.
     *
     * @param array<int|string, mixed> $params
     * @return Generator<int, array<string, mixed>>
     */
    public function stream(string $sql, array $params = []): Generator
    {
        $dbal = $this->activeDbal();
        $result = $dbal->executeQuery($this->interpolatePrefix($sql), $params, $this->inferDbalParamTypes($params));

        try {
            $index = 0;
            while (($row = $result->fetchAssociative()) !== false) {
                yield $index => $row;
                $index++;
            }
        } finally {
            $result->free();
        }
    }

    /**
     * Streams rows from a prefixed table in `O(1)` memory with criteria, `\SortDirection`, and optional limit/offset.
     *
     * @param array<string, mixed> $criteria
     * @param list<string> $columns
     * @return Generator<int, array<string, mixed>>
     */
    public function streamTable(
        string $table,
        array $criteria = [],
        array $columns = ['*'],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
        int $limit = 0,
        int $offset = 0,
    ): Generator {
        [$sql, $params] = $this->compileSelectSql($table, $criteria, $columns, $orderBy, $direction, $limit, $offset);

        yield from $this->stream($sql, $params);
    }

    /**
     * Fetches a single associative row matching `$criteria` (`LIMIT 1`), or `null` when not found.
     *
     * @param array<string, mixed> $criteria
     * @param list<string> $columns
     * @return array<string, mixed>|null
     */
    public function fetchRow(
        string $table,
        array $criteria = [],
        array $columns = ['*'],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
    ): ?array {
        [$sql, $params] = $this->compileSelectSql($table, $criteria, $columns, $orderBy, $direction, 1, 0);
        $dbal = $this->activeDbal();
        $result = $dbal->executeQuery($sql, $params, $this->inferDbalParamTypes($params));

        try {
            $row = $result->fetchAssociative();
        } finally {
            $result->free();
        }

        return $row === false ? null : $row;
    }

    /**
     * Fetches multiple associative rows matching `$criteria` with PHP 8.6 `\SortDirection` ordering and clamped limits.
     *
     * @param array<string, mixed> $criteria
     * @param list<string> $columns
     * @return list<array<string, mixed>>
     */
    public function fetchRows(
        string $table,
        array $criteria = [],
        array $columns = ['*'],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
        int $limit = 1000,
        int $offset = 0,
    ): array {
        $safeLimit = $limit > 0 ? clamp($limit, 1, 50_000) : 0;
        $safeOffset = clamp($offset, 0, \PHP_INT_MAX);
        [$sql, $params] = $this->compileSelectSql($table, $criteria, $columns, $orderBy, $direction, $safeLimit, $safeOffset);

        return $this->rawQuery($sql, $params);
    }

    /**
     * Fetches a single column value (`LIMIT 1`) or `null` when no row matches.
     *
     * @param array<string, mixed> $criteria
     */
    public function fetchValue(
        string $table,
        string $column,
        array $criteria = [],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
    ): mixed {
        $safeCol = $this->assertSafeIdentifier($column);
        $row = $this->fetchRow($table, $criteria, [$safeCol], $orderBy, $direction);
        if ($row === null) {
            return null;
        }

        return $row[$safeCol] ?? \array_first($row);
    }

    /**
     * Fetches a packed list of values for `$column` (or an associative `$keyColumn => $column` map when `$keyColumn` is set).
     *
     * @param array<string, mixed> $criteria
     * @return array<int|string, mixed>
     */
    public function pluck(
        string $table,
        string $column,
        array $criteria = [],
        ?string $keyColumn = null,
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
        int $limit = 5000,
    ): array {
        $valCol = $this->assertSafeIdentifier($column);
        $cols = $keyColumn !== null && $keyColumn !== ''
            ? [$this->assertSafeIdentifier($keyColumn), $valCol]
            : [$valCol];

        $rows = $this->fetchRows($table, $criteria, $cols, $orderBy, $direction, clamp($limit, 1, 50_000));
        if ($keyColumn === null || $keyColumn === '') {
            $list = [];
            foreach ($rows as $row) {
                $list[] = $row[$valCol] ?? null;
            }
            return $list;
        }

        $kCol = $this->assertSafeIdentifier($keyColumn);
        $map = [];
        foreach ($rows as $row) {
            $key = (string) ($row[$kCol] ?? '');
            $map[$key] = $row[$valCol] ?? null;
        }

        return $map;
    }

    /**
     * Ultra-fast `SELECT 1 ... LIMIT 1` existence check without scanning or counting full tables.
     *
     * @param array<string, mixed> $criteria
     */
    public function exists(string $table, array $criteria = []): bool
    {
        [$whereSql, $params] = $this->compileWhereClause($criteria);
        $sql = sprintf('SELECT 1 FROM %s%s LIMIT 1', $this->quotedTable($table), $whereSql);
        $dbal = $this->activeDbal();
        $result = $dbal->executeQuery($sql, $params, $this->inferDbalParamTypes($params));

        try {
            $one = $result->fetchOne();
        } finally {
            $result->free();
        }

        return $one !== false;
    }

    /**
     * Counts rows matching `$criteria` using parameterized `SELECT COUNT(*)`.
     *
     * @param array<string, mixed> $criteria
     */
    public function countRows(string $table, array $criteria = []): int
    {
        [$whereSql, $params] = $this->compileWhereClause($criteria);
        $sql = sprintf('SELECT COUNT(*) FROM %s%s', $this->quotedTable($table), $whereSql);
        $dbal = $this->activeDbal();
        $result = $dbal->executeQuery($sql, $params, $this->inferDbalParamTypes($params));

        try {
            $countVal = $result->fetchOne();
        } finally {
            $result->free();
        }

        return $countVal === false ? 0 : (int) $countVal;
    }

    /**
     * Inserts a single associative row into a prefixed table and returns the last insert ID (`int` when numeric, `string` otherwise).
     *
     * @param array<string, mixed> $data
     */
    public function insertRow(string $table, array $data): int|string
    {
        if ($data === []) {
            throw new InvalidArgumentException('insertRow() requires a non-empty column => value map.');
        }

        $quotedColumns = [];
        $placeholders = [];
        $params = [];

        foreach ($data as $column => $value) {
            $safeCol = $this->assertSafeIdentifier((string) $column);
            $quotedColumns[] = $this->quoteIdentifier($safeCol);
            $placeholders[] = '?';
            $params[] = $this->normalizeScalarParam($value);
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quotedTable($table),
            implode(', ', $quotedColumns),
            implode(', ', $placeholders),
        );

        $dbal = $this->activeDbal();
        $dbal->executeStatement($sql, $params, $this->inferDbalParamTypes($params));

        try {
            $lastId = (string) $dbal->lastInsertId();
            return $lastId !== '' && ctype_digit($lastId) ? (int) $lastId : $lastId;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * High-throughput multi-row batch `INSERT` executing one prepared statement per chunk inside a transaction.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function insertBatch(string $table, array $rows, int $chunkSize = 500): int
    {
        if ($rows === []) {
            return 0;
        }

        $firstRow = \array_first($rows);
        if (!is_array($firstRow) || $firstRow === []) {
            throw new InvalidArgumentException('insertBatch() expects a non-empty list of associative row arrays.');
        }

        $columns = [];
        $quotedColumns = [];
        foreach (array_keys($firstRow) as $col) {
            $safeCol = $this->assertSafeIdentifier((string) $col);
            $columns[] = $safeCol;
            $quotedColumns[] = $this->quoteIdentifier($safeCol);
        }

        $colCount = count($columns);
        // Keep parameter count safely below SQLite's 32766 / MySQL's 65535 prepared placeholder ceiling
        $maxSafeChunk = \max(1, \intdiv(16_000, $colCount));
        $effectiveChunk = clamp($chunkSize, 1, $maxSafeChunk);
        $quotedTable = $this->quotedTable($table);
        $columnSql = implode(', ', $quotedColumns);
        $singleTuplePlaceholder = '(' . implode(', ', \array_fill(0, $colCount, '?')) . ')';

        $dbal = $this->activeDbal();
        $chunks = array_chunk($rows, $effectiveChunk);

        return (int) $dbal->transactional(function () use ($dbal, $chunks, $columns, $quotedTable, $columnSql, $singleTuplePlaceholder): int {
            $inserted = 0;

            foreach ($chunks as $chunk) {
                $tuplePlaceholders = [];
                $params = [];

                foreach ($chunk as $row) {
                    $tuplePlaceholders[] = $singleTuplePlaceholder;
                    foreach ($columns as $col) {
                        $params[] = $this->normalizeScalarParam($row[$col] ?? null);
                    }
                }

                $sql = sprintf(
                    'INSERT INTO %s (%s) VALUES %s',
                    $quotedTable,
                    $columnSql,
                    implode(', ', $tuplePlaceholders),
                );

                $inserted += (int) $dbal->executeStatement($sql, $params, $this->inferDbalParamTypes($params));
            }

            return $inserted;
        });
    }

    /**
     * Parameterized `UPDATE` on a prefixed table. Rejects empty `$criteria` to prevent accidental full-table updates.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $criteria
     */
    public function updateRows(string $table, array $data, array $criteria): int
    {
        if ($data === []) {
            throw new InvalidArgumentException('updateRows() requires at least one column to update.');
        }
        if ($criteria === []) {
            throw new InvalidArgumentException('updateRows() requires non-empty criteria to prevent accidental full-table updates.');
        }

        $sets = [];
        $params = [];
        foreach ($data as $column => $value) {
            $safeCol = $this->assertSafeIdentifier((string) $column);
            $sets[] = $this->quoteIdentifier($safeCol) . ' = ?';
            $params[] = $this->normalizeScalarParam($value);
        }

        [$whereSql, $whereParams] = $this->compileWhereClause($criteria);
        $allParams = [...$params, ...$whereParams];

        $sql = sprintf(
            'UPDATE %s SET %s%s',
            $this->quotedTable($table),
            implode(', ', $sets),
            $whereSql,
        );

        return (int) $this->activeDbal()->executeStatement($sql, $allParams, $this->inferDbalParamTypes($allParams));
    }

    /**
     * Parameterized `DELETE` on a prefixed table. Rejects empty `$criteria` to prevent accidental full-table wipes.
     *
     * @param array<string, mixed> $criteria
     */
    public function deleteRows(string $table, array $criteria): int
    {
        if ($criteria === []) {
            throw new InvalidArgumentException('deleteRows() requires non-empty criteria to prevent accidental full-table deletion.');
        }

        [$whereSql, $params] = $this->compileWhereClause($criteria);
        $sql = sprintf('DELETE FROM %s%s', $this->quotedTable($table), $whereSql);

        return (int) $this->activeDbal()->executeStatement($sql, $params, $this->inferDbalParamTypes($params));
    }

    /**
     * Cross-driver atomic UPSERT supporting MySQL/MariaDB (`ON DUPLICATE KEY UPDATE`) and SQLite/PostgreSQL (`ON CONFLICT`).
     *
     * @param array<string, mixed> $data
     * @param list<string> $uniqueColumns
     * @param list<string>|null $updateColumns Defaults to all columns in `$data` except `$uniqueColumns`
     */
    public function upsertRow(
        string $table,
        array $data,
        array $uniqueColumns,
        ?array $updateColumns = null,
    ): int {
        if ($data === [] || $uniqueColumns === []) {
            throw new InvalidArgumentException('upsertRow() requires non-empty $data and $uniqueColumns.');
        }

        $safeColumns = [];
        $quotedColumns = [];
        $placeholders = [];
        $params = [];

        foreach ($data as $col => $val) {
            $safeCol = $this->assertSafeIdentifier((string) $col);
            $safeColumns[] = $safeCol;
            $quotedColumns[] = $this->quoteIdentifier($safeCol);
            $placeholders[] = '?';
            $params[] = $this->normalizeScalarParam($val);
        }

        $safeUnique = [];
        $quotedUnique = [];
        foreach ($uniqueColumns as $uCol) {
            $safeU = $this->assertSafeIdentifier($uCol);
            $safeUnique[] = $safeU;
            $quotedUnique[] = $this->quoteIdentifier($safeU);
        }

        $columnsToUpdate = $updateColumns !== null
            ? array_map($this->assertSafeIdentifier(...), $updateColumns)
            : array_values(array_diff($safeColumns, $safeUnique));

        $driver = $this->driverName();
        $quotedTable = $this->quotedTable($table);
        $insertHead = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $quotedTable,
            implode(', ', $quotedColumns),
            implode(', ', $placeholders),
        );

        if ($driver === 'mysql') {
            if ($columnsToUpdate === []) {
                $firstUnique = $this->quoteIdentifier($safeUnique[0]);
                $sql = sprintf('%s ON DUPLICATE KEY UPDATE %s = %s', $insertHead, $firstUnique, $firstUnique);
            } else {
                $updates = [];
                foreach ($columnsToUpdate as $uCol) {
                    $q = $this->quoteIdentifier($uCol);
                    $updates[] = "{$q} = VALUES({$q})";
                }
                $sql = sprintf('%s ON DUPLICATE KEY UPDATE %s', $insertHead, implode(', ', $updates));
            }
        } else {
            $conflictTarget = implode(', ', $quotedUnique);
            if ($columnsToUpdate === []) {
                $sql = sprintf('%s ON CONFLICT (%s) DO NOTHING', $insertHead, $conflictTarget);
            } else {
                $updates = [];
                foreach ($columnsToUpdate as $uCol) {
                    $q = $this->quoteIdentifier($uCol);
                    $updates[] = "{$q} = EXCLUDED.{$q}";
                }
                $sql = sprintf('%s ON CONFLICT (%s) DO UPDATE SET %s', $insertHead, $conflictTarget, implode(', ', $updates));
            }
        }

        return (int) $this->activeDbal()->executeStatement($sql, $params, $this->inferDbalParamTypes($params));
    }

    /**
     * Atomically increments (or decrements when `$step < 0`) a numeric column in SQL without read-modify-write race conditions.
     *
     * @param array<string, mixed> $criteria
     */
    public function incrementColumn(string $table, string $column, array $criteria, int|float $step = 1): int
    {
        if ($criteria === []) {
            throw new InvalidArgumentException('incrementColumn() requires non-empty criteria.');
        }

        $qCol = $this->quoteIdentifier($this->assertSafeIdentifier($column));
        [$whereSql, $whereParams] = $this->compileWhereClause($criteria);
        $params = [$step, ...$whereParams];

        $sql = sprintf(
            'UPDATE %s SET %s = %s + ?%s',
            $this->quotedTable($table),
            $qCol,
            $qCol,
            $whereSql,
        );

        return (int) $this->activeDbal()->executeStatement($sql, $params, $this->inferDbalParamTypes($params));
    }

    /**
     * Atomically decrements a numeric column in SQL.
     *
     * @param array<string, mixed> $criteria
     */
    public function decrementColumn(string $table, string $column, array $criteria, int|float $step = 1): int
    {
        return $this->incrementColumn($table, $column, $criteria, -$step);
    }

    /**
     * Converts camelCase property names to snake_case column names.
     *
     * @param array<int|string, string> $propertyName
     * @return array<int|string, string>
     */
    public function propertyToColumnName(array $propertyName): array
    {
        foreach ($propertyName as $key => $value) {
            $converted = preg_replace(
                '/(?<=[a-z])([A-Z])|(?<=[0-9])([A-Z])/',
                '_$1',
                (string) $value,
            );
            $propertyName[$key] = strtolower($converted ?? (string) $value);
        }

        return $propertyName;
    }

    /**
     * Converts snake_case column keys in a row to camelCase property keys.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function columnNameToProperty(array $input): array
    {
        $mapped = [];

        foreach ($input as $key => $value) {
            $camelKey = $key
                |> str_replace('_', ' ', ?)
                |> ucwords(...)
                |> str_replace(' ', '', ?)
                |> lcfirst(...);

            $mapped[$camelKey] = $value;
        }

        return $mapped;
    }

    /**
     * @param array<int|string, string> $input
     * @return array<string, string>
     */
    public function resolveKeys(array $input): array
    {
        $identifiers = [];

        foreach ($input as $key => $value) {
            $resolvedKey = is_int($key) ? (string) $value : $key;
            $identifiers[$resolvedKey] = (string) $value;
        }

        return $identifiers;
    }

    /**
     * @param array<int|string, string> $attributes
     * @return array<string, string>
     */
    public function attributesToBindsProperty(array $attributes, string $comparison = ''): array
    {
        $binds = [];
        foreach ($attributes as $key => $attribute) {
            $binds[(string) $attribute] = "{$comparison}:{$key}";
        }

        return $binds;
    }

    /**
     * @param array<int|string, string> $attributes
     * @return array<int|string, string>
     */
    public function attributesToBindsComparisonsProperty(array $attributes): array
    {
        $comparisons = [];
        foreach ($this->attributesToBindsProperty($attributes, ' = ') as $key => $value) {
            $comparisons[$key] = $key . $value;
        }

        return $comparisons;
    }

    /**
     * @param array<int|string, string> $attributes
     * @return array<int|string, string>
     */
    public function attributesToBindsOtherwisesProperty(array $attributes): array
    {
        return $this->attributesToBindsComparisonsProperty($attributes);
    }

    /**
     * @param array<int|string, string> $attributes
     */
    public function attributesToAutoBindsComparisonsProperty(QueryBuilder $qb, array $attributes): QueryBuilder
    {
        $isFirst = true;
        foreach ($this->attributesToBindsComparisonsProperty($attributes) as $condition) {
            if ($isFirst) {
                $qb->where($condition);
                $isFirst = false;
                continue;
            }

            $qb->andWhere($condition);
        }

        return $qb;
    }

    /**
     * @param array<int|string, string> $attributes
     */
    public function attributesToAutoBindsOtherwisesProperty(QueryBuilder $qb, array $attributes): QueryBuilder
    {
        foreach ($this->attributesToBindsOtherwisesProperty($attributes) as $condition) {
            $qb->orWhere($condition);
        }

        return $qb;
    }

    /**
     * @param array<string, mixed> $bindProperty
     * @param array<int|string, mixed> $values
     * @return array<string, mixed>
     */
    public function bindValuesToProperty(array $bindProperty, array $values): array
    {
        $keys = array_keys($bindProperty);
        $vals = array_values($values);

        return array_combine($keys, $vals);
    }

    /**
     * @param array<int|string, string> $attributes
     * @return list<string>
     */
    public function normalizeAttributes(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $key => $val) {
            $result[] = is_int($key) ? $val : $key;
        }

        return $result;
    }

    /**
     * @param array<string, string> $attributes
     * @param array<string, string|array<int, string>> $attributesTypes
     * @return array<string, string>
     */
    public function mapColumnFromTypes(array $attributes, array $attributesTypes): array
    {
        foreach ($attributesTypes as $key => $spec) {
            $typeStr = is_array($spec) ? (string) ($spec[0] ?? '') : (string) $spec;
            if (!str_starts_with($typeStr, 'sql_') || empty($attributes[$key])) {
                continue;
            }

            $sqlFunc = substr($typeStr, 4) |> strtoupper(...);
            if (preg_match('/^[A-Z0-9_]+$/', $sqlFunc) !== 1) {
                continue;
            }

            $column = $attributes[$key];
            $attributes[$key] = "{$sqlFunc}({$column}) as {$column}";
        }

        return $attributes;
    }

    /**
     * Extracts either the primary read type (`$getEnd = false`) or write type (`$getEnd = true`)
     * using a stateless closure optimized by PHP 8.6.
     *
     * @param array<int|string, mixed> $attributesTypes
     * @return array<int|string, mixed>
     */
    public static function prioritizeTheMoppingArrayOfTypes(array $attributesTypes, bool $getEnd = false): array
    {
        if (!$getEnd) {
            return array_map(
                static fn(mixed $types): mixed => is_array($types) ? ($types[0] ?? null) : $types,
                $attributesTypes,
            );
        }

        return array_map(
            static fn(mixed $types): mixed => is_array($types)
                ? (count($types) > 1 ? $types[1] : ($types[0] ?? null))
                : $types,
            $attributesTypes,
        );
    }

    /**
     * Filters out attributes and type definitions marked with `ignore` or `null`.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $attributesTypes
     * @return array<string, mixed>
     */
    public static function filterIgnoredTypes(array $attributes, array $attributesTypes): array
    {
        $validTypes = array_filter(
            $attributesTypes,
            static fn(mixed $type): bool => $type !== null && (!is_string($type) || stripos($type, 'ignore') === false),
        );

        $filteredAttributes = array_filter(
            $attributes,
            static fn(string|int $key): bool => !array_key_exists($key, $attributesTypes)
                || (
                    $attributesTypes[$key] !== null
                    && (!is_string($attributesTypes[$key]) || stripos($attributesTypes[$key], 'ignore') === false)
                ),
            \ARRAY_FILTER_USE_KEY,
        );

        return array_merge($validTypes, $filteredAttributes);
    }

    private function activeDbal(): Connection
    {
        return $this->smartConnection ?? $this;
    }

    private function assertSafeIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);
        if ($trimmed === '' || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Unsafe or invalid SQL identifier: '{$identifier}'.");
        }

        return $trimmed;
    }

    /**
     * @param list<string> $columns
     * @param array<string, mixed> $criteria
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileSelectSql(
        string $table,
        array $criteria,
        array $columns,
        ?string $orderBy,
        SortDirection $direction,
        int $limit,
        int $offset,
    ): array {
        $selectParts = [];
        foreach ($columns as $col) {
            $trimmed = trim((string) $col);
            $selectParts[] = $trimmed === '*'
                ? '*'
                : $this->quoteIdentifier($this->assertSafeIdentifier($trimmed));
        }

        if ($selectParts === []) {
            $selectParts = ['*'];
        }

        [$whereSql, $params] = $this->compileWhereClause($criteria);
        $sql = sprintf('SELECT %s FROM %s%s', implode(', ', $selectParts), $this->quotedTable($table), $whereSql);

        if ($orderBy !== null && trim($orderBy) !== '') {
            $dirSql = $direction === SortDirection::Descending ? 'DESC' : 'ASC';
            $sql .= sprintf(' ORDER BY %s %s', $this->quoteIdentifier($this->assertSafeIdentifier($orderBy)), $dirSql);
        }

        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
            if ($offset > 0) {
                $sql .= ' OFFSET ' . $offset;
            }
        }

        return [$sql, $params];
    }

    /**
     * Compiles an associative `$criteria` map into positional SQL `WHERE ...` conditions + bound parameter list.
     * Supports `null` (`IS NULL`), non-empty list arrays (`IN (?, ...)`), empty list (`1 = 0`), and scalar equality.
     *
     * @param array<string, mixed> $criteria
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileWhereClause(array $criteria): array
    {
        if ($criteria === []) {
            return ['', []];
        }

        $clauses = [];
        $params = [];

        foreach ($criteria as $column => $value) {
            $quotedCol = $this->quoteIdentifier($this->assertSafeIdentifier((string) $column));

            if ($value === null) {
                $clauses[] = "{$quotedCol} IS NULL";
                continue;
            }

            if (is_array($value)) {
                if ($value === [] || !array_is_list($value)) {
                    if ($value === []) {
                        $clauses[] = '1 = 0';
                        continue;
                    }
                    $value = array_values($value);
                }

                $inPlaceholders = [];
                foreach ($value as $item) {
                    $inPlaceholders[] = '?';
                    $params[] = $this->normalizeScalarParam($item);
                }
                $clauses[] = sprintf('%s IN (%s)', $quotedCol, implode(', ', $inPlaceholders));
                continue;
            }

            $clauses[] = "{$quotedCol} = ?";
            $params[] = $this->normalizeScalarParam($value);
        }

        return [' WHERE ' . implode(' AND ', $clauses), $params];
    }

    private function normalizeScalarParam(mixed $value): mixed
    {
        if ($value === null || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value) || $value instanceof \JsonSerializable) {
            return \json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new InvalidArgumentException('Unsupported SQL parameter value type: ' . \get_debug_type($value));
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int|string, ParameterType>
     */
    private function inferDbalParamTypes(array $params): array
    {
        $types = [];
        foreach ($params as $key => $val) {
            if ($val === null) {
                $types[$key] = ParameterType::NULL;
            } elseif (is_int($val)) {
                $types[$key] = ParameterType::INTEGER;
            } elseif (is_bool($val)) {
                $types[$key] = ParameterType::BOOLEAN;
            } else {
                $types[$key] = ParameterType::STRING;
            }
        }

        return $types;
    }
}
