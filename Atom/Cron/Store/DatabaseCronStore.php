<?php

declare(strict_types=1);

namespace Atom\Cron\Store;

use Atom\Cron\Contract\CronStoreInterface;
use Atom\Cron\CronTaskRecord;
use Atom\DataBase\Database;
use Override;
use PDO;

/**
 * SQL PDO-backed `CronStoreInterface` supporting MySQL / MariaDB and SQLite
 * with `O(1)` streaming cursors (`Generator` + `try / finally` cursor cleanup)
 * and atomic SQL row-level lease locking.
 */
final class DatabaseCronStore implements CronStoreInterface
{
    private const string META_TICK_SENTINEL = '__atom_cron_meta_last_tick__';

    private string $safePrefix;
    private string $tableName;
    private bool $schemaEnsured = false;

    public function __construct(
        private readonly PDO $pdo,
        string $tableName = 'cron_tasks',
        string $prefix = '',
        private readonly bool $autoCreateTable = true,
    ) {
        $this->safePrefix = Database::sanitizePrefix($prefix);
        $safeTable = Database::sanitizePrefix($tableName);
        $this->tableName = $this->safePrefix . ($safeTable !== '' ? $safeTable : 'cron_tasks');
    }

    #[Override]
    public function getDriverName(): string
    {
        return 'database';
    }

    #[Override]
    public function upsertTask(CronTaskRecord $task): void
    {
        $this->ensureSchema();

        $payloadJson = \json_encode($task->payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}';
        $table = $this->quotedTable();

        if ($this->isSqlite()) {
            $sql = "
                INSERT INTO {$table} (
                    \"name\", \"handler\", \"payload\", \"interval_seconds\", \"enabled\", \"run_async\",
                    \"timeout_seconds\", \"last_run_at\", \"next_due_at\", \"last_duration_ms\",
                    \"run_count\", \"last_status\", \"last_error\"
                ) VALUES (
                    :name, :handler, :payload, :interval_seconds, :enabled, :run_async,
                    :timeout_seconds, :last_run_at, :next_due_at, :last_duration_ms,
                    :run_count, :last_status, :last_error
                )
                ON CONFLICT(\"name\") DO UPDATE SET
                    \"handler\" = excluded.\"handler\",
                    \"payload\" = excluded.\"payload\",
                    \"interval_seconds\" = excluded.\"interval_seconds\",
                    \"enabled\" = excluded.\"enabled\",
                    \"run_async\" = excluded.\"run_async\",
                    \"timeout_seconds\" = excluded.\"timeout_seconds\",
                    \"last_run_at\" = excluded.\"last_run_at\",
                    \"next_due_at\" = excluded.\"next_due_at\",
                    \"last_duration_ms\" = excluded.\"last_duration_ms\",
                    \"run_count\" = excluded.\"run_count\",
                    \"last_status\" = excluded.\"last_status\",
                    \"last_error\" = excluded.\"last_error\"
            ";
        } else {
            $sql = "
                INSERT INTO {$table} (
                    `name`, `handler`, `payload`, `interval_seconds`, `enabled`, `run_async`,
                    `timeout_seconds`, `last_run_at`, `next_due_at`, `last_duration_ms`,
                    `run_count`, `last_status`, `last_error`
                ) VALUES (
                    :name, :handler, :payload, :interval_seconds, :enabled, :run_async,
                    :timeout_seconds, :last_run_at, :next_due_at, :last_duration_ms,
                    :run_count, :last_status, :last_error
                )
                ON DUPLICATE KEY UPDATE
                    `handler` = VALUES(`handler`),
                    `payload` = VALUES(`payload`),
                    `interval_seconds` = VALUES(`interval_seconds`),
                    `enabled` = VALUES(`enabled`),
                    `run_async` = VALUES(`run_async`),
                    `timeout_seconds` = VALUES(`timeout_seconds`),
                    `last_run_at` = VALUES(`last_run_at`),
                    `next_due_at` = VALUES(`next_due_at`),
                    `last_duration_ms` = VALUES(`last_duration_ms`),
                    `run_count` = VALUES(`run_count`),
                    `last_status` = VALUES(`last_status`),
                    `last_error` = VALUES(`last_error`)
            ";
        }

        $stmt = $this->pdo->prepare($sql);
        try {
            $stmt->execute([
                'name' => $task->name,
                'handler' => $task->handler,
                'payload' => $payloadJson,
                'interval_seconds' => $task->intervalSeconds,
                'enabled' => $task->enabled ? 1 : 0,
                'run_async' => $task->runAsync ? 1 : 0,
                'timeout_seconds' => $task->timeoutSeconds,
                'last_run_at' => $task->lastRunAt,
                'next_due_at' => $task->nextDueAt,
                'last_duration_ms' => $task->lastDurationMs,
                'run_count' => $task->runCount,
                'last_status' => $task->lastStatus,
                'last_error' => $task->lastError,
            ]);
        } finally {
            $stmt->closeCursor();
        }
    }

    #[Override]
    public function getTask(string $name): ?CronTaskRecord
    {
        if ($name === self::META_TICK_SENTINEL) {
            return null;
        }

        $this->ensureSchema();
        $table = $this->quotedTable();
        $col = $this->isSqlite() ? '"name"' : '`name`';

        $stmt = $this->pdo->prepare("SELECT * FROM {$table} WHERE {$col} = :name LIMIT 1");
        $stmt->execute(['name' => $name]);
        try {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } finally {
            $stmt->closeCursor();
        }

        return \is_array($row) ? CronTaskRecord::fromArray($row) : null;
    }

    #[Override]
    public function listTasks(): iterable
    {
        $this->ensureSchema();
        $table = $this->quotedTable();
        $colName = $this->isSqlite() ? '"name"' : '`name`';
        $colId = $this->isSqlite() ? '"id"' : '`id`';

        $stmt = $this->pdo->prepare("SELECT * FROM {$table} WHERE {$colName} != :sentinel ORDER BY {$colId} ASC");
        $stmt->execute(['sentinel' => self::META_TICK_SENTINEL]);
        try {
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (\is_array($row)) {
                    yield CronTaskRecord::fromArray($row);
                }
            }
        } finally {
            $stmt->closeCursor();
        }
    }

    #[Override]
    public function deleteTask(string $name): bool
    {
        $this->ensureSchema();
        $table = $this->quotedTable();
        $col = $this->isSqlite() ? '"name"' : '`name`';

        $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE {$col} = :name");
        $stmt->execute(['name' => $name]);
        try {
            $deleted = $stmt->rowCount() > 0;
        } finally {
            $stmt->closeCursor();
        }

        return $deleted;
    }

    #[Override]
    public function markExecuted(
        string $name,
        int $executedAtEpoch,
        int $nextDueEpoch,
        int $durationMs,
        bool $succeeded,
        ?string $errorMessage = null,
    ): void {
        $this->ensureSchema();
        $table = $this->quotedTable();

        $sql = $this->isSqlite()
            ? "UPDATE {$table}
               SET \"last_run_at\" = :last_run,
                   \"next_due_at\" = :next_due,
                   \"last_duration_ms\" = :dur,
                   \"run_count\" = \"run_count\" + 1,
                   \"last_status\" = :status,
                   \"last_error\" = :err
               WHERE \"name\" = :name"
            : "UPDATE {$table}
               SET `last_run_at` = :last_run,
                   `next_due_at` = :next_due,
                   `last_duration_ms` = :dur,
                   `run_count` = `run_count` + 1,
                   `last_status` = :status,
                   `last_error` = :err
               WHERE `name` = :name";

        $stmt = $this->pdo->prepare($sql);
        try {
            $stmt->execute([
                'last_run' => $executedAtEpoch,
                'next_due' => $nextDueEpoch,
                'dur' => \max(0, $durationMs),
                'status' => $succeeded ? 'ok' : 'failed',
                'err' => $succeeded ? null : ($errorMessage !== null ? \substr($errorMessage, 0, 512) : null),
                'name' => $name,
            ]);
        } finally {
            $stmt->closeCursor();
        }
    }

    #[Override]
    public function acquireLock(string $taskName, string $ownerId, int $nowEpoch, int $ttlSeconds): bool
    {
        $this->ensureSchema();
        $table = $this->quotedTable();
        $expiresAt = $nowEpoch + \clamp($ttlSeconds, 1, 86_400);

        $sql = $this->isSqlite()
            ? "UPDATE {$table}
               SET \"locked_until\" = :expires, \"lock_owner\" = :owner
               WHERE \"name\" = :name AND (\"locked_until\" <= :now OR \"lock_owner\" = :owner)"
            : "UPDATE {$table}
               SET `locked_until` = :expires, `lock_owner` = :owner
               WHERE `name` = :name AND (`locked_until` <= :now OR `lock_owner` = :owner)";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'expires' => $expiresAt,
            'owner' => $ownerId,
            'name' => $taskName,
            'now' => $nowEpoch,
        ]);
        try {
            $acquired = $stmt->rowCount() > 0;
        } finally {
            $stmt->closeCursor();
        }

        return $acquired;
    }

    #[Override]
    public function releaseLock(string $taskName, string $ownerId): void
    {
        $this->ensureSchema();
        $table = $this->quotedTable();

        $sql = $this->isSqlite()
            ? "UPDATE {$table} SET \"locked_until\" = 0, \"lock_owner\" = NULL WHERE \"name\" = :name AND \"lock_owner\" = :owner"
            : "UPDATE {$table} SET `locked_until` = 0, `lock_owner` = NULL WHERE `name` = :name AND `lock_owner` = :owner";

        $stmt = $this->pdo->prepare($sql);
        try {
            $stmt->execute(['name' => $taskName, 'owner' => $ownerId]);
        } finally {
            $stmt->closeCursor();
        }
    }

    #[Override]
    public function getLastSchedulerTick(): ?int
    {
        $this->ensureSchema();
        $table = $this->quotedTable();
        $colRun = $this->isSqlite() ? '"last_run_at"' : '`last_run_at`';
        $colName = $this->isSqlite() ? '"name"' : '`name`';

        $stmt = $this->pdo->prepare("SELECT {$colRun} FROM {$table} WHERE {$colName} = :sentinel LIMIT 1");
        $stmt->execute(['sentinel' => self::META_TICK_SENTINEL]);
        try {
            $val = $stmt->fetchColumn();
        } finally {
            $stmt->closeCursor();
        }

        if ($val === false) {
            return null;
        }

        $intVal = (int) $val;
        return $intVal > 0 ? $intVal : null;
    }

    #[Override]
    public function setLastSchedulerTick(int $epochSeconds): void
    {
        $sentinel = new CronTaskRecord(
            name: self::META_TICK_SENTINEL,
            handler: 'noop',
            intervalSeconds: 1,
            payload: [],
            enabled: false,
            runAsync: false,
            timeoutSeconds: 1,
            lastRunAt: $epochSeconds,
            nextDueAt: 0,
            lastStatus: 'meta',
        );
        $this->upsertTask($sentinel);
    }

    public function ensureSchema(): void
    {
        if ($this->schemaEnsured || !$this->autoCreateTable) {
            return;
        }

        $table = $this->quotedTable();
        if ($this->isSqlite()) {
            $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS {$table} (
                    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                    \"name\" TEXT NOT NULL UNIQUE,
                    \"handler\" TEXT NOT NULL,
                    \"payload\" TEXT DEFAULT NULL,
                    \"interval_seconds\" INTEGER NOT NULL,
                    \"enabled\" INTEGER NOT NULL DEFAULT 1,
                    \"run_async\" INTEGER NOT NULL DEFAULT 1,
                    \"timeout_seconds\" INTEGER NOT NULL DEFAULT 120,
                    \"last_run_at\" INTEGER NOT NULL DEFAULT 0,
                    \"next_due_at\" INTEGER NOT NULL DEFAULT 0,
                    \"last_duration_ms\" INTEGER NOT NULL DEFAULT 0,
                    \"run_count\" INTEGER NOT NULL DEFAULT 0,
                    \"last_status\" TEXT NOT NULL DEFAULT 'pending',
                    \"last_error\" TEXT DEFAULT NULL,
                    \"locked_until\" INTEGER NOT NULL DEFAULT 0,
                    \"lock_owner\" TEXT DEFAULT NULL,
                    \"updated_at\" TEXT DEFAULT CURRENT_TIMESTAMP,
                    \"created_at\" TEXT DEFAULT CURRENT_TIMESTAMP
                )
            ");
        } else {
            $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS {$table} (
                    `id` int UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `name` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
                    `handler` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
                    `payload` json DEFAULT NULL,
                    `interval_seconds` int UNSIGNED NOT NULL,
                    `enabled` tinyint UNSIGNED NOT NULL DEFAULT '1',
                    `run_async` tinyint UNSIGNED NOT NULL DEFAULT '1',
                    `timeout_seconds` int UNSIGNED NOT NULL DEFAULT '120',
                    `last_run_at` bigint UNSIGNED NOT NULL DEFAULT '0',
                    `next_due_at` bigint UNSIGNED NOT NULL DEFAULT '0',
                    `last_duration_ms` int UNSIGNED NOT NULL DEFAULT '0',
                    `run_count` bigint UNSIGNED NOT NULL DEFAULT '0',
                    `last_status` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
                    `last_error` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL,
                    `locked_until` bigint UNSIGNED NOT NULL DEFAULT '0',
                    `lock_owner` varchar(120) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                    `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                    `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    UNIQUE KEY `{$this->safePrefix}uniq_cron_tasks_name` (`name`),
                    KEY `{$this->safePrefix}idx_cron_tasks_enabled_due` (`enabled`, `next_due_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
            ");
        }

        $this->schemaEnsured = true;
    }

    private function quotedTable(): string
    {
        return $this->isSqlite() ? "\"{$this->tableName}\"" : "`{$this->tableName}`";
    }

    private function isSqlite(): bool
    {
        return \strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }
}
