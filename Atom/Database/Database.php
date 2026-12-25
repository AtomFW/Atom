<?php

declare(strict_types=1);

namespace Atom\DataBase;

use Atom\DataBase\Schema\SchemaTypes;
use Atom\DateTime\DateTime;
use Atom\Filter\TypeCaster;
use Atom\Types\Point;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver as Drivers;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\PDO\Connection as PDOConnection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySQLDriver;
use Doctrine\DBAL\Driver\PDO\OCI\Driver as OCIDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PGSQLDriver;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver as SQLiteDriver;
use Doctrine\DBAL\Driver\PDO\SQLSrv\Driver as SQLSrvDriver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Type;
use Generator;
use InvalidArgumentException;
use PDO;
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
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function lcfirst;
use function preg_match;
use function preg_replace;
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

    /** Handle opened outside Doctrine, which has no data to open it again. */
    private ?PDO $externalPdo = null;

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
        SchemaTypes::register();

        $dbDsn = (string) ($dbConfig['dsn'] ?? '');
        $username = (string) ($dbConfig['user'] ?? '');
        $password = (string) ($dbConfig['password'] ?? '');
        $options = isset($dbConfig['options']) && is_array($dbConfig['options']) ? $dbConfig['options'] : [];

        self::createSqliteDirectory($dbDsn);
        $this->pdo = new PDO($dbDsn, $username, $password, $options);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        parent::__construct(['pdo' => $this->pdo], self::driverFor($this->pdo), $config);
        $this->externalPdo = $this->pdo;
        $this->connect();
        $this->smartConnection = $this;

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

    /**
     * Returns a view of the same connection that adds another prefix to table names.
     */
    public function withPrefix(string $prefix): Database
    {
        $sanitized = self::sanitizePrefix($prefix);
        if ($sanitized === $this->tablePrefix) {
            return $this;
        }

        return self::fromExistingPdo($this->getPdo())->setTablePrefix($sanitized);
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
        $qb->from($this->builderTable($table, $prefixOverride), $alias ?? 't');

        return $qb;
    }

    public function insertInto(string $table, ?string $prefixOverride = null): QueryBuilder
    {
        $qb = $this->qb();
        $qb->insert($this->builderTable($table, $prefixOverride));

        return $qb;
    }

    public function updateTable(string $table, ?string $prefixOverride = null): QueryBuilder
    {
        $qb = $this->qb();
        $qb->update($this->builderTable($table, $prefixOverride));

        return $qb;
    }

    public function deleteFrom(string $table, ?string $prefixOverride = null): QueryBuilder
    {
        $qb = $this->qb();
        $qb->delete($this->builderTable($table, $prefixOverride));

        return $qb;
    }

    /**
     * Quotes a plain table name, so databases that change the letter case of unquoted names find the table.
     */
    private function builderTable(string $table, ?string $prefixOverride): string
    {
        $resolved = $this->table($table, $prefixOverride);

        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $resolved) === 1 ? $this->quoteIdentifier($resolved) : $resolved;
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
        SchemaTypes::register();
        $instance = new static(['pdo' => $pdo], self::driverFor($pdo), new Configuration());
        $instance->pdo = $pdo;
        $instance->externalPdo = $pdo;
        $instance->smartConnection = $instance;
        $instance->connect();

        return $instance;
    }

    /**
     * SQLite creates its file, but not the directory of the file.
     */
    private static function createSqliteDirectory(string $dsn): void
    {
        if (preg_match('/^sqlite:(?!:memory:|file:)(.+)$/', $dsn, $match) !== 1) {
            return;
        }

        $directory = \dirname($match[1]);
        if (!\is_dir($directory) && !\mkdir($directory, 0o750, true) && !\is_dir($directory)) {
            throw new RuntimeException('Cannot create the directory of the SQLite database.');
        }
    }

    private static function driverFor(PDO $pdo): Drivers
    {
        return match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => new MySQLDriver(),
            'sqlite' => new SQLiteDriver(),
            'pgsql' => new PGSQLDriver(),
            'sqlsrv' => new SQLSrvDriver(),
            'oci' => new OCIDriver(),
            default => throw new RuntimeException('Unsupported PDO database driver.', 1),
        };
    }

    #[\Override]
    protected function connect(): DriverConnection
    {
        if ($this->_conn === null && $this->externalPdo !== null) {
            $this->_conn = new PDOConnection($this->externalPdo);
        }

        return parent::connect();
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
        return $this->queryRows($this->interpolatePrefix($sql), $params, $this->inferDbalParamTypes($params));
    }

    /**
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType> $types
     * @return list<array<string, mixed>>
     */
    private function queryRows(string $sql, array $params, array $types): array
    {
        $result = $this->activeDbal()->executeQuery($sql, $params, $types);
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = $result->fetchAllAssociative();
        } finally {
            $result->free();
        }

        return $this->returnsStreams() ? array_map(self::readStreams(...), $rows) : $rows;
    }

    /**
     * PostgreSQL and Oracle hand over binary columns as streams.
     */
    private function returnsStreams(): bool
    {
        return in_array($this->driverName(), ['pgsql', 'oci'], true);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function readStreams(array $row): array
    {
        return array_map(
            static fn(mixed $value): mixed => \is_resource($value) ? (string) \stream_get_contents($value) : $value,
            $row,
        );
    }

    /**
     * Runs a SELECT made with the query builder. Binary columns come back as strings on every database.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchBuilt(QueryBuilder $query): array
    {
        $result = $query->executeQuery();
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = $result->fetchAllAssociative();
        } finally {
            $result->free();
        }

        return $this->returnsStreams() ? array_map(self::readStreams(...), $rows) : $rows;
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
        yield from $this->streamRows($this->interpolatePrefix($sql), $params, $this->inferDbalParamTypes($params));
    }

    /**
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType> $types
     * @return Generator<int, array<string, mixed>>
     */
    private function streamRows(string $sql, array $params, array $types): Generator
    {
        $returnsStreams = $this->returnsStreams();
        $result = $this->activeDbal()->executeQuery($sql, $params, $types);

        try {
            $index = 0;
            while (($row = $result->fetchAssociative()) !== false) {
                yield $index => $returnsStreams ? self::readStreams($row) : $row;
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
        yield from $this->streamRows(
            ...$this->compileSelectSql($table, $criteria, $columns, $orderBy, $direction, $limit, $offset),
        );
    }

    /**
     * Fetches a single associative row matching `$criteria` (`LIMIT 1`), or `null` when not found.
     *
     * @param array<string, mixed> $criteria
     * @param list<string> $columns
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     * @return array<string, mixed>|null
     */
    public function fetchRow(
        string $table,
        array $criteria = [],
        array $columns = ['*'],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
        array $types = [],
    ): ?array {
        $rows = $this->queryRows(
            ...$this->compileSelectSql($table, $criteria, $columns, $orderBy, $direction, 1, 0, $types),
        );

        return $rows[0] ?? null;
    }

    /**
     * Fetches multiple associative rows matching `$criteria` with PHP 8.6 `\SortDirection` ordering and clamped limits.
     *
     * @param array<string, mixed> $criteria
     * @param list<string> $columns
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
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
        array $types = [],
    ): array {
        $safeLimit = $limit > 0 ? clamp($limit, 1, 50_000) : 0;
        $safeOffset = clamp($offset, 0, \PHP_INT_MAX);

        return $this->queryRows(
            ...$this->compileSelectSql($table, $criteria, $columns, $orderBy, $direction, $safeLimit, $safeOffset, $types),
        );
    }

    /**
     * Fetches a single column value (`LIMIT 1`) or `null` when no row matches.
     *
     * @param array<string, mixed> $criteria
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function fetchValue(
        string $table,
        string $column,
        array $criteria = [],
        ?string $orderBy = null,
        SortDirection $direction = SortDirection::Ascending,
        array $types = [],
    ): mixed {
        $safeCol = $this->assertSafeIdentifier($column);
        $row = $this->fetchRow($table, $criteria, [$safeCol], $orderBy, $direction, $types);
        if ($row === null) {
            return null;
        }

        return $row[$safeCol] ?? \array_first($row);
    }

    /**
     * Fetches a packed list of values for `$column` (or an associative `$keyColumn => $column` map when `$keyColumn` is set).
     * The limit works as in `fetchRows()`: `0` returns every row.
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

        $rows = $this->fetchRows($table, $criteria, $cols, $orderBy, $direction, $limit);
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
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function exists(string $table, array $criteria = [], array $types = []): bool
    {
        [$whereSql, $params, $paramTypes] = $this->compileWhereClause($criteria, $types);
        $sql = $this->getDatabasePlatform()->modifyLimitQuery(
            sprintf('SELECT 1 FROM %s%s', $this->quotedTable($table), $whereSql),
            1,
        );
        $result = $this->activeDbal()->executeQuery($sql, $params, $paramTypes);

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
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function countRows(string $table, array $criteria = [], array $types = []): int
    {
        [$whereSql, $params, $paramTypes] = $this->compileWhereClause($criteria, $types);
        $sql = sprintf('SELECT COUNT(*) FROM %s%s', $this->quotedTable($table), $whereSql);
        $result = $this->activeDbal()->executeQuery($sql, $params, $paramTypes);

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
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function insertRow(string $table, array $data, array $types = []): int|string
    {
        if ($data === []) {
            throw new InvalidArgumentException('insertRow() requires a non-empty column => value map.');
        }

        $quotedColumns = [];
        $placeholders = [];
        $params = [];
        $paramTypes = [];

        foreach ($data as $column => $value) {
            $safeCol = $this->assertSafeIdentifier((string) $column);
            $quotedColumns[] = $this->quoteIdentifier($safeCol);
            [$placeholders[], $params[], $paramTypes[]] = $this->bindValue($value, $types[$safeCol] ?? null);
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quotedTable($table),
            implode(', ', $quotedColumns),
            implode(', ', $placeholders),
        );

        $this->activeDbal()->executeStatement($sql, $params, $paramTypes);

        return $this->lastInsertedId();
    }

    /**
     * Number given to the last added row, or `0` when the table does not number its rows.
     */
    private function lastInsertedId(): int|string
    {
        $dbal = $this->activeDbal();
        // PostgreSQL cancels the whole transaction when no row was numbered yet; a savepoint keeps it alive.
        $needsSavepoint = $this->driverName() === 'pgsql' && $this->getPdo()->inTransaction();
        if ($needsSavepoint) {
            $dbal->createSavepoint('atom_last_id');
        }

        try {
            $lastId = (string) $dbal->lastInsertId();
        } catch (\Throwable) {
            if ($needsSavepoint) {
                $dbal->rollbackSavepoint('atom_last_id');
            }

            return 0;
        }

        if ($needsSavepoint) {
            $dbal->releaseSavepoint('atom_last_id');
        }

        return $lastId !== '' && ctype_digit($lastId) ? (int) $lastId : $lastId;
    }

    /**
     * High-throughput multi-row batch `INSERT` executing one prepared statement per chunk inside a transaction.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function insertBatch(string $table, array $rows, int $chunkSize = 500, array $types = []): int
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
        // Keep parameter count safely below the ceiling of prepared placeholders:
        // SQL Server 2100, SQLite 32766, MySQL and PostgreSQL 65535
        $driver = $this->driverName();
        $maxSafeChunk = \max(1, \intdiv($driver === 'sqlsrv' ? 2_000 : 16_000, $colCount));
        if ($driver === 'oci') {
            // Oracle does not accept many rows in one VALUES list
            $maxSafeChunk = 1;
        }
        $effectiveChunk = clamp($chunkSize, 1, $maxSafeChunk);
        $quotedTable = $this->quotedTable($table);
        $columnSql = implode(', ', $quotedColumns);

        $dbal = $this->activeDbal();
        $chunks = array_chunk($rows, $effectiveChunk);

        return (int) $dbal->transactional(function () use ($dbal, $chunks, $columns, $quotedTable, $columnSql, $types): int {
            $inserted = 0;

            foreach ($chunks as $chunk) {
                $tuplePlaceholders = [];
                $params = [];
                $paramTypes = [];

                foreach ($chunk as $row) {
                    $placeholders = [];
                    foreach ($columns as $col) {
                        [$placeholders[], $params[], $paramTypes[]] = $this->bindValue($row[$col] ?? null, $types[$col] ?? null);
                    }
                    $tuplePlaceholders[] = '(' . implode(', ', $placeholders) . ')';
                }

                $sql = sprintf(
                    'INSERT INTO %s (%s) VALUES %s',
                    $quotedTable,
                    $columnSql,
                    implode(', ', $tuplePlaceholders),
                );

                $inserted += (int) $dbal->executeStatement($sql, $params, $paramTypes);
            }

            return $inserted;
        });
    }

    /**
     * Parameterized `UPDATE` on a prefixed table. Rejects empty `$criteria` to prevent accidental full-table updates.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $criteria
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function updateRows(string $table, array $data, array $criteria, array $types = []): int
    {
        if ($data === []) {
            throw new InvalidArgumentException('updateRows() requires at least one column to update.');
        }
        if ($criteria === []) {
            throw new InvalidArgumentException('updateRows() requires non-empty criteria to prevent accidental full-table updates.');
        }

        $sets = [];
        $params = [];
        $paramTypes = [];
        foreach ($data as $column => $value) {
            $safeCol = $this->assertSafeIdentifier((string) $column);
            [$placeholder, $params[], $paramTypes[]] = $this->bindValue($value, $types[$safeCol] ?? null);
            $sets[] = $this->quoteIdentifier($safeCol) . ' = ' . $placeholder;
        }

        [$whereSql, $whereParams, $whereTypes] = $this->compileWhereClause($criteria, $types);

        $sql = sprintf(
            'UPDATE %s SET %s%s',
            $this->quotedTable($table),
            implode(', ', $sets),
            $whereSql,
        );

        return (int) $this->activeDbal()->executeStatement(
            $sql,
            [...$params, ...$whereParams],
            [...$paramTypes, ...$whereTypes],
        );
    }

    /**
     * Parameterized `DELETE` on a prefixed table. Rejects empty `$criteria` to prevent accidental full-table wipes.
     *
     * @param array<string, mixed> $criteria
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function deleteRows(string $table, array $criteria, array $types = []): int
    {
        if ($criteria === []) {
            throw new InvalidArgumentException('deleteRows() requires non-empty criteria to prevent accidental full-table deletion.');
        }

        [$whereSql, $params, $paramTypes] = $this->compileWhereClause($criteria, $types);
        $sql = sprintf('DELETE FROM %s%s', $this->quotedTable($table), $whereSql);

        return (int) $this->activeDbal()->executeStatement($sql, $params, $paramTypes);
    }

    /**
     * Adds a row, or updates it when `$uniqueColumns` already have these values.
     *
     * One atomic statement on MySQL/MariaDB (`ON DUPLICATE KEY UPDATE`) and SQLite/PostgreSQL (`ON CONFLICT`);
     * other databases update first and then insert.
     *
     * @param array<string, mixed> $data
     * @param list<string> $uniqueColumns
     * @param list<string>|null $updateColumns Defaults to all columns in `$data` except `$uniqueColumns`
     * @param array<string, string|Type> $types Doctrine types of columns that need one (for example `binary`)
     */
    public function upsertRow(
        string $table,
        array $data,
        array $uniqueColumns,
        ?array $updateColumns = null,
        array $types = [],
    ): int {
        if ($data === [] || $uniqueColumns === []) {
            throw new InvalidArgumentException('upsertRow() requires non-empty $data and $uniqueColumns.');
        }

        $safeColumns = [];
        $quotedColumns = [];
        $placeholders = [];
        $params = [];
        $paramTypes = [];

        foreach ($data as $col => $val) {
            $safeCol = $this->assertSafeIdentifier((string) $col);
            $safeColumns[] = $safeCol;
            $quotedColumns[] = $this->quoteIdentifier($safeCol);
            [$placeholders[], $params[], $paramTypes[]] = $this->bindValue($val, $types[$safeCol] ?? null);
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
        if (!in_array($driver, ['mysql', 'sqlite', 'pgsql'], true)) {
            return $this->updateOrInsertRow($table, $data, $safeUnique, $columnsToUpdate, $types);
        }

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

        return (int) $this->activeDbal()->executeStatement($sql, $params, $paramTypes);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $uniqueColumns
     * @param list<string> $columnsToUpdate
     * @param array<string, string|Type> $types
     */
    private function updateOrInsertRow(
        string $table,
        array $data,
        array $uniqueColumns,
        array $columnsToUpdate,
        array $types,
    ): int {
        $criteria = \array_intersect_key($data, \array_flip($uniqueColumns));
        $changes = \array_intersect_key($data, \array_flip($columnsToUpdate));
        $update = fn(): int => $changes === [] ? 0 : $this->updateRows($table, $changes, $criteria, $types);

        if ($this->exists($table, $criteria, $types)) {
            return $update();
        }

        try {
            $this->insertRow($table, $data, $types);

            return 1;
        } catch (UniqueConstraintViolationException) {
            // Another process added the row after the check above.
            return $update();
        }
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
        [$whereSql, $whereParams, $whereTypes] = $this->compileWhereClause($criteria);

        $sql = sprintf(
            'UPDATE %s SET %s = %s + ?%s',
            $this->quotedTable($table),
            $qCol,
            $qCol,
            $whereSql,
        );

        return (int) $this->activeDbal()->executeStatement(
            $sql,
            [$step, ...$whereParams],
            [...$this->inferDbalParamTypes([$step]), ...$whereTypes],
        );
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
                '/(?<=[a-z0-9])([A-Z])/',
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
     * An underscore before a digit stays (`force_2fa`), otherwise `propertyToColumnName()` could not find the column again.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function columnNameToProperty(array $input): array
    {
        $mapped = [];

        foreach ($input as $key => $value) {
            $camelKey = $key
                |> preg_replace('/_(?![0-9])/', ' ', ?)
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
     * Turns `sql_*` types into SQL functions around the column. Types known to `TypeCaster` (`sql_bin_to_uuid`)
     * are left out: PHP converts their values, because only MySQL has these functions.
     *
     * @param array<string, string> $attributes
     * @param array<string, string|array<int, string>> $attributesTypes
     * @return array<string, string>
     */
    public function mapColumnFromTypes(array $attributes, array $attributesTypes): array
    {
        foreach ($attributesTypes as $key => $spec) {
            $typeStr = is_array($spec) ? (string) ($spec[0] ?? '') : (string) $spec;
            if (!str_starts_with($typeStr, 'sql_') || empty($attributes[$key]) || TypeCaster::convertsSqlType($typeStr)) {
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
     * @param array<string, string|Type> $types
     * @return array{string, list<mixed>, list<ParameterType>}
     */
    private function compileSelectSql(
        string $table,
        array $criteria,
        array $columns,
        ?string $orderBy,
        SortDirection $direction,
        int $limit,
        int $offset,
        array $types = [],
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

        [$whereSql, $params, $paramTypes] = $this->compileWhereClause($criteria, $types);
        $sql = sprintf('SELECT %s FROM %s%s', implode(', ', $selectParts), $this->quotedTable($table), $whereSql);

        if ($orderBy !== null && trim($orderBy) !== '') {
            $dirSql = $direction === SortDirection::Descending ? 'DESC' : 'ASC';
            $sql .= sprintf(' ORDER BY %s %s', $this->quoteIdentifier($this->assertSafeIdentifier($orderBy)), $dirSql);
        }

        if ($limit > 0) {
            $sql = $this->getDatabasePlatform()->modifyLimitQuery($sql, $limit, \max(0, $offset));
        }

        return [$sql, $params, $paramTypes];
    }

    /**
     * Compiles an associative `$criteria` map into positional SQL `WHERE ...` conditions + bound parameter list.
     * Supports `null` (`IS NULL`), non-empty list arrays (`IN (?, ...)`), empty list (`1 = 0`), and scalar equality.
     *
     * @param array<string, mixed> $criteria
     * @param array<string, string|Type> $types
     * @return array{string, list<mixed>, list<ParameterType>}
     */
    private function compileWhereClause(array $criteria, array $types = []): array
    {
        if ($criteria === []) {
            return ['', [], []];
        }

        $clauses = [];
        $params = [];
        $paramTypes = [];

        foreach ($criteria as $column => $value) {
            $safeCol = $this->assertSafeIdentifier((string) $column);
            $quotedCol = $this->quoteIdentifier($safeCol);
            $type = $types[$safeCol] ?? null;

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
                    [$inPlaceholders[], $params[], $paramTypes[]] = $this->bindValue($item, $type);
                }
                $clauses[] = sprintf('%s IN (%s)', $quotedCol, implode(', ', $inPlaceholders));
                continue;
            }

            [$placeholder, $params[], $paramTypes[]] = $this->bindValue($value, $type);
            $clauses[] = "{$quotedCol} = {$placeholder}";
        }

        return [' WHERE ' . implode(' AND ', $clauses), $params, $paramTypes];
    }

    /**
     * Prepares a value for a query: its placeholder, its database form and its parameter type.
     *
     * @return array{string, mixed, ParameterType}
     */
    private function bindValue(mixed $value, string|Type|null $type): array
    {
        if ($type === null && $value instanceof Point) {
            $type = SchemaTypes::POINT;
            $value = [$value->latitude, $value->longitude];
        }

        if ($type === null) {
            $normalized = $this->normalizeScalarParam($value);

            return ['?', $normalized, $this->inferDbalParamTypes([$normalized])[0]];
        }

        $resolved = $type instanceof Type ? $type : Type::getType($this->typeMap[$type] ?? $type);
        $platform = $this->getDatabasePlatform();
        $converted = $resolved->convertToDatabaseValue($value, $platform);

        return [
            $resolved->convertToDatabaseValueSQL('?', $platform),
            $converted,
            $converted === null ? ParameterType::NULL : $resolved->getBindingType(),
        ];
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
        $textMustBeValid = null;
        foreach ($params as $key => $val) {
            if ($val === null) {
                $types[$key] = ParameterType::NULL;
            } elseif (is_int($val)) {
                $types[$key] = ParameterType::INTEGER;
            } elseif (is_bool($val)) {
                $types[$key] = ParameterType::BOOLEAN;
            } elseif (
                is_string($val)
                && preg_match('//u', $val) !== 1
                && ($textMustBeValid ??= !in_array($this->driverName(), ['mysql', 'sqlite'], true))
            ) {
                // Other databases refuse binary data sent as text
                $types[$key] = ParameterType::BINARY;
            } else {
                $types[$key] = ParameterType::STRING;
            }
        }

        return $types;
    }
}
