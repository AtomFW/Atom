<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\DataBase\Schema\SchemaCompiler;
use Atom\DataBase\Schema\SchemaInspector;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use RuntimeException;

/**
 * Writes a database to an SQL file and reads it back.
 *
 * MySQL, MariaDB and SQLite keep the exact definitions of their tables in the file. Other databases keep only the
 * rows, so the tables have to exist (created by migrations) when the file is read. A file fits only the kind of
 * database it was made from.
 */
final readonly class DatabaseDump
{
    private const string MYSQL_BINARY_TYPES = '/blob|binary|point|geom|linestring|polygon/i';
    private const string OTHER_BINARY_TYPES = '/blob|binary|bytea|image|raw/i';

    private AbstractPlatform $platform;

    private SchemaInspector $inspector;

    public function __construct(
        private Database $database,
        private int $rowsPerInsert = 500,
    ) {
        $this->platform = $database->getDatabasePlatform();
        $this->inspector = new SchemaInspector($database);
    }

    /**
     * @return list<string> names of the written tables
     */
    public function write(string $file): array
    {
        $out = \fopen($file, 'wb');
        if (!\is_resource($out)) {
            throw new RuntimeException("Failed opening SQL dump staging file: {$file}");
        }

        $isFlushed = false;
        $hasSnapshot = $this->startSnapshot();
        try {
            $tables = $this->tables();
            $keepsDefinitions = $this->keepsDefinitions();

            self::put($out, "-- Atom Updater Streaming SQL Backup\n");
            self::put($out, '-- Driver: ' . $this->database->driverName() . ' | Created UTC: ' . \gmdate('Y-m-d H:i:s') . "\n\n");
            self::put($out, $this->foreignKeyChecks(false));

            if (!$keepsDefinitions) {
                foreach (\array_reverse($tables) as $table) {
                    self::put($out, "DELETE FROM {$this->quote($table)};\n");
                }
                self::put($out, "\n");
            }

            foreach ($tables as $table) {
                if ($keepsDefinitions) {
                    self::put($out, "DROP TABLE IF EXISTS {$this->quote($table)};\n");
                    self::put($out, self::statement($this->definition($table)));
                }

                $this->writeRows($out, $table);

                foreach ($this->attachedDefinitions($table) as $sql) {
                    self::put($out, self::statement($sql));
                }
                self::put($out, "\n");
            }

            self::put($out, $this->foreignKeyChecks(true));
            $isFlushed = \fflush($out);
        } finally {
            $isClosed = \fclose($out);
            if ($hasSnapshot) {
                $this->database->getPdo()->exec('COMMIT');
            }
        }

        if (!$isFlushed || !$isClosed) {
            throw new RuntimeException('Failed flushing SQL database dump.');
        }

        return $tables;
    }

    /**
     * All tables are read as they were at one moment, so a record added during the backup does not end up in the file
     * without the record it points to.
     */
    private function startSnapshot(): bool
    {
        $statements = match (true) {
            $this->platform instanceof AbstractMySQLPlatform => [
                'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
                'START TRANSACTION WITH CONSISTENT SNAPSHOT',
            ],
            $this->platform instanceof PostgreSQLPlatform => ['BEGIN ISOLATION LEVEL REPEATABLE READ'],
            $this->platform instanceof SQLitePlatform => ['BEGIN'],
            default => [],
        };
        $pdo = $this->database->getPdo();
        if ($statements === [] || $pdo->inTransaction()) {
            return false;
        }

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }

        return true;
    }

    /**
     * Runs the statements of a file one by one in `O(1)` memory.
     */
    public function restore(string $file): void
    {
        $in = \fopen($file, 'rb');
        if (!\is_resource($in)) {
            throw new RuntimeException("Failed opening SQL dump for restoration: {$file}");
        }

        $enforced = $this->platform instanceof SQLitePlatform
            ? Row::toInt($this->database->fetchOne('PRAGMA foreign_keys')) === 1
            : true;

        try {
            foreach (self::statements($in, $this->platform instanceof AbstractMySQLPlatform) as $sql) {
                $this->database->executeStatement($sql);
            }
        } finally {
            \fclose($in);
            $checks = \rtrim($this->foreignKeyChecks($enforced), ";\n");
            if ($checks !== '') {
                $this->database->executeStatement($checks);
            }
        }
    }

    /**
     * Splits a stream into statements. A semicolon ends a statement only when it is the last character of a line
     * outside of quoted text and comments; `statement()` puts a space after semicolons inside of triggers.
     *
     * @param resource $in
     * @param bool $hasBackslashEscapes MySQL reads `\'` inside text as an apostrophe
     * @return \Generator<int, string>
     */
    private static function statements(mixed $in, bool $hasBackslashEscapes): \Generator
    {
        $statement = '';
        $quote = '';

        while (($line = \fgets($in)) !== false) {
            if ($quote === '' && ($statement === '' && \trim($line) === '' || \str_starts_with(\ltrim($line), '--'))) {
                continue;
            }

            $statement .= $line;
            $endsWithComment = false;
            $length = \strlen($line);

            for ($i = \strcspn($line, "'\"`-\\"); $i < $length; $i += \strcspn($line, "'\"`-\\", $i)) {
                $char = $line[$i];
                if ($quote !== '') {
                    if ($char === '\\' && $hasBackslashEscapes && $quote !== '`') {
                        $i++;
                    } elseif ($char === $quote) {
                        $quote = '';
                    }
                } elseif ($char === '-' && ($line[$i + 1] ?? '') === '-') {
                    $endsWithComment = true;
                    break;
                } elseif ($char !== '-' && $char !== '\\') {
                    $quote = $char;
                }
                $i++;
            }

            if ($quote === '' && !$endsWithComment && \str_ends_with(\rtrim($line, "\r\n"), ';')) {
                yield \rtrim($statement, "; \t\r\n");
                $statement = '';
            }
        }

        if (\trim($statement) !== '') {
            yield \rtrim($statement, "; \t\r\n");
        }
    }

    /**
     * Tables ordered so that a table comes after the tables it points to.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        $waiting = $this->inspector->tableNames();
        \sort($waiting);
        $ordered = [];

        while ($waiting !== []) {
            $ready = \array_filter(
                $waiting,
                fn(string $table): bool => \array_diff(
                    $this->inspector->referencedTables($table),
                    [$table],
                    $ordered,
                ) === [],
            );
            // Tables that point to each other cannot be ordered and go in as they are.
            $ready = $ready !== [] ? $ready : $waiting;
            $ordered = [...$ordered, ...\array_values($ready)];
            $waiting = \array_diff($waiting, $ready);
        }

        return $ordered;
    }

    /**
     * @param resource $out
     */
    private function writeRows(mixed $out, string $table): void
    {
        $columns = $this->writableColumns($table);
        if ($columns === []) {
            return;
        }

        $names = \array_keys($columns);
        $select = \implode(', ', \array_map($this->selectExpression(...), $names));
        $head = \sprintf(
            'INSERT INTO %s (%s) VALUES ',
            $this->quote($table),
            \implode(', ', \array_map($this->quote(...), $names)),
        );
        $limit = $this->platform instanceof OraclePlatform ? 1 : \max(1, $this->rowsPerInsert);
        $around = $this->aroundRows($table);

        $rows = [];
        $hasRows = false;
        foreach ($this->rowsOf("SELECT {$select} FROM {$this->quote($table)}") as $row) {
            if (!$hasRows) {
                $hasRows = true;
                self::put($out, \implode('', \array_map(self::statement(...), $around['before'])));
            }

            $cells = [];
            foreach (\array_values($row) as $position => $value) {
                $cells[] = $this->literal($value, $columns[$names[$position]]);
            }
            $rows[] = '(' . \implode(', ', $cells) . ')';

            if (\count($rows) >= $limit) {
                self::put($out, $head . \implode(', ', $rows) . ";\n");
                $rows = [];
            }
        }

        if ($rows !== []) {
            self::put($out, $head . \implode(', ', $rows) . ";\n");
        }
        if ($hasRows) {
            self::put($out, \implode('', \array_map(self::statement(...), $around['after'])));
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function rowsOf(string $sql): \Generator
    {
        if (!$this->platform instanceof AbstractMySQLPlatform) {
            yield from $this->database->stream($sql);
            return;
        }

        // Otherwise PHP takes a whole table from MySQL into memory before it gives the first row.
        $pdo = $this->database->getPdo();
        $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
        try {
            yield from $this->database->stream($sql);
        } finally {
            $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    /**
     * Columns that accept values, each with the information whether it holds binary data. Generated columns are left
     * out, because the database computes them again.
     *
     * @return array<string, bool>
     */
    private function writableColumns(string $table): array
    {
        $sql = match (true) {
            $this->platform instanceof AbstractMySQLPlatform => 'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COALESCE(GENERATION_EXPRESSION, '') = ''"
                . ' ORDER BY ORDINAL_POSITION',
            $this->platform instanceof SQLitePlatform => 'SELECT name, type FROM pragma_table_xinfo(?) WHERE hidden = 0 ORDER BY cid',
            $this->platform instanceof PostgreSQLPlatform => 'SELECT column_name, data_type FROM information_schema.columns'
                . " WHERE table_schema = current_schema() AND table_name = ? AND is_generated = 'NEVER' ORDER BY ordinal_position",
            $this->platform instanceof SQLServerPlatform => 'SELECT c.name, t.name FROM sys.columns c'
                . ' JOIN sys.types t ON t.user_type_id = c.user_type_id'
                . ' WHERE c.object_id = OBJECT_ID(?) AND c.is_computed = 0 ORDER BY c.column_id',
            $this->platform instanceof OraclePlatform => 'SELECT column_name, data_type FROM user_tab_cols'
                . " WHERE table_name = ? AND virtual_column = 'NO' AND hidden_column = 'NO' ORDER BY column_id",
            default => throw new RuntimeException('Database backup does not support ' . $this->platform::class . '.'),
        };
        $binary = $this->platform instanceof AbstractMySQLPlatform ? self::MYSQL_BINARY_TYPES : self::OTHER_BINARY_TYPES;

        $columns = [];
        foreach ($this->database->fetchAllNumeric($sql, [$table]) as [$name, $type]) {
            $columns[Row::toString($name)] = \preg_match($binary, Row::toString($type)) === 1;
        }

        return $columns;
    }

    /**
     * SQLite keeps a type with every value, so it writes the literals itself. Its `quote()` stops at a zero byte.
     */
    private function selectExpression(string $column): string
    {
        $quoted = $this->quote($column);

        return $this->platform instanceof SQLitePlatform
            ? "CASE WHEN typeof({$quoted}) = 'text' AND instr({$quoted}, char(0)) > 0"
                . " THEN 'CAST(X''' || hex({$quoted}) || ''' AS TEXT)' ELSE quote({$quoted}) END"
            : $quoted;
    }

    private function literal(mixed $value, bool $isBinary): string
    {
        // PostgreSQL and Oracle give binary values as streams.
        if (\is_resource($value)) {
            $value = \stream_get_contents($value);
            if ($value === false) {
                throw new RuntimeException('Failed reading a binary value during the database backup.');
            }
        }

        return match (true) {
            $value === null => 'NULL',
            $this->platform instanceof SQLitePlatform, \is_int($value) => Row::toString($value),
            \is_float($value) => (string) \json_encode($value, \JSON_THROW_ON_ERROR),
            \is_bool($value) => $this->platform instanceof PostgreSQLPlatform ? ($value ? 'TRUE' : 'FALSE') : ($value ? '1' : '0'),
            $isBinary => $this->binaryLiteral(Row::toString($value)),
            default => $this->database->quote(Row::toString($value)),
        };
    }

    private function binaryLiteral(string $value): string
    {
        $hex = \bin2hex($value);

        return match (true) {
            $this->platform instanceof PostgreSQLPlatform => "'\\x{$hex}'",
            $this->platform instanceof SQLServerPlatform => "0x{$hex}",
            $this->platform instanceof OraclePlatform => "HEXTORAW('{$hex}')",
            default => "X'{$hex}'",
        };
    }

    private function keepsDefinitions(): bool
    {
        return $this->platform instanceof AbstractMySQLPlatform || $this->platform instanceof SQLitePlatform;
    }

    private function definition(string $table): string
    {
        $row = $this->platform instanceof SQLitePlatform
            ? $this->database->fetchNumeric("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table])
            : $this->database->fetchNumeric("SHOW CREATE TABLE {$this->quote($table)}");

        return \is_array($row) && \is_string($row[1] ?? null)
            ? $row[1]
            : throw new RuntimeException("Cannot read the definition of table '{$table}'.");
    }

    /**
     * Indexes and triggers that are not a part of the table definition.
     *
     * @return list<string>
     */
    private function attachedDefinitions(string $table): array
    {
        if ($this->platform instanceof SQLitePlatform) {
            return \array_map(Row::toString(...), $this->database->fetchFirstColumn(
                "SELECT sql FROM sqlite_master WHERE type IN ('index', 'trigger') AND tbl_name = ? AND sql IS NOT NULL ORDER BY type, name",
                [$table],
            ));
        }

        if (!$this->platform instanceof AbstractMySQLPlatform) {
            return [];
        }

        $definitions = [];
        foreach ($this->database->fetchFirstColumn('SHOW TRIGGERS WHERE `Table` = ' . $this->database->quote($table)) as $trigger) {
            $row = $this->database->fetchNumeric("SHOW CREATE TRIGGER {$this->quote(Row::toString($trigger))}");
            if (\is_array($row) && \is_string($row[2] ?? null)) {
                $definitions[] = $row[2];
            }
        }

        return $definitions;
    }

    /**
     * Statements that let the rows keep their numbers in automatically numbered columns.
     *
     * @return array{before: list<string>, after: list<string>}
     */
    private function aroundRows(string $table): array
    {
        $sql = match (true) {
            $this->platform instanceof PostgreSQLPlatform => 'SELECT column_name FROM information_schema.columns'
                . ' WHERE table_schema = current_schema() AND table_name = ?'
                . " AND (is_identity = 'YES' OR column_default LIKE 'nextval(%')",
            $this->platform instanceof SQLServerPlatform => 'SELECT name FROM sys.identity_columns WHERE object_id = OBJECT_ID(?)',
            default => null,
        };
        $column = $sql !== null ? $this->database->fetchOne($sql, [$table]) : false;

        return \is_string($column)
            ? new SchemaCompiler($this->platform)->aroundExplicitIds($table, $column)
            : ['before' => [], 'after' => []];
    }

    private function foreignKeyChecks(bool $areOn): string
    {
        return match (true) {
            $this->platform instanceof AbstractMySQLPlatform => 'SET FOREIGN_KEY_CHECKS = ' . ($areOn ? '1' : '0') . ";\n",
            $this->platform instanceof SQLitePlatform => 'PRAGMA foreign_keys = ' . ($areOn ? 'ON' : 'OFF') . ";\n",
            default => '',
        };
    }

    private static function statement(string $sql): string
    {
        return $sql === '' ? '' : (\preg_replace('/;(?=\r?\n)/', '; ', \rtrim($sql, "; \t\r\n")) ?? $sql) . ";\n";
    }

    /**
     * @param resource $out
     */
    private static function put(mixed $out, string $text): void
    {
        if ($text !== '' && \fwrite($out, $text) !== \strlen($text)) {
            throw new RuntimeException('Failed writing SQL database dump.');
        }
    }

    private function quote(string $identifier): string
    {
        return $this->platform->quoteSingleIdentifier($identifier);
    }
}
