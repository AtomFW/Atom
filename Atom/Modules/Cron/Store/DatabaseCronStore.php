<?php

declare(strict_types=1);

namespace Atom\Modules\Cron\Store;

use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\ColumnKind;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\ServerColumn;
use Atom\DataBase\Schema\TableDefinition;
use Atom\Modules\Cron\Contract\CronStoreInterface;
use Atom\Modules\Cron\CronTaskRecord;
use Atom\Uuid\Uuid;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Override;
use PDO;

/**
 * Cron tasks kept in a database table, with `O(1)` streaming reads and atomic row-level lease locking.
 * Works on every database supported by Doctrine DBAL.
 */
final class DatabaseCronStore implements CronStoreInterface
{
    private const string META_TICK_SENTINEL = '__atom_cron_meta_last_tick__';
    private const array TYPES = ['last_server_uuid' => 'binary'];

    private readonly Database $database;

    private readonly string $tableName;

    private bool $schemaEnsured = false;

    public function __construct(
        PDO|Database $pdo,
        string $tableName = 'cron_tasks',
        string $prefix = '',
        private readonly bool $autoCreateTable = true,
    ) {
        $safeTable = Database::sanitizePrefix($tableName);
        $this->tableName = $safeTable !== '' ? $safeTable : 'cron_tasks';
        $this->database = ($pdo instanceof PDO ? Database::fromExistingPdo($pdo) : $pdo)->withPrefix($prefix);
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

        $this->database->upsertRow($this->tableName, [
            'name' => $task->name,
            'handler' => $task->handler,
            'payload' => \json_encode($task->payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}',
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
            'last_server_uuid' => self::binaryUuid($task->lastServer),
            'updated_at' => self::now(),
        ], ['name'], types: self::TYPES);
    }

    #[Override]
    public function getTask(string $name): ?CronTaskRecord
    {
        if ($name === self::META_TICK_SENTINEL) {
            return null;
        }

        $this->ensureSchema();
        $row = $this->database->fetchRow($this->tableName, ['name' => $name]);

        return $row !== null ? self::record($row) : null;
    }

    #[Override]
    public function listTasks(): iterable
    {
        $this->ensureSchema();

        foreach ($this->database->streamTable($this->tableName, orderBy: 'id') as $row) {
            if (($row['name'] ?? null) !== self::META_TICK_SENTINEL) {
                yield self::record($row);
            }
        }
    }

    #[Override]
    public function deleteTask(string $name): bool
    {
        $this->ensureSchema();

        return $this->database->deleteRows($this->tableName, ['name' => $name]) > 0;
    }

    #[Override]
    public function markExecuted(
        string $name,
        int $executedAtEpoch,
        int $nextDueEpoch,
        int $durationMs,
        bool $succeeded,
        ?string $errorMessage = null,
        ?string $server = null,
    ): void {
        $this->ensureSchema();

        $runCount = $this->column('run_count');
        $query = $this->update([
            'last_run_at' => $executedAtEpoch,
            'next_due_at' => $nextDueEpoch,
            'last_duration_ms' => \max(0, $durationMs),
            'last_status' => $succeeded ? 'ok' : 'failed',
            'last_error' => $succeeded || $errorMessage === null
                ? null
                : \mb_substr(\mb_scrub($errorMessage, 'UTF-8'), 0, 512, 'UTF-8'),
        ]);
        $query->set($runCount, "{$runCount} + 1")
            ->set($this->column('last_server_uuid'), $query->createNamedParameter(
                self::binaryUuid($server),
                $server === null ? ParameterType::NULL : ParameterType::BINARY,
            ))
            ->where($query->expr()->eq($this->column('name'), $query->createNamedParameter($name)))
            ->executeStatement();
    }

    #[Override]
    public function acquireLock(string $taskName, string $ownerId, int $nowEpoch, int $ttlSeconds): bool
    {
        $this->ensureSchema();
        $lock = [
            'locked_until' => $nowEpoch + \clamp($ttlSeconds, 1, 86_400),
            'lock_owner' => $ownerId,
        ];

        $query = $this->update($lock);
        $changed = $query
            ->where($query->expr()->eq($this->column('name'), $query->createNamedParameter($taskName)))
            ->andWhere($query->expr()->or(
                $query->expr()->lte($this->column('locked_until'), $query->createNamedParameter($nowEpoch, ParameterType::INTEGER)),
                $query->expr()->eq($this->column('lock_owner'), $query->createNamedParameter($ownerId)),
            ))
            ->executeStatement();

        // MySQL counts only rows whose values changed, so a repeated call of the owner may report none.
        return $changed > 0 || $this->database->exists($this->tableName, ['name' => $taskName, ...$lock]);
    }

    #[Override]
    public function releaseLock(string $taskName, string $ownerId): void
    {
        $this->ensureSchema();
        $this->database->updateRows(
            $this->tableName,
            ['locked_until' => 0, 'lock_owner' => null, 'updated_at' => self::now()],
            ['name' => $taskName, 'lock_owner' => $ownerId],
        );
    }

    #[Override]
    public function getLastSchedulerTick(): ?int
    {
        $this->ensureSchema();
        $tick = Row::toInt($this->database->fetchValue($this->tableName, 'last_run_at', ['name' => self::META_TICK_SENTINEL]));

        return $tick > 0 ? $tick : null;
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

        $schema = SchemaBuilder::forDatabase($this->database);
        $schema->createTable($this->tableName, self::describeTable(...));
        $schema->addColumns($this->tableName, self::describeServerColumn(...));
        $this->schemaEnsured = true;
    }

    /**
     * Columns of the task table, shared with the migration `cr0001_create_cron_tasks`.
     */
    public static function describeTable(TableDefinition $table): void
    {
        $table->comment('Scheduled cron tasks managed by Atom CronScheduler');
        $table->id(ColumnKind::Integer);
        $table->string('name', 120)->comment('unique cron task identifier');
        $table->string('handler')->comment('target Class::method, invokable FQCN, or terminal command');
        $table->json('payload')->nullable()->comment('optional JSON arguments passed to task handler');
        $table->integer('interval_seconds')->unsigned()->comment('execution interval in seconds');
        $table->tinyInteger('enabled')->unsigned()->default(1)->comment('1 = active, 0 = paused');
        $table->tinyInteger('run_async')->unsigned()->default(1)->comment('1 = run concurrently via Atom Async, 0 = sequential');
        $table->integer('timeout_seconds')->unsigned()->default(120)->comment('per-task timeout in seconds');
        $table->bigInteger('last_run_at')->unsigned()->default(0)->comment('Unix epoch seconds of last execution start/anchor');
        $table->bigInteger('next_due_at')->unsigned()->default(0)->comment('Unix epoch seconds of nominal next execution');
        $table->integer('last_duration_ms')->unsigned()->default(0)->comment('execution time of last run in milliseconds');
        $table->bigInteger('run_count')->unsigned()->default(0)->comment('total number of completed executions');
        $table->string('last_status', 32)->collation(Collation::Ascii)->default('pending')->comment('pending, ok, failed, running');
        $table->string('last_error', 512)->collation(Collation::Insensitive)->nullable()->comment('last failure message if any');
        self::describeServerColumn($table);
        $table->bigInteger('locked_until')->unsigned()->default(0)->comment('distributed lease expiration Unix epoch seconds');
        $table->string('lock_owner', 120)->collation(Collation::Ascii)->nullable()->comment('worker/node holding active lease');
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
        $table->dateTime('created_at')->useCurrent();
        $table->unique(['name'], '{{prefix}}uniq_cron_tasks_name');
        $table->index(['enabled', 'next_due_at'], '{{prefix}}idx_cron_tasks_enabled_due');
    }

    /**
     * Column added in December 2026, shared with the migration `cr0002_add_last_server`.
     */
    public static function describeServerColumn(TableDefinition $table): void
    {
        $table->binary('last_server_uuid', 16)->nullable()->comment('server that ran the task last time, NULL = unknown');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function record(array $row): CronTaskRecord
    {
        return CronTaskRecord::fromArray([...$row, 'last_server' => ServerColumn::read($row['last_server_uuid'] ?? null)]);
    }

    private static function binaryUuid(?string $uuid): ?string
    {
        return $uuid !== null ? Uuid::fromString($uuid)->toBinary() : null;
    }

    /**
     * Starts an update of the given columns; the time of the change is set on every database.
     *
     * @param array<string, int|string|null> $values
     */
    private function update(array $values): QueryBuilder
    {
        $query = $this->database->updateTable($this->tableName);
        foreach ([...$values, 'updated_at' => self::now()] as $column => $value) {
            $query->set($this->column($column), $query->createNamedParameter($value, match (true) {
                $value === null => ParameterType::NULL,
                \is_int($value) => ParameterType::INTEGER,
                default => ParameterType::STRING,
            }));
        }

        return $query;
    }

    private function column(string $name): string
    {
        return $this->database->quoteIdentifier($name);
    }

    private static function now(): string
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
