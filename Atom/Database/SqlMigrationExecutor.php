<?php

declare(strict_types=1);

namespace Atom\DataBase;

use PDO;

/**
 * Stateless, collision-free SQL migration batch executor for MySQL 8.4+/9.x, MariaDB, and SQLite.
 *
 * Performs pre-flight schema and data existence checks (`information_schema` / `sqlite_master` / `PRAGMA`)
 * before executing DDL and seed DML statements so migrations remain idempotent on pre-populated or
 * partially-migrated databases without overwriting existing production records.
 */
final readonly class SqlMigrationExecutor
{
    public function __construct(
        private PDO $pdo,
        private bool $collisionFreeInserts = true,
    ) {}

    public function isSqlite(): bool
    {
        return \strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }

    /**
     * Executes a callable inside an advisory database migration lock on MySQL/MariaDB
     * to prevent concurrent startup/CLI race conditions across FPM/Swoole workers and cluster nodes.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withMigrationLock(string $lockNamespace, callable $callback, int $timeoutSeconds = 15): mixed
    {
        if ($this->isSqlite()) {
            return $callback();
        }

        $safeTimeout = \clamp($timeoutSeconds, 1, 300);
        $lockName = 'atom_mig_' . \substr(\hash('sha256', $lockNamespace), 0, 40);
        $acquired = false;

        try {
            $stmt = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout)');
            $stmt->execute([
                'lock_name' => $lockName,
                'timeout' => $safeTimeout,
            ]);
            try {
                $res = $stmt->fetchColumn();
                $acquired = $res !== false && (int) $res === 1;
            } finally {
                $stmt->closeCursor();
            }
        } catch (\Throwable) {
            $acquired = false;
        }

        try {
            return $callback();
        } finally {
            if ($acquired) {
                try {
                    $rel = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                    $rel->execute(['lock_name' => $lockName]);
                    try {
                        $rel->fetchColumn();
                    } finally {
                        $rel->closeCursor();
                    }
                } catch (\Throwable) {
                    // Connection close automatically releases session lock
                }
            }
        }
    }

    /**
     * Splits and executes a SQL migration batch with pre-flight existence verification
     * for tables, columns, indexes, foreign keys, and seed rows.
     */
    public function executeBatch(string $sqlBatch): void
    {
        $statements = self::splitStatements($sqlBatch);
        if ($statements === []) {
            return;
        }

        $isSqlite = $this->isSqlite();

        foreach ($statements as $rawStatement) {
            $trimmed = \trim($rawStatement);
            if ($trimmed === '') {
                continue;
            }

            $preparedStatements = $isSqlite
                ? $this->prepareForSqlite($trimmed)
                : $this->prepareForMysql($trimmed);

            foreach ($preparedStatements as $executableSql) {
                $cleanSql = \trim($executableSql);
                if ($cleanSql !== '') {
                    $this->pdo->exec($cleanSql);
                }
            }
        }
    }

    public function tableExists(string $tableName): bool
    {
        $cleanTable = self::unquoteIdentifier($tableName);
        if ($cleanTable === '') {
            return false;
        }

        if ($this->isSqlite()) {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :table"
            );
            $stmt->execute(['table' => $cleanTable]);
            try {
                return (int) $stmt->fetchColumn() > 0;
            } finally {
                $stmt->closeCursor();
            }
        }

        $stmt = $this->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
        ');
        $stmt->execute(['table' => $cleanTable]);
        try {
            return (int) $stmt->fetchColumn() > 0;
        } finally {
            $stmt->closeCursor();
        }
    }

    public function columnExists(string $tableName, string $columnName): bool
    {
        $cleanTable = self::unquoteIdentifier($tableName);
        $cleanColumn = self::unquoteIdentifier($columnName);
        if ($cleanTable === '' || $cleanColumn === '') {
            return false;
        }

        if ($this->isSqlite()) {
            if (!$this->tableExists($cleanTable)) {
                return false;
            }
            $safeTable = self::sanitizeIdentifier($cleanTable);
            $stmt = $this->pdo->query("PRAGMA table_info(\"{$safeTable}\")");
            if ($stmt === false) {
                return false;
            }
            try {
                while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (\is_array($row) && \strcasecmp((string) ($row['name'] ?? ''), $cleanColumn) === 0) {
                        return true;
                    }
                }
            } finally {
                $stmt->closeCursor();
            }
            return false;
        }

        $stmt = $this->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND COLUMN_NAME = :column
        ');
        $stmt->execute([
            'table' => $cleanTable,
            'column' => $cleanColumn,
        ]);
        try {
            return (int) $stmt->fetchColumn() > 0;
        } finally {
            $stmt->closeCursor();
        }
    }

    public function indexExists(string $tableName, string $indexName): bool
    {
        $cleanTable = self::unquoteIdentifier($tableName);
        $cleanIndex = self::unquoteIdentifier($indexName);
        if ($cleanIndex === '') {
            return false;
        }

        if ($this->isSqlite()) {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = :idx"
            );
            $stmt->execute(['idx' => $cleanIndex]);
            try {
                if ((int) $stmt->fetchColumn() > 0) {
                    return true;
                }
            } finally {
                $stmt->closeCursor();
            }

            if ($cleanTable !== '' && $this->tableExists($cleanTable)) {
                $safeTable = self::sanitizeIdentifier($cleanTable);
                $listStmt = $this->pdo->query("PRAGMA index_list(\"{$safeTable}\")");
                if ($listStmt !== false) {
                    try {
                        while (($row = $listStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                            if (\is_array($row) && \strcasecmp((string) ($row['name'] ?? ''), $cleanIndex) === 0) {
                                return true;
                            }
                        }
                    } finally {
                        $listStmt->closeCursor();
                    }
                }
            }

            return false;
        }

        if ($cleanTable === '') {
            return false;
        }

        $stmt = $this->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND INDEX_NAME = :idx
        ');
        $stmt->execute([
            'table' => $cleanTable,
            'idx' => $cleanIndex,
        ]);
        try {
            return (int) $stmt->fetchColumn() > 0;
        } finally {
            $stmt->closeCursor();
        }
    }

    public function foreignKeyExists(string $tableName, string $constraintName): bool
    {
        if ($this->isSqlite()) {
            return false;
        }

        $cleanTable = self::unquoteIdentifier($tableName);
        $cleanConstraint = self::unquoteIdentifier($constraintName);
        if ($cleanTable === '' || $cleanConstraint === '') {
            return false;
        }

        $stmt = $this->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND CONSTRAINT_NAME = :constraint_name
              AND REFERENCED_TABLE_NAME IS NOT NULL
        ');
        $stmt->execute([
            'table' => $cleanTable,
            'constraint_name' => $cleanConstraint,
        ]);
        try {
            return (int) $stmt->fetchColumn() > 0;
        } finally {
            $stmt->closeCursor();
        }
    }

    /**
     * Checks whether an identical single-column or composite foreign key relationship already exists on `$tableName`
     * regardless of constraint name.
     *
     * @param list<string> $localColumns
     * @param list<string> $referencedColumns
     */
    public function foreignKeyRelationExists(
        string $tableName,
        array $localColumns,
        string $referencedTable,
        array $referencedColumns,
    ): bool {
        if ($this->isSqlite() || \count($localColumns) !== 1 || \count($referencedColumns) !== 1) {
            return false;
        }

        $cleanTable = self::unquoteIdentifier($tableName);
        $cleanLocalCol = self::unquoteIdentifier($localColumns[0]);
        $cleanRefTable = self::unquoteIdentifier($referencedTable);
        $cleanRefCol = self::unquoteIdentifier($referencedColumns[0]);

        if ($cleanTable === '' || $cleanLocalCol === '' || $cleanRefTable === '' || $cleanRefCol === '') {
            return false;
        }

        $stmt = $this->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND COLUMN_NAME = :column
              AND REFERENCED_TABLE_NAME = :ref_table
              AND REFERENCED_COLUMN_NAME = :ref_column
        ');
        $stmt->execute([
            'table' => $cleanTable,
            'column' => $cleanLocalCol,
            'ref_table' => $cleanRefTable,
            'ref_column' => $cleanRefCol,
        ]);
        try {
            return (int) $stmt->fetchColumn() > 0;
        } finally {
            $stmt->closeCursor();
        }
    }

    /**
     * Checks if `$tableName` contains non-null child values missing in `$referencedTable`,
     * which would cause `ALTER TABLE ... ADD CONSTRAINT ... FOREIGN KEY` to fail on legacy databases.
     *
     * @param list<string> $localColumns
     * @param list<string> $referencedColumns
     */
    public function hasOrphanForeignKeyRows(
        string $tableName,
        array $localColumns,
        string $referencedTable,
        array $referencedColumns,
    ): bool {
        if ($this->isSqlite() || \count($localColumns) !== 1 || \count($referencedColumns) !== 1) {
            return false;
        }

        $safeTable = self::sanitizeIdentifier($tableName);
        $safeLocalCol = self::sanitizeIdentifier($localColumns[0]);
        $safeRefTable = self::sanitizeIdentifier($referencedTable);
        $safeRefCol = self::sanitizeIdentifier($referencedColumns[0]);

        if ($safeTable === '' || $safeLocalCol === '' || $safeRefTable === '' || $safeRefCol === '') {
            return false;
        }

        if (!$this->tableExists($safeTable) || !$this->tableExists($safeRefTable)) {
            return true;
        }

        $sql = "
            SELECT 1
            FROM `{$safeTable}` AS `_child`
            LEFT JOIN `{$safeRefTable}` AS `_parent`
                ON `_parent`.`{$safeRefCol}` = `_child`.`{$safeLocalCol}`
            WHERE `_child`.`{$safeLocalCol}` IS NOT NULL
              AND `_parent`.`{$safeRefCol}` IS NULL
            LIMIT 1
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        try {
            return $stmt->fetchColumn() !== false;
        } finally {
            $stmt->closeCursor();
        }
    }

    /**
     * Checks if an existing table already contains duplicate tuples across `$columns`,
     * preventing fatal `1062 Duplicate entry` crashes when `ADD UNIQUE KEY` runs on legacy data.
     *
     * @param list<string> $columns
     */
    public function hasDuplicateValuesForUniqueIndex(string $tableName, array $columns): bool
    {
        $safeTable = self::sanitizeIdentifier($tableName);
        if ($safeTable === '' || $columns === [] || !$this->tableExists($safeTable)) {
            return false;
        }

        $safeCols = [];
        foreach ($columns as $rawCol) {
            $colOnly = self::extractColumnIdentifier($rawCol);
            if ($colOnly === '') {
                return false;
            }
            $safeCols[] = $this->isSqlite() ? "\"{$colOnly}\"" : "`{$colOnly}`";
        }

        $quotedTable = $this->isSqlite() ? "\"{$safeTable}\"" : "`{$safeTable}`";
        $colList = \implode(', ', $safeCols);
        $notNullChecks = \implode(' AND ', \array_map(static fn(string $c): string => "{$c} IS NOT NULL", $safeCols));

        $sql = "SELECT 1 FROM {$quotedTable} WHERE {$notNullChecks} GROUP BY {$colList} HAVING COUNT(*) > 1 LIMIT 1";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();
            try {
                return $stmt->fetchColumn() !== false;
            } finally {
                $stmt->closeCursor();
            }
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Quote- and comment-aware SQL batch statement splitter.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sqlBatch): array
    {
        $length = \strlen($sqlBatch);
        $statements = [];
        $buffer = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $sqlBatch[$i];
            $next = $i + 1 < $length ? $sqlBatch[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $buffer .= $ch;
                }
                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }

            if (!$inSingle && !$inDouble && !$inBacktick) {
                if ($ch === '-' && $next === '-' && ($i + 2 >= $length || \ctype_space($sqlBatch[$i + 2]))) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
                if ($ch === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
                if ($ch === ';') {
                    $trimmed = \trim($buffer);
                    if ($trimmed !== '') {
                        $statements[] = $trimmed;
                    }
                    $buffer = '';
                    continue;
                }
            }

            if ($ch === "'" && !$inDouble && !$inBacktick) {
                if ($inSingle && $next === "'") {
                    $buffer .= "''";
                    $i++;
                    continue;
                }
                $escaped = $i > 0 && $sqlBatch[$i - 1] === '\\' && ($i < 2 || $sqlBatch[$i - 2] !== '\\');
                if (!$escaped) {
                    $inSingle = !$inSingle;
                }
            } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
                if ($inDouble && $next === '"') {
                    $buffer .= '""';
                    $i++;
                    continue;
                }
                $escaped = $i > 0 && $sqlBatch[$i - 1] === '\\' && ($i < 2 || $sqlBatch[$i - 2] !== '\\');
                if (!$escaped) {
                    $inDouble = !$inDouble;
                }
            } elseif ($ch === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            }

            $buffer .= $ch;
        }

        $tail = \trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * Splits top-level comma-separated SQL clauses while respecting quotes and nested parentheses.
     *
     * @return list<string>
     */
    public static function splitTopLevelCommaClauses(string $clausesBody): array
    {
        $length = \strlen($clausesBody);
        $parts = [];
        $buffer = '';
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $clausesBody[$i];
            $next = $i + 1 < $length ? $clausesBody[$i + 1] : '';

            if ($ch === "'" && !$inDouble && !$inBacktick) {
                if ($inSingle && $next === "'") {
                    $buffer .= "''";
                    $i++;
                    continue;
                }
                $escaped = $i > 0 && $clausesBody[$i - 1] === '\\' && ($i < 2 || $clausesBody[$i - 2] !== '\\');
                if (!$escaped) {
                    $inSingle = !$inSingle;
                }
            } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
                $escaped = $i > 0 && $clausesBody[$i - 1] === '\\' && ($i < 2 || $clausesBody[$i - 2] !== '\\');
                if (!$escaped) {
                    $inDouble = !$inDouble;
                }
            } elseif ($ch === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            } elseif (!$inSingle && !$inDouble && !$inBacktick) {
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')' && $depth > 0) {
                    $depth--;
                } elseif ($ch === ',' && $depth === 0) {
                    $trimmed = \trim($buffer);
                    if ($trimmed !== '') {
                        $parts[] = $trimmed;
                    }
                    $buffer = '';
                    continue;
                }
            }

            $buffer .= $ch;
        }

        $tail = \trim($buffer);
        if ($tail !== '') {
            $parts[] = $tail;
        }

        return $parts;
    }

    /**
     * Prepares and pre-verifies a single SQL statement for MySQL 8.4+/9.x / MariaDB.
     *
     * @return list<string>
     */
    private function prepareForMysql(string $statement): array
    {
        // 1. CREATE TABLE [IF NOT EXISTS] <table>
        if (\preg_match('/^\s*CREATE\s+TABLE\s+(?:(IF\s+NOT\s+EXISTS)\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(/i', $statement, $m) === 1) {
            $tableName = self::unquoteIdentifier($m[2]);
            if ($this->tableExists($tableName)) {
                return [];
            }

            $normalized = $statement;
            if (\trim($m[1]) === '') {
                $normalized = \preg_replace('/^\s*CREATE\s+TABLE\s+/i', 'CREATE TABLE IF NOT EXISTS ', $normalized, 1) ?? $normalized;
            }
            $normalized = \preg_replace(
                '/\bINTEGER\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i',
                'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
                $normalized,
            ) ?? $normalized;

            return [$normalized];
        }

        // 2. DROP TABLE [IF EXISTS] <table>
        if (\preg_match('/^\s*DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s*$/i', $statement, $m) === 1) {
            $tableName = self::unquoteIdentifier($m[1]);
            if (!$this->tableExists($tableName)) {
                return [];
            }
            $safeTable = self::sanitizeIdentifier($tableName);
            return ["DROP TABLE IF EXISTS `{$safeTable}`"];
        }

        // 3. CREATE [UNIQUE|SPATIAL|FULLTEXT] INDEX [IF NOT EXISTS] <idx> ON <table> (...)
        if (\preg_match(
            '/^\s*CREATE\s+((?:UNIQUE|SPATIAL|FULLTEXT)\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s+ON\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(([\s\S]+)\)\s*$/i',
            $statement,
            $idxMatch,
        ) === 1) {
            $modifier = \strtoupper(\trim($idxMatch[1]));
            $modPrefix = $modifier !== '' ? $modifier . ' ' : '';
            $idxName = self::sanitizeIdentifier($idxMatch[2]);
            $tableName = self::sanitizeIdentifier($idxMatch[3]);
            $colsRaw = $idxMatch[4];

            if (!$this->tableExists($tableName) || $this->indexExists($tableName, $idxName)) {
                return [];
            }

            if ($modifier === 'UNIQUE' && $this->hasDuplicateValuesForUniqueIndex($tableName, self::splitTopLevelCommaClauses($colsRaw))) {
                return [];
            }

            return ["CREATE {$modPrefix}INDEX `{$idxName}` ON `{$tableName}` ({$colsRaw})"];
        }

        // 4. DROP INDEX [IF EXISTS] <idx> ON <table>
        if (\preg_match(
            '/^\s*DROP\s+INDEX\s+(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s+ON\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s*$/i',
            $statement,
            $dropMatch,
        ) === 1) {
            $idxName = self::sanitizeIdentifier($dropMatch[1]);
            $tableName = self::sanitizeIdentifier($dropMatch[2]);

            if (!$this->tableExists($tableName) || !$this->indexExists($tableName, $idxName)) {
                return [];
            }

            return ["DROP INDEX `{$idxName}` ON `{$tableName}`"];
        }

        // 5. ALTER TABLE <table> <clause1>, <clause2>, ...
        if (\preg_match('/^\s*ALTER\s+TABLE\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s+([\s\S]+)$/i', $statement, $alterMatch) === 1) {
            $tableName = self::sanitizeIdentifier($alterMatch[1]);
            $clausesBody = \trim($alterMatch[2]);

            if (!$this->tableExists($tableName)) {
                return [];
            }

            $clauses = self::splitTopLevelCommaClauses($clausesBody);
            $filteredClauses = [];

            foreach ($clauses as $clause) {
                $resolvedClause = $this->filterMysqlAlterClause($tableName, $clause);
                if ($resolvedClause !== null && $resolvedClause !== '') {
                    $filteredClauses[] = $resolvedClause;
                }
            }

            if ($filteredClauses === []) {
                return [];
            }

            return ["ALTER TABLE `{$tableName}` " . \implode(', ', $filteredClauses)];
        }

        // 6. INSERT [OR IGNORE | IGNORE] INTO <table> ...
        return [$this->normalizeMysqlInsert($statement)];
    }

    private function filterMysqlAlterClause(string $tableName, string $clause): ?string
    {
        $trimmed = \trim($clause);

        // ADD [UNIQUE|SPATIAL|FULLTEXT] KEY|INDEX [IF NOT EXISTS] <idx> (<cols>)
        if (\preg_match(
            '/^ADD\s+((?:UNIQUE|SPATIAL|FULLTEXT)\s+)?(?:KEY|INDEX)\s+(?:IF\s+NOT\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(([\s\S]+)\)$/i',
            $trimmed,
            $addKey,
        ) === 1) {
            $modifier = \strtoupper(\trim($addKey[1]));
            $modPrefix = $modifier !== '' ? $modifier . ' ' : '';
            $idxName = self::sanitizeIdentifier($addKey[2]);
            $colsRaw = $addKey[3];

            if ($this->indexExists($tableName, $idxName)) {
                return null;
            }

            if ($modifier === 'UNIQUE' && $this->hasDuplicateValuesForUniqueIndex($tableName, self::splitTopLevelCommaClauses($colsRaw))) {
                return null;
            }

            return "ADD {$modPrefix}KEY `{$idxName}` ({$colsRaw})";
        }

        // DROP KEY|INDEX [IF EXISTS] <idx>
        if (\preg_match('/^DROP\s+(?:KEY|INDEX)\s+(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)$/i', $trimmed, $dropKey) === 1) {
            $idxName = self::sanitizeIdentifier($dropKey[1]);
            if (!$this->indexExists($tableName, $idxName)) {
                return null;
            }
            return "DROP KEY `{$idxName}`";
        }

        // ADD [CONSTRAINT <fkName>] FOREIGN KEY (<localCols>) REFERENCES <refTable> (<refCols>) [ON DELETE ...]
        if (\preg_match(
            '/^ADD\s+(?:CONSTRAINT\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s+)?FOREIGN\s+KEY\s*\(([^()]+)\)\s*REFERENCES\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(([^()]+)\)([\s\S]*)$/i',
            $trimmed,
            $addFk,
        ) === 1) {
            $fkName = self::sanitizeIdentifier($addFk[1]);
            $localCols = \array_map(self::unquoteIdentifier(...), self::splitTopLevelCommaClauses($addFk[2]));
            $refTable = self::sanitizeIdentifier($addFk[3]);
            $refCols = \array_map(self::unquoteIdentifier(...), self::splitTopLevelCommaClauses($addFk[4]));

            if ($fkName !== '' && $this->foreignKeyExists($tableName, $fkName)) {
                return null;
            }

            if ($this->foreignKeyRelationExists($tableName, $localCols, $refTable, $refCols)) {
                return null;
            }

            if ($this->hasOrphanForeignKeyRows($tableName, $localCols, $refTable, $refCols)) {
                return null;
            }

            return $trimmed;
        }

        // DROP FOREIGN KEY|CONSTRAINT [IF EXISTS] <fkName>
        if (\preg_match('/^DROP\s+(?:FOREIGN\s+KEY|CONSTRAINT)\s+(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)$/i', $trimmed, $dropFk) === 1) {
            $fkName = self::sanitizeIdentifier($dropFk[1]);
            if (!$this->foreignKeyExists($tableName, $fkName)) {
                return null;
            }
            return "DROP FOREIGN KEY `{$fkName}`";
        }

        // ADD [COLUMN] [IF NOT EXISTS] <colName> <definition>
        if (\preg_match(
            '/^ADD\s+(?:(COLUMN)\s+)?(?:IF\s+NOT\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s+([\s\S]+)$/i',
            $trimmed,
            $addCol,
        ) === 1) {
            $upperWord = \strtoupper(self::unquoteIdentifier($addCol[2]));
            if (!\in_array($upperWord, ['KEY', 'INDEX', 'UNIQUE', 'SPATIAL', 'FULLTEXT', 'CONSTRAINT', 'FOREIGN', 'PRIMARY', 'CHECK'], true)) {
                $colName = self::sanitizeIdentifier($addCol[2]);
                if ($this->columnExists($tableName, $colName)) {
                    return null;
                }
                return "ADD COLUMN `{$colName}` " . \trim($addCol[3]);
            }
        }

        // DROP [COLUMN] [IF EXISTS] <colName>
        if (\preg_match('/^DROP\s+(?:COLUMN\s+)?(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)$/i', $trimmed, $dropCol) === 1) {
            $colName = self::sanitizeIdentifier($dropCol[1]);
            $upperCol = \strtoupper($colName);
            if (!\in_array($upperCol, ['PRIMARY'], true)) {
                if (!$this->columnExists($tableName, $colName)) {
                    return null;
                }
                return "DROP COLUMN `{$colName}`";
            }
        }

        return $trimmed;
    }

    private function normalizeMysqlInsert(string $statement): string
    {
        $normalized = \preg_replace('/^\s*INSERT\s+OR\s+IGNORE\s+INTO\b/i', 'INSERT IGNORE INTO', $statement, 1) ?? $statement;

        if (
            $this->collisionFreeInserts
            && \preg_match('/^\s*INSERT\s+INTO\b/i', $normalized) === 1
            && \preg_match('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i', $normalized) !== 1
        ) {
            return \preg_replace('/^\s*INSERT\s+INTO\b/i', 'INSERT IGNORE INTO', $normalized, 1) ?? $normalized;
        }

        return $normalized;
    }

    /**
     * Prepares, pre-verifies, and adapts a SQL statement (MySQL 8.4+ or portable SQL) for SQLite.
     *
     * @return list<string>
     */
    private function prepareForSqlite(string $statement): array
    {
        // 1. DROP TABLE [IF EXISTS] <table>
        if (\preg_match('/^\s*DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s*$/i', $statement, $m) === 1) {
            $tableName = self::sanitizeIdentifier($m[1]);
            if (!$this->tableExists($tableName)) {
                return [];
            }
            return ["DROP TABLE IF EXISTS \"{$tableName}\""];
        }

        // 2. CREATE [UNIQUE|SPATIAL|FULLTEXT] INDEX [IF NOT EXISTS] <idx> ON <table> (...)
        if (\preg_match(
            '/^\s*CREATE\s+((?:UNIQUE|SPATIAL|FULLTEXT)\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s+ON\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(([\s\S]+)\)\s*$/i',
            $statement,
            $idxMatch,
        ) === 1) {
            $modifier = \strtoupper(\trim($idxMatch[1]));
            $uniqueKw = $modifier === 'UNIQUE' ? 'UNIQUE ' : '';
            $idxName = self::sanitizeIdentifier($idxMatch[2]);
            $tableName = self::sanitizeIdentifier($idxMatch[3]);
            $cols = self::stripSqliteIndexLengths($idxMatch[4]);

            if (!$this->tableExists($tableName) || $this->indexExists($tableName, $idxName)) {
                return [];
            }

            if ($modifier === 'UNIQUE' && $this->hasDuplicateValuesForUniqueIndex($tableName, self::splitTopLevelCommaClauses($cols))) {
                return [];
            }

            return ["CREATE {$uniqueKw}INDEX IF NOT EXISTS \"{$idxName}\" ON \"{$tableName}\" ({$cols})"];
        }

        // 3. DROP INDEX [IF EXISTS] <idx> [ON <table>]
        if (\preg_match(
            '/^\s*DROP\s+INDEX\s+(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)(?:\s+ON\s+[`"]?[a-zA-Z0-9_]+[`"]?)?\s*$/i',
            $statement,
            $dropIdx,
        ) === 1) {
            $idxName = self::sanitizeIdentifier($dropIdx[1]);
            return ["DROP INDEX IF EXISTS \"{$idxName}\""];
        }

        // 4. ALTER TABLE <table> ...
        if (\preg_match('/^\s*ALTER\s+TABLE\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s+([\s\S]+)$/i', $statement, $alterMatch) === 1) {
            $tableName = self::sanitizeIdentifier($alterMatch[1]);
            if (!$this->tableExists($tableName)) {
                return [];
            }

            $clauses = self::splitTopLevelCommaClauses(\trim($alterMatch[2]));
            $sqliteStatements = [];

            foreach ($clauses as $clause) {
                $trimmed = \trim($clause);

                if (\preg_match(
                    '/^ADD\s+((?:UNIQUE|SPATIAL|FULLTEXT)\s+)?(?:KEY|INDEX)\s+(?:IF\s+NOT\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(([\s\S]+)\)$/i',
                    $trimmed,
                    $addKey,
                ) === 1) {
                    $modifier = \strtoupper(\trim($addKey[1]));
                    $uniqueKw = $modifier === 'UNIQUE' ? 'UNIQUE ' : '';
                    $idxName = self::sanitizeIdentifier($addKey[2]);
                    $cols = self::stripSqliteIndexLengths($addKey[3]);

                    if ($this->indexExists($tableName, $idxName)) {
                        continue;
                    }
                    if ($modifier === 'UNIQUE' && $this->hasDuplicateValuesForUniqueIndex($tableName, self::splitTopLevelCommaClauses($cols))) {
                        continue;
                    }

                    $sqliteStatements[] = "CREATE {$uniqueKw}INDEX IF NOT EXISTS \"{$idxName}\" ON \"{$tableName}\" ({$cols})";
                    continue;
                }

                if (\preg_match('/^DROP\s+(?:KEY|INDEX)\s+(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)$/i', $trimmed, $dropKey) === 1) {
                    $idxName = self::sanitizeIdentifier($dropKey[1]);
                    $sqliteStatements[] = "DROP INDEX IF EXISTS \"{$idxName}\"";
                    continue;
                }

                if (
                    \preg_match('/^ADD\s+(?:CONSTRAINT\s+[`"]?[a-zA-Z0-9_]+[`"]?\s+)?FOREIGN\s+KEY\b/i', $trimmed) === 1
                    || \preg_match('/^DROP\s+(?:FOREIGN\s+KEY|CONSTRAINT)\b/i', $trimmed) === 1
                ) {
                    // SQLite does not support ALTER TABLE ADD/DROP FOREIGN KEY post-creation
                    continue;
                }

                if (\preg_match(
                    '/^ADD\s+(?:COLUMN\s+)?(?:IF\s+NOT\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)\s+([\s\S]+)$/i',
                    $trimmed,
                    $addCol,
                ) === 1) {
                    $colName = self::sanitizeIdentifier($addCol[1]);
                    if ($this->columnExists($tableName, $colName)) {
                        continue;
                    }
                    $colDef = self::stripMysqlColumnAttributes($addCol[2]);
                    $sqliteStatements[] = "ALTER TABLE \"{$tableName}\" ADD COLUMN \"{$colName}\" {$colDef}";
                    continue;
                }

                if (\preg_match('/^DROP\s+(?:COLUMN\s+)?(?:IF\s+EXISTS\s+)?([`"]?[a-zA-Z0-9_]+[`"]?)$/i', $trimmed, $dropCol) === 1) {
                    $colName = self::sanitizeIdentifier($dropCol[1]);
                    if (!$this->columnExists($tableName, $colName)) {
                        continue;
                    }
                    $sqliteStatements[] = "ALTER TABLE \"{$tableName}\" DROP COLUMN \"{$colName}\"";
                    continue;
                }
            }

            return $sqliteStatements;
        }

        // 5. CREATE TABLE [IF NOT EXISTS] <table> (...)
        $parsedCreate = self::extractCreateTableParts($statement);
        if ($parsedCreate !== null) {
            [$tableName, $bodyContent] = $parsedCreate;
            if ($this->tableExists($tableName)) {
                return [];
            }

            $bodyItems = self::splitTopLevelCommaClauses($bodyContent);
            $keptDefs = [];
            $postIndexes = [];

            foreach ($bodyItems as $item) {
                $cleanItem = \trim($item);
                if (\preg_match('/^((?:UNIQUE|SPATIAL|FULLTEXT)\s+)?(?:KEY|INDEX)\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(([\s\S]+)\)$/i', $cleanItem, $inlineKey) === 1) {
                    $mod = \strtoupper(\trim($inlineKey[1]));
                    $uniqueKw = $mod === 'UNIQUE' ? 'UNIQUE ' : '';
                    $idxName = self::sanitizeIdentifier($inlineKey[2]);
                    $cols = self::stripSqliteIndexLengths($inlineKey[3]);
                    $postIndexes[] = "CREATE {$uniqueKw}INDEX IF NOT EXISTS \"{$idxName}\" ON \"{$tableName}\" ({$cols})";
                    continue;
                }

                $keptDefs[] = self::stripMysqlColumnAttributes($cleanItem);
            }

            $createSql = "CREATE TABLE IF NOT EXISTS \"{$tableName}\" (\n    " . \implode(",\n    ", $keptDefs) . "\n)";
            return [$createSql, ...$postIndexes];
        }

        // 6. DML (INSERT / UPDATE / DELETE)
        $adapted = \preg_replace(
            '/\bUUID_TO_BIN\s*\(\s*UUID\s*\(\s*\)(?:\s*,\s*\d+)?\s*\)/i',
            'randomblob(16)',
            $statement,
        ) ?? $statement;

        $adapted = \preg_replace_callback(
            '/\bINET6_ATON\s*\(\s*\'([^\']*)\'\s*\)/i',
            static function (array $m): string {
                $bin = \inet_pton($m[1]);
                return $bin !== false ? "X'" . \bin2hex($bin) . "'" : "X'7f000001'";
            },
            $adapted,
        ) ?? $adapted;

        $adapted = \preg_replace('/^\s*INSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $adapted, 1) ?? $adapted;

        if (
            $this->collisionFreeInserts
            && \preg_match('/^\s*INSERT\s+INTO\b/i', $adapted) === 1
            && \preg_match('/\bON\s+CONFLICT\b/i', $adapted) !== 1
        ) {
            $adapted = \preg_replace('/^\s*INSERT\s+INTO\b/i', 'INSERT OR IGNORE INTO', $adapted, 1) ?? $adapted;
        }

        return [$adapted];
    }

    /**
     * Extracts `[tableName, innerBody]` from a `CREATE TABLE` statement using quote-aware parenthesis matching.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function extractCreateTableParts(string $statement): ?array
    {
        if (\preg_match('/^\s*CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(/i', $statement, $m, \PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $tableName = self::sanitizeIdentifier($m[1][0]);
        $openParenPos = $m[0][1] + \strlen($m[0][0]) - 1;
        $len = \strlen($statement);
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        for ($i = $openParenPos; $i < $len; $i++) {
            $ch = $statement[$i];
            $next = $i + 1 < $len ? $statement[$i + 1] : '';

            if ($ch === "'" && !$inDouble && !$inBacktick) {
                if ($inSingle && $next === "'") {
                    $i++;
                    continue;
                }
                $escaped = $i > 0 && $statement[$i - 1] === '\\' && ($i < 2 || $statement[$i - 2] !== '\\');
                if (!$escaped) {
                    $inSingle = !$inSingle;
                }
            } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
                $escaped = $i > 0 && $statement[$i - 1] === '\\' && ($i < 2 || $statement[$i - 2] !== '\\');
                if (!$escaped) {
                    $inDouble = !$inDouble;
                }
            } elseif ($ch === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            } elseif (!$inSingle && !$inDouble && !$inBacktick) {
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $body = \substr($statement, $openParenPos + 1, $i - $openParenPos - 1);
                        return [$tableName, $body];
                    }
                }
            }
        }

        return null;
    }

    private static function stripMysqlColumnAttributes(string $definition): string
    {
        $adapted = \preg_replace(
            '/^([`"]?[a-zA-Z0-9_]+[`"]?)\s+(?:BIGINT|INT|INTEGER|MEDIUMINT|SMALLINT|TINYINT)(?:\(\d+\))?(?:\s+UNSIGNED)?(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT\s+PRIMARY\s+KEY\b/i',
            '$1 INTEGER PRIMARY KEY AUTOINCREMENT',
            $definition,
        ) ?? $definition;

        $adapted = \preg_replace('/\bpoint\b/i', 'BLOB', $adapted) ?? $adapted;
        $adapted = \preg_replace('/\bUNSIGNED\b/i', '', $adapted) ?? $adapted;
        $adapted = \preg_replace('/\s+CHARACTER\s+SET\s+[a-zA-Z0-9_]+/i', '', $adapted) ?? $adapted;
        $adapted = \preg_replace('/\s+COLLATE\s+[a-zA-Z0-9_]+/i', '', $adapted) ?? $adapted;
        $adapted = \preg_replace('/\s+COMMENT\s+\'(?:\'\'|\\\\\'|[^\'])*\'/i', '', $adapted) ?? $adapted;
        $adapted = \preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\(\d+\))?/i', '', $adapted) ?? $adapted;
        $adapted = \preg_replace('/\bCURRENT_TIMESTAMP\(\d+\)/i', 'CURRENT_TIMESTAMP', $adapted) ?? $adapted;
        $adapted = \preg_replace('/\bDATETIME\(\d+\)/i', 'DATETIME', $adapted) ?? $adapted;
        $adapted = \preg_replace(
            '/DEFAULT\s*\(\s*UUID_TO_BIN\s*\(\s*UUID\s*\(\s*\)(?:\s*,\s*\d+)?\s*\)\s*\)/i',
            'DEFAULT (randomblob(16))',
            $adapted,
        ) ?? $adapted;
        $adapted = \preg_replace(
            '/GENERATED\s+ALWAYS\s+AS\s*\(\s*unhex\s*\(\s*sha2\s*\(\s*([`"]?[a-zA-Z0-9_]+[`"]?)\s*,\s*\d+\s*\)\s*\)\s*\)\s*STORED/i',
            'GENERATED ALWAYS AS ($1) STORED',
            $adapted,
        ) ?? $adapted;

        return \trim($adapted);
    }

    private static function stripSqliteIndexLengths(string $columnsList): string
    {
        return \preg_replace('/([`"]?[a-zA-Z0-9_]+[`"]?)\s*\(\s*\d+\s*\)/', '$1', $columnsList) ?? $columnsList;
    }

    private static function unquoteIdentifier(string $identifier): string
    {
        return \trim($identifier, " \t\n\r\0\x0B`\"");
    }

    private static function sanitizeIdentifier(string $identifier): string
    {
        return \preg_replace('/[^a-zA-Z0-9_]/', '', self::unquoteIdentifier($identifier)) ?? '';
    }

    private static function extractColumnIdentifier(string $indexColumnSpec): string
    {
        $trimmed = \trim($indexColumnSpec);
        if (\preg_match('/^[`"]?([a-zA-Z0-9_]+)[`"]?/', $trimmed, $m) === 1) {
            return $m[1];
        }

        return '';
    }
}
