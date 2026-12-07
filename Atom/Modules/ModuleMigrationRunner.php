<?php

declare(strict_types=1);

namespace Atom\Modules;

use PDO;
use ReflectionClass;
use RuntimeException;

/**
 * Executes and rolls back SQL (`up`/`down`) and PHP migrations located inside
 * `Atom/Modules/<ModuleName>/migration` (or `migrations`).
 */
final readonly class ModuleMigrationRunner
{
    private string $safePrefix;
    private string $modulesBaseDir;
    private string $domainUri;
    private string $serverAddress;

    public function __construct(
        private PDO $pdo,
        string $tablePrefix = '',
        ?string $modulesBaseDir = null,
        string $domainUri = 'http://localhost',
        string $serverAddress = '127.0.0.1',
    ) {
        $this->safePrefix = \preg_replace('/[^a-zA-Z0-9_]/', '', $tablePrefix) ?? '';
        $this->modulesBaseDir = $modulesBaseDir !== null
            ? \rtrim($modulesBaseDir, '/\\')
            : __DIR__;
        $this->domainUri = $domainUri;
        $trimmedIp = \trim($serverAddress);
        $this->serverAddress = \filter_var($trimmedIp, \FILTER_VALIDATE_IP) !== false ? $trimmedIp : '127.0.0.1';
    }

    public function tableName(): string
    {
        return $this->safePrefix . 'module_migrations';
    }

    /**
     * Ensures the module migrations tracking table exists (compatible with MySQL/MariaDB and SQLite).
     */
    public function ensureMigrationsTable(): void
    {
        $table = $this->tableName();

        if ($this->isSqlite()) {
            $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS \"{$table}\" (
                    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                    \"module\" TEXT NOT NULL,
                    \"migration\" TEXT NOT NULL,
                    \"migration_hash\" TEXT NOT NULL,
                    \"applied_at\" TEXT NOT NULL,
                    UNIQUE(\"module\", \"migration\")
                )
            ");
            return;
        }

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `{$table}` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `module` VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `migration` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `migration_hash` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `applied_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                UNIQUE KEY `uniq_module_migration` (`module`, `migration`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
        ");
    }

    /**
     * Applies pending migrations (`up`) for a specific module or all modules in `$modulesBaseDir`.
     *
     * @param callable(int $current, int $total, string $label): void|null $onProgress
     * @return list<string> List of applied `"Module:migration"` identifiers
     */
    public function migrateUp(?string $moduleName = null, ?int $steps = null, ?callable $onProgress = null): array
    {
        $this->ensureMigrationsTable();
        $modules = $moduleName !== null ? [$this->sanitizeModuleName($moduleName)] : $this->discoverModulesWithMigrations();

        $pendingQueue = [];
        foreach ($modules as $mod) {
            $available = $this->discoverModuleMigrations($mod);
            $applied = $this->getAppliedMap($mod);

            foreach ($available as $name => $spec) {
                if (!isset($applied[$name])) {
                    $pendingQueue[] = [$mod, $name, $spec];
                }
            }
        }

        if ($steps !== null) {
            $maxSteps = \clamp($steps, 1, 100_000);
            $pendingQueue = \array_slice($pendingQueue, 0, $maxSteps);
        }

        $total = \count($pendingQueue);
        $appliedLabels = [];

        foreach ($pendingQueue as $idx => [$mod, $name, $spec]) {
            $label = "{$mod}:{$name}";
            $this->executeUp($mod, $name, $spec);
            $this->recordApplied($mod, $name, $spec['hash']);
            $appliedLabels[] = $label;

            if ($onProgress !== null) {
                $onProgress($idx + 1, $total, $label);
            }
        }

        return $appliedLabels;
    }

    /**
     * Rolls back applied migrations (`down`) in reverse chronological order for a module (or all modules).
     *
     * @param callable(int $current, int $total, string $label): void|null $onProgress
     * @return list<string> List of downgraded `"Module:migration"` identifiers
     */
    public function migrateDown(?string $moduleName = null, int $steps = 1, ?callable $onProgress = null): array
    {
        $this->ensureMigrationsTable();
        $safeSteps = \clamp($steps, 1, 100_000);

        $appliedRows = $this->fetchAppliedHistoryDesc($moduleName !== null ? $this->sanitizeModuleName($moduleName) : null);
        $toRollback = \array_slice($appliedRows, 0, $safeSteps);

        $total = \count($toRollback);
        $rolledBack = [];

        foreach ($toRollback as $idx => $row) {
            $mod = $row['module'];
            $name = $row['migration'];
            $available = $this->discoverModuleMigrations($mod);
            $label = "{$mod}:{$name}";

            if (!isset($available[$name])) {
                throw new RuntimeException("Cannot downgrade missing migration definition '{$label}'.");
            }

            $this->executeDown($mod, $name, $available[$name]);
            $this->deleteAppliedRecord($mod, $name);
            $rolledBack[] = $label;

            if ($onProgress !== null) {
                $onProgress($idx + 1, $total, $label);
            }
        }

        return $rolledBack;
    }

    /**
     * Rolls back an explicit ordered list of `"Module:migration"` identifiers (used by `Atom\Updater\UpdateManager`
     * to surgically downgrade module migrations applied during a specific update).
     *
     * @param list<string> $moduleMigrationLabels
     * @param callable(int $current, int $total, string $label): void|null $onProgress
     * @return list<string>
     */
    public function rollbackSpecificMigrations(array $moduleMigrationLabels, ?callable $onProgress = null): array
    {
        $this->ensureMigrationsTable();
        if ($moduleMigrationLabels === []) {
            return [];
        }

        $total = \count($moduleMigrationLabels);
        $rolledBack = [];

        foreach ($moduleMigrationLabels as $idx => $rawLabel) {
            if (!\str_contains($rawLabel, ':')) {
                continue;
            }

            [$modRaw, $migName] = \explode(':', $rawLabel, 2);
            $mod = $this->sanitizeModuleName($modRaw);
            $applied = $this->getAppliedMap($mod);
            if (!isset($applied[$migName])) {
                continue;
            }

            $available = $this->discoverModuleMigrations($mod);
            $label = "{$mod}:{$migName}";
            if (!isset($available[$migName])) {
                throw new RuntimeException("Cannot downgrade missing migration definition '{$label}'.");
            }

            $this->executeDown($mod, $migName, $available[$migName]);
            $this->deleteAppliedRecord($mod, $migName);
            $rolledBack[] = $label;

            if ($onProgress !== null) {
                $onProgress($idx + 1, $total, $label);
            }
        }

        return $rolledBack;
    }

    /**
     * Returns all currently applied `"Module:migration"` identifiers in chronological order.
     *
     * @return list<string>
     */
    public function listAppliedMigrations(?string $moduleName = null): array
    {
        $this->ensureMigrationsTable();
        $desc = $this->fetchAppliedHistoryDesc($moduleName !== null ? $this->sanitizeModuleName($moduleName) : null);
        $asc = \array_reverse($desc);

        return \array_map(
            static fn(array $r): string => $r['module'] . ':' . $r['migration'],
            $asc,
        );
    }

    /**
     * Returns migration status rows for one module or all discovered modules.
     *
     * @return list<array{module: string, migration: string, applied: bool, applied_at: ?string}>
     */
    public function status(?string $moduleName = null): array
    {
        $this->ensureMigrationsTable();
        $modules = $moduleName !== null ? [$this->sanitizeModuleName($moduleName)] : $this->discoverModulesWithMigrations();
        $rows = [];

        foreach ($modules as $mod) {
            $available = $this->discoverModuleMigrations($mod);
            $applied = $this->getAppliedMap($mod);

            foreach (\array_keys($available) as $name) {
                $rows[] = [
                    'module' => $mod,
                    'migration' => $name,
                    'applied' => isset($applied[$name]),
                    'applied_at' => $applied[$name] ?? null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Discovers migration definitions inside `<ModuleDir>/migration` (or `migrations`).
     *
     * Supported files:
     * - `<name>.up.sql` + optional `<name>.down.sql`
     * - `<name>.sql` (with optional `-- @up` / `-- @down` markers)
     * - `<name>.php` (class with `up(PDO)` / `down(PDO)` methods)
     *
     * @return array<string, array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string}>
     */
    public function discoverModuleMigrations(string $moduleName): array
    {
        $safeModule = $this->sanitizeModuleName($moduleName);
        $migrationDir = $this->resolveMigrationDirectory($safeModule);
        if ($migrationDir === null) {
            return [];
        }

        $entries = \scandir($migrationDir);
        if ($entries === false) {
            return [];
        }

        /** @var array<string, array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string}> $migrations */
        $migrations = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = $migrationDir . \DIRECTORY_SEPARATOR . $entry;
            if (!\is_file($fullPath)) {
                continue;
            }

            if (\str_ends_with($entry, '.up.sql')) {
                $baseName = \substr($entry, 0, -7);
                $sql = $this->readFileStrict($fullPath);
                $existing = $migrations[$baseName] ?? ['upSql' => null, 'downSql' => null, 'phpFile' => null, 'hash' => ''];
                $existing['upSql'] = $sql;
                $existing['hash'] = \hash('sha256', $sql . '|' . ($existing['downSql'] ?? ''));
                $migrations[$baseName] = $existing;
                continue;
            }

            if (\str_ends_with($entry, '.down.sql')) {
                $baseName = \substr($entry, 0, -9);
                $sql = $this->readFileStrict($fullPath);
                $existing = $migrations[$baseName] ?? ['upSql' => null, 'downSql' => null, 'phpFile' => null, 'hash' => ''];
                $existing['downSql'] = $sql;
                $existing['hash'] = \hash('sha256', ($existing['upSql'] ?? '') . '|' . $sql);
                $migrations[$baseName] = $existing;
                continue;
            }

            if (\str_ends_with($entry, '.sql')) {
                $baseName = \pathinfo($entry, \PATHINFO_FILENAME);
                $rawSql = $this->readFileStrict($fullPath);
                [$upSql, $downSql] = $this->parseCombinedSql($rawSql);
                $migrations[$baseName] = [
                    'upSql' => $upSql,
                    'downSql' => $downSql,
                    'phpFile' => null,
                    'hash' => \hash('sha256', $rawSql),
                ];
                continue;
            }

            if (\str_ends_with($entry, '.php')) {
                $baseName = \pathinfo($entry, \PATHINFO_FILENAME);
                $rawPhp = $this->readFileStrict($fullPath);
                $migrations[$baseName] = [
                    'upSql' => null,
                    'downSql' => null,
                    'phpFile' => $fullPath,
                    'hash' => \hash('sha256', $rawPhp),
                ];
            }
        }

        \ksort($migrations, \SORT_NATURAL);
        return $migrations;
    }

    public function resolveMigrationDirectory(string $moduleName): ?string
    {
        $safeModule = $this->sanitizeModuleName($moduleName);
        $base = $this->modulesBaseDir . \DIRECTORY_SEPARATOR . $safeModule . \DIRECTORY_SEPARATOR;

        if (\is_dir($base . 'migration')) {
            return $base . 'migration';
        }

        if (\is_dir($base . 'migrations')) {
            return $base . 'migrations';
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function discoverModulesWithMigrations(): array
    {
        if (!\is_dir($this->modulesBaseDir)) {
            return [];
        }

        $entries = \scandir($this->modulesBaseDir);
        if ($entries === false) {
            return [];
        }

        $modules = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $this->modulesBaseDir . \DIRECTORY_SEPARATOR . $entry;
            if (\is_dir($full) && \preg_match('/^[a-zA-Z0-9_\-]+$/', $entry) === 1 && $this->resolveMigrationDirectory($entry) !== null) {
                $modules[] = $entry;
            }
        }

        \sort($modules, \SORT_NATURAL);
        return $modules;
    }

    /**
     * @param array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string} $spec
     */
    private function executeUp(string $moduleName, string $migrationName, array $spec): void
    {
        if ($spec['phpFile'] !== null) {
            $instance = $this->instantiatePhpMigration($spec['phpFile']);
            if (!\method_exists($instance, 'up')) {
                throw new RuntimeException("Module migration '{$moduleName}:{$migrationName}' is missing an up() method.");
            }
            $instance->up($this->pdo);
            return;
        }

        if ($spec['upSql'] === null || \trim($spec['upSql']) === '') {
            throw new RuntimeException("Module migration '{$moduleName}:{$migrationName}' has no UP SQL statements.");
        }

        $this->executeSqlBatch($this->adaptSql($spec['upSql'], $moduleName));
    }

    /**
     * @param array{upSql: ?string, downSql: ?string, phpFile: ?string, hash: string} $spec
     */
    private function executeDown(string $moduleName, string $migrationName, array $spec): void
    {
        if ($spec['phpFile'] !== null) {
            $instance = $this->instantiatePhpMigration($spec['phpFile']);
            if (!\method_exists($instance, 'down')) {
                throw new RuntimeException("Module migration '{$moduleName}:{$migrationName}' does not define a down() method for downgrade.");
            }
            $instance->down($this->pdo);
            return;
        }

        if ($spec['downSql'] === null || \trim($spec['downSql']) === '') {
            throw new RuntimeException("Module migration '{$moduleName}:{$migrationName}' does not have downgrade SQL (.down.sql or -- @down).");
        }

        $this->executeSqlBatch($this->adaptSql($spec['downSql'], $moduleName));
    }

    private function executeSqlBatch(string $sqlBatch): void
    {
        $statements = \preg_split('/;\s*(?:\r?\n|$)/', \trim($sqlBatch)) ?: [];
        $isSqlite = $this->isSqlite();

        foreach ($statements as $statement) {
            $trimmed = \trim($statement);
            if ($trimmed === '') {
                continue;
            }

            if ($isSqlite) {
                foreach ($this->adaptStatementsForSqlite($trimmed) as $sqliteStmt) {
                    if ($sqliteStmt !== '') {
                        $this->pdo->exec($sqliteStmt);
                    }
                }
                continue;
            }

            $mysqlStmt = $this->adaptStatementForMysql($trimmed);
            if ($mysqlStmt !== null && $mysqlStmt !== '') {
                $this->pdo->exec($mysqlStmt);
            }
        }
    }

    /**
     * Translates MySQL 8.4+ DDL/DML constructs into equivalent SQLite statements when running
     * module migrations against in-memory or local SQLite databases.
     *
     * @return list<string>
     */
    private function adaptStatementsForSqlite(string $statement): array
    {
        if (\preg_match('/^\s*ALTER\s+TABLE\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s+([\s\S]+)$/i', $statement, $alterMatch) === 1) {
            $tableName = $alterMatch[1];
            $clausesBody = \trim($alterMatch[2]);

            if (\preg_match('/^\s*(?:ADD\s+(?:UNIQUE\s+)?KEY|DROP\s+KEY)\b/i', $clausesBody) === 1) {
                $converted = [];
                $parts = \preg_split('/,\s*(?=(?:ADD\s+(?:UNIQUE\s+)?KEY|DROP\s+KEY)\b)/i', $clausesBody) ?: [];
                foreach ($parts as $part) {
                    $cleanPart = \trim($part);
                    if (\preg_match('/^ADD\s+(UNIQUE\s+)?KEY\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s*\(([^()]+)\)$/i', $cleanPart, $addKeyMatch) === 1) {
                        $uniqueKw = \trim($addKeyMatch[1]) !== '' ? 'UNIQUE ' : '';
                        $idxName = $addKeyMatch[2];
                        $cols = $addKeyMatch[3];
                        $converted[] = "CREATE {$uniqueKw}INDEX IF NOT EXISTS \"{$idxName}\" ON \"{$tableName}\" ({$cols})";
                    } elseif (\preg_match('/^DROP\s+KEY\s+[`"]?([a-zA-Z0-9_]+)[`"]?$/i', $cleanPart, $dropKeyMatch) === 1) {
                        $idxName = $dropKeyMatch[1];
                        $converted[] = "DROP INDEX IF EXISTS \"{$idxName}\"";
                    }
                }

                if ($converted !== []) {
                    return $converted;
                }
            }
        }

        $postStatements = [];
        $adapted = $statement;

        if (\preg_match('/^\s*CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s*\(/i', $adapted, $createMatch) === 1) {
            $tableName = $createMatch[1];

            $adapted = \preg_replace_callback(
                '/,\s*KEY\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s*\(([^()]+)\)/i',
                static function (array $m) use ($tableName, &$postStatements): string {
                    $idxName = $m[1];
                    $cols = $m[2];
                    $postStatements[] = "CREATE INDEX IF NOT EXISTS \"{$idxName}\" ON \"{$tableName}\" ({$cols})";
                    return '';
                },
                $adapted,
            ) ?? $adapted;

            $adapted = \preg_replace(
                '/UNIQUE\s+KEY\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s*\(([^()]+)\)/i',
                'CONSTRAINT "$1" UNIQUE ($2)',
                $adapted,
            ) ?? $adapted;

            $adapted = \preg_replace(
                '/([`"]?[a-zA-Z0-9_]+[`"]?)\s+(?:BIGINT|INT|INTEGER|MEDIUMINT|SMALLINT)(?:\s+UNSIGNED)?(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT\s+PRIMARY\s+KEY/i',
                '$1 INTEGER PRIMARY KEY AUTOINCREMENT',
                $adapted,
            ) ?? $adapted;

            $adapted = \preg_replace('/\bUNSIGNED\b/i', '', $adapted) ?? $adapted;
            $adapted = \preg_replace('/\s+CHARACTER\s+SET\s+[a-zA-Z0-9_]+/i', '', $adapted) ?? $adapted;
            $adapted = \preg_replace('/\s+COLLATE\s+[a-zA-Z0-9_]+/i', '', $adapted) ?? $adapted;
            $adapted = \preg_replace('/\s+COMMENT\s+\'(?:\'\'|[^\'])*\'/i', '', $adapted) ?? $adapted;
            $adapted = \preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\(\d+\))?/i', '', $adapted) ?? $adapted;
            $adapted = \preg_replace('/\bCURRENT_TIMESTAMP\(\d+\)/i', 'CURRENT_TIMESTAMP', $adapted) ?? $adapted;
            $adapted = \preg_replace('/\bDATETIME\(\d+\)/i', 'DATETIME', $adapted) ?? $adapted;
            $adapted = \preg_replace(
                '/DEFAULT\s*\(\s*UUID_TO_BIN\s*\(\s*UUID\s*\(\s*\)(?:\s*,\s*\d+)?\s*\)\s*\)/i',
                'DEFAULT (randomblob(16))',
                $adapted,
            ) ?? $adapted;
            $adapted = \preg_replace('/\)\s*ENGINE\s*=\s*[a-zA-Z0-9_]+[\s\S]*$/i', ')', $adapted) ?? $adapted;
        } else {
            $adapted = \preg_replace(
                '/\bUUID_TO_BIN\s*\(\s*UUID\s*\(\s*\)(?:\s*,\s*\d+)?\s*\)/i',
                'randomblob(16)',
                $adapted,
            ) ?? $adapted;
        }

        return [\trim($adapted), ...$postStatements];
    }

    /**
     * Normalizes portable/SQLite DDL constructs when executing against MySQL 8.4+ / MariaDB.
     */
    private function adaptStatementForMysql(string $statement): ?string
    {
        if (\preg_match(
            '/^\s*CREATE\s+(UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s+ON\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s*\(([\s\S]+)\)\s*$/i',
            $statement,
            $idxMatch,
        ) === 1) {
            $uniqueKw = \trim($idxMatch[1]) !== '' ? 'UNIQUE ' : '';
            $idxName = $idxMatch[2];
            $tableName = $idxMatch[3];
            $cols = $idxMatch[4];

            if ($this->mysqlIndexExists($tableName, $idxName)) {
                return null;
            }

            return "CREATE {$uniqueKw}INDEX `{$idxName}` ON `{$tableName}` ({$cols})";
        }

        if (\preg_match(
            '/^\s*DROP\s+INDEX\s+IF\s+EXISTS\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s+ON\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s*$/i',
            $statement,
            $dropMatch,
        ) === 1) {
            $idxName = $dropMatch[1];
            $tableName = $dropMatch[2];

            if (!$this->mysqlIndexExists($tableName, $idxName)) {
                return null;
            }

            return "DROP INDEX `{$idxName}` ON `{$tableName}`";
        }

        return \preg_replace(
            '/\bINTEGER\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i',
            'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            $statement,
        ) ?? $statement;
    }

    private function mysqlIndexExists(string $tableName, string $indexName): bool
    {
        $stmt = $this->pdo->prepare('
            SELECT COUNT(*)
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND INDEX_NAME = :idx
        ');
        $stmt->execute([
            'table' => $tableName,
            'idx' => $indexName,
        ]);

        try {
            return (int) $stmt->fetchColumn() > 0;
        } finally {
            $stmt->closeCursor();
        }
    }

    private function isSqlite(): bool
    {
        return \strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }

    private function adaptSql(string $sql, string $moduleName): string
    {
        return \str_replace(
            [
                '{{prefix}}',
                '{{module}}',
                '{{datetimeutcsql}}',
                '{{domain}}',
                '{{hostname}}',
                '{{osname}}',
                '{{osversion}}',
                '{{osip}}',
            ],
            [
                $this->safePrefix,
                \strtolower($moduleName),
                \gmdate('Y-m-d H:i:s'),
                $this->domainUri,
                (string) (\gethostname() ?: 'localhost'),
                \php_uname('s'),
                \php_uname('r'),
                $this->serverAddress,
            ],
            $sql,
        );
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function parseCombinedSql(string $rawSql): array
    {
        if (\preg_match('/^\s*--\s*@down\b/im', $rawSql, $downMatch, \PREG_OFFSET_CAPTURE) === 1) {
            $downOffset = $downMatch[0][1];
            $upPart = \substr($rawSql, 0, $downOffset);
            $downPart = \substr($rawSql, $downOffset + \strlen($downMatch[0][0]));
            $upClean = \preg_replace('/^\s*--\s*@up\b[^\r\n]*\r?\n?/im', '', $upPart) ?? $upPart;

            return [\trim($upClean), \trim($downPart)];
        }

        $upOnly = \preg_replace('/^\s*--\s*@up\b[^\r\n]*\r?\n?/im', '', $rawSql) ?? $rawSql;
        return [\trim($upOnly), null];
    }

    private function instantiatePhpMigration(string $filePath): object
    {
        $returned = require $filePath;
        if (\is_object($returned)) {
            return $returned;
        }

        $className = \pathinfo($filePath, \PATHINFO_FILENAME);
        if (\class_exists($className)) {
            $ref = new ReflectionClass($className);
            return $ref->newInstance();
        }

        throw new RuntimeException("Unable to resolve migration class or anonymous object from '{$filePath}'.");
    }

    /**
     * @return array<string, string>
     */
    private function getAppliedMap(string $moduleName): array
    {
        $table = $this->tableName();
        $stmt = $this->pdo->prepare("SELECT migration, applied_at FROM {$table} WHERE module = :module ORDER BY id ASC");
        $stmt->execute(['module' => $moduleName]);

        $map = [];
        try {
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (\is_array($row) && isset($row['migration'])) {
                    $map[(string) $row['migration']] = (string) ($row['applied_at'] ?? '');
                }
            }
        } finally {
            $stmt->closeCursor();
        }

        return $map;
    }

    /**
     * @return list<array{module: string, migration: string}>
     */
    private function fetchAppliedHistoryDesc(?string $moduleName): array
    {
        $table = $this->tableName();
        if ($moduleName !== null) {
            $stmt = $this->pdo->prepare("SELECT module, migration FROM {$table} WHERE module = :module ORDER BY id DESC");
            $stmt->execute(['module' => $moduleName]);
        } else {
            $stmt = $this->pdo->prepare("SELECT module, migration FROM {$table} ORDER BY id DESC");
            $stmt->execute();
        }

        $rows = [];
        try {
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (\is_array($row) && isset($row['module'], $row['migration'])) {
                    $rows[] = [
                        'module' => (string) $row['module'],
                        'migration' => (string) $row['migration'],
                    ];
                }
            }
        } finally {
            $stmt->closeCursor();
        }

        return $rows;
    }

    private function recordApplied(string $moduleName, string $migrationName, string $hash): void
    {
        $table = $this->tableName();
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$table} (module, migration, migration_hash, applied_at) VALUES (:module, :migration, :hash, :applied_at)"
        );
        $stmt->execute([
            'module' => $moduleName,
            'migration' => $migrationName,
            'hash' => $hash,
            'applied_at' => \gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function deleteAppliedRecord(string $moduleName, string $migrationName): void
    {
        $table = $this->tableName();
        $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE module = :module AND migration = :migration");
        $stmt->execute([
            'module' => $moduleName,
            'migration' => $migrationName,
        ]);
    }

    private function readFileStrict(string $path): string
    {
        $contents = \file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Failed to read migration file: {$path}");
        }

        return $contents;
    }

    private function sanitizeModuleName(string $moduleName): string
    {
        $safe = \preg_replace('/[^a-zA-Z0-9_\-]/', '', \trim($moduleName)) ?? '';
        if ($safe === '' || $safe !== \trim($moduleName)) {
            throw new RuntimeException("Invalid module name '{$moduleName}'.");
        }

        return $safe;
    }
}
