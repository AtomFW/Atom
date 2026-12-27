<?php

declare(strict_types=1);

namespace Atom\Modules\Cron;

use Atom\Async\Async;
use Atom\Atom;
use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Cache\RespRedisAdapter;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\Log\T4LOG;
use Atom\Modules\Cron\Contract\CronStoreInterface;
use Atom\Modules\Cron\Store\DatabaseCronStore;
use Atom\Modules\Cron\Store\FileCronStore;
use Atom\Modules\Cron\Store\MemoryCronStore;
use Atom\Modules\Cron\Store\RedisCronStore;
use Atom\Server\ServerIdentity;
use Atom\Terminal\Terminal;
use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;
use Time\Duration;

/**
 * Unified, stateless CronJobs task orchestrator supporting SQL Database, Redis, File, and Memory stores.
 *
 * Key capabilities:
 * - Single entry point (`cron.php` or `php atom.php cron:run`) hookable to any coarse OS crontab
 *   (e.g. an hourly `1h` crontab seamlessly orchestrating `40 min`, `1.5h` (`90 min`), `15 min`, or daily tasks).
 * - Automatic per-task countdown & midpoint rounding:
 *   When `CRON_RUN_LATE=false` (`CronTimingMode::Early`, default), if a task's remaining time until its
 *   target interval is `<= half` of the cron tick window (or elapsed `>= half` of its interval when tick is unknown),
 *   it starts earlier on the current tick instead of slipping late!
 *   When `CRON_RUN_LATE=true` (`CronTimingMode::Late`), tasks strictly wait until 100% of their interval elapses.
 * - Master `.env` kill-switch (`CRON_ON=false`) to pause all scheduled jobs instantly.
 * - Distributed per-task locks (`DatabaseCronStore` / `RedisCronStore`) + concurrent execution via `Atom\Async\Async`.
 */
final class CronScheduler
{
    public const string VERSION = '2.0.0';
    private const array DEFAULT_HANDLER_NAMESPACES = ['App', 'Atom'];

    private bool $enabled;
    private CronTimingMode $timingMode;
    private float $halfThresholdRatio;
    private int $configuredTickSeconds;
    private bool $asyncExecution;
    private int $maxConcurrency;
    private int $lockTtlSeconds;
    private string $workerOwnerId;

    /** UUID of this server, saved with every task that it runs */
    private readonly string $serverUuid;

    private Async $async;

    /**
     * Optional in-process PHP callable registry (`handlerKey => Closure(array<string, mixed>, CronTaskRecord): mixed`).
     *
     * @var array<string, Closure>
     */
    private array $callableRegistry = [];

    /**
     * Whether `Atom::$app` (database, log, cache) is created before the first task that runs a class.
     */
    private bool $startApplication = false;

    /**
     * Handlers named by the code of this process, so they need no further check.
     *
     * @var array<string, true>
     */
    private array $registeredHandlers = [];

    /**
     * @param list<string> $handlerNamespaces Namespaces of classes that a task read from the storage may run
     */
    public function __construct(
        private readonly CronStoreInterface $store,
        bool $enabled = true,
        CronTimingMode $timingMode = CronTimingMode::Early,
        float $halfThresholdRatio = 0.5,
        int $configuredTickSeconds = 0,
        bool $asyncExecution = true,
        int $maxConcurrency = 8,
        int $lockTtlSeconds = 300,
        ?Async $async = null,
        private readonly ?T4LOG $logger = null,
        ?string $workerOwnerId = null,
        private readonly ?string $projectRoot = null,
        private readonly array $handlerNamespaces = self::DEFAULT_HANDLER_NAMESPACES,
    ) {
        $this->enabled = $enabled;
        $this->timingMode = $timingMode;
        $this->halfThresholdRatio = \clamp($halfThresholdRatio, 0.05, 0.95);
        $this->configuredTickSeconds = \clamp($configuredTickSeconds, 0, 604_800);
        $this->asyncExecution = $asyncExecution;
        $this->maxConcurrency = \clamp($maxConcurrency, 1, 256);
        $this->lockTtlSeconds = \clamp($lockTtlSeconds, 5, 86_400);
        $this->async = $async ?? new Async();
        $this->serverUuid = ServerIdentity::current($projectRoot)->uuid;
        $this->workerOwnerId = $workerOwnerId ?? \sprintf('%s:%d:%s', $this->serverUuid, (int) \getmypid(), \bin2hex(\random_bytes(3)));
    }

    /**
     * Builds a `CronScheduler` directly from `config/cron.php` (and `.env` overrides).
     *
     * @param array<string, mixed>|null $cronConfig
     */
    public static function fromConfig(
        ?array $cronConfig = null,
        PDO|Database|null $pdo = null,
        ?RedisAdapterInterface $redis = null,
        ?Async $async = null,
        ?T4LOG $logger = null,
        ?string $projectRoot = null,
    ): self {
        $resolvedRoot = $projectRoot
            ?? (Atom::$ROOT_DIR !== '' ? \rtrim(Atom::$ROOT_DIR, '/\\') : \dirname(__DIR__, 3));

        $cfg = $cronConfig ?? (Config::isLoaded('cron') ? Config::get('cron') : []);
        $env = static fn(string $name, string|int|float|bool $default): mixed => \function_exists('env') ? env($name, $default) : $default;
        $settings = Settings::of([
            'on' => $cfg['on'] ?? $env('CRON_ON', true),
            'runLate' => $cfg['runLate'] ?? $env('CRON_RUN_LATE', false),
            'timingMode' => $cfg['timingMode'] ?? $env('CRON_TIMING_MODE', 'early'),
            'halfThresholdRatio' => $cfg['halfThresholdRatio'] ?? $env('CRON_HALF_RATIO', 0.5),
            'tickSeconds' => $cfg['tickSeconds'] ?? $env('CRON_TICK_SECONDS', 0),
            'async' => $cfg['async'] ?? $env('CRON_ASYNC', true),
            'maxConcurrency' => $cfg['maxConcurrency'] ?? $env('CRON_MAX_CONCURRENCY', 8),
            'lockTtlSeconds' => $cfg['lockTtlSeconds'] ?? $env('CRON_LOCK_TTL', 300),
            'default' => $cfg['default'] ?? $env('CRON_DRIVER', 'database'),
        ]);
        $enabled = $settings->bool('on');
        $runLate = $settings->bool('runLate');
        $modeStr = \strtolower(\trim($settings->string('timingMode', 'early')));

        $timingMode = ($runLate || $modeStr === 'late' || $modeStr === 'strict')
            ? CronTimingMode::Late
            : CronTimingMode::Early;

        $ratio = $settings->float('halfThresholdRatio', 0.5);
        $tickSec = $settings->int('tickSeconds');
        $asyncFlag = $settings->bool('async');
        $maxConcurrency = $settings->int('maxConcurrency', 8);
        $lockTtl = $settings->int('lockTtlSeconds', 300);

        $driver = Settings::of($cfg)->section('driver');
        $driverName = \strtolower(\trim($driver->string('driver', $settings->string('default', 'database'))));

        $store = self::resolveStore($driverName, $driver->all(), $resolvedRoot, $pdo, $redis);

        return new self(
            store: $store,
            enabled: $enabled,
            timingMode: $timingMode,
            halfThresholdRatio: $ratio,
            configuredTickSeconds: $tickSec,
            asyncExecution: $asyncFlag,
            maxConcurrency: $maxConcurrency,
            lockTtlSeconds: $lockTtl,
            async: $async ?? (isset(Atom::$app) && isset(Atom::$app->async) ? Atom::$app->async : null),
            logger: $logger ?? (isset(Atom::$app) && isset(Atom::$app->log) ? Atom::$app->log : null),
            projectRoot: $resolvedRoot,
            handlerNamespaces: self::namespacesFrom($cfg['handlerNamespaces'] ?? null),
        );
    }

    /**
     * @return list<string>
     */
    private static function namespacesFrom(mixed $configured): array
    {
        $names = \is_array($configured) ? $configured : \explode(',', \is_string($configured) ? $configured : '');
        $names = \array_filter(\array_map(static fn(string $name): string => \trim($name, '\\ '), Settings::texts($names)));

        return $names === [] ? self::DEFAULT_HANDLER_NAMESPACES : \array_values($names);
    }

    /**
     * Bootstraps configuration from `$projectRoot` and executes one full system-crontab cycle.
     */
    public static function runFromEnvironment(string $projectRoot, ?int $nowEpoch = null): CronExecutionReport
    {
        $realRoot = \realpath($projectRoot);
        $rootPath = $realRoot !== false ? $realRoot : \rtrim($projectRoot, '/\\');

        if (!Config::isLoaded('cron')) {
            Config::autoLoad($rootPath, true);
        }

        $logDir = $rootPath . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'log' . \DIRECTORY_SEPARATOR;
        $logger = new T4LOG([
            'logRootDir' => $logDir,
            'captureGlobalErrors' => true,
            ...T4LOG::optionsFrom(Config::isLoaded('logger') ? Config::get('logger') : []),
        ]);

        $scheduler = self::fromConfig(logger: $logger, projectRoot: $rootPath);
        $scheduler->startApplication = true;

        return $scheduler->runDue($nowEpoch);
    }

    public function store(): CronStoreInterface
    {
        return $this->store;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function timingMode(): CronTimingMode
    {
        return $this->timingMode;
    }

    /**
     * Binds an in-memory PHP callable to a handler identifier so tasks stored in DB/Redis can invoke it.
     *
     * @param callable(array<string, mixed>, CronTaskRecord): mixed $callback
     */
    public function bindHandler(string $handlerKey, callable $callback): self
    {
        $this->callableRegistry[\trim($handlerKey)] = Closure::fromCallable($callback);
        return $this;
    }

    /**
     * Registers or updates a scheduled task in the persistent store (`DB`, `Redis`, `File`, or `Memory`).
     *
     * @param Duration|int|float $interval Interval (`\Time\Duration` or seconds; e.g. `Duration::fromMinutes(40)` or `Duration::fromMinutes(90)`)
     * @param string|callable(array<string, mixed>, CronTaskRecord): mixed $handler Target `Class::method`, terminal command (`cli:cache:clear`), or callable
     * @param array<string, mixed> $payload
     */
    public function register(
        string $name,
        Duration|int|float $interval,
        string|callable $handler,
        array $payload = [],
        bool $enabled = true,
        bool $runAsync = true,
        int $timeoutSeconds = 120,
        ?int $anchorEpoch = null,
        bool $runImmediatelyOnNextTick = false,
    ): CronTaskRecord {
        $cleanName = \trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Cron task name must not be empty.');
        }

        $intervalSeconds = $this->normalizeIntervalSeconds($interval);
        $now = $anchorEpoch ?? \time();

        if (\is_string($handler)) {
            $handlerKey = \trim($handler);
            $this->registeredHandlers[$handlerKey] = true;
        } else {
            $handlerKey = 'callable:' . $cleanName;
            $this->bindHandler($handlerKey, $handler);
        }

        $existing = $this->store->getTask($cleanName);
        $lastRun = $runImmediatelyOnNextTick
            ? 0
            : ($existing !== null ? $existing->lastRunAt : $now);
        $nextDue = $runImmediatelyOnNextTick
            ? $now
            : ($lastRun + $intervalSeconds);

        $record = new CronTaskRecord(
            name: $cleanName,
            handler: $handlerKey,
            intervalSeconds: $intervalSeconds,
            payload: $payload,
            enabled: $enabled,
            runAsync: $runAsync,
            timeoutSeconds: \clamp($timeoutSeconds, 1, 86_400),
            lastRunAt: $lastRun,
            nextDueAt: $nextDue,
            lastDurationMs: $existing->lastDurationMs ?? 0,
            runCount: $existing->runCount ?? 0,
            lastStatus: $existing->lastStatus ?? 'pending',
            lastError: $existing?->lastError,
            lastServer: $existing?->lastServer,
        );

        $this->store->upsertTask($record);

        return $record;
    }

    /**
     * Evaluates whether `$task` should run at `$nowEpoch` given `$effectiveTickSeconds` and the configured `CronTimingMode`.
     *
     * Example (`40 min` task + `1.5h = 90 min` task on a `1h = 60 min` cron tick):
     * - After `60 min` (`3600s`):
     *   - `40 min` (`2400s`) task has `elapsed = 3600s >= 2400s` -> `due = true` (`overdue`).
     *   - `1.5h` (`5400s`) task has `remaining = 1800s (30 min) <= 3600s * 0.5 (30 min)`:
     *     - In `Early` mode (`CRON_RUN_LATE=false`) -> `due = true` (`early_half_window`, starts earlier!).
     *     - In `Late` mode (`CRON_RUN_LATE=true`) -> `due = false` (`waiting_late_mode`, waits for next tick!).
     *
     * @return array{due: bool, reason: string, elapsedSeconds: int, remainingSeconds: int}
     */
    public function evaluateDue(CronTaskRecord $task, int $nowEpoch, int $effectiveTickSeconds = 0): array
    {
        if (!$task->enabled) {
            return [
                'due' => false,
                'reason' => 'disabled',
                'elapsedSeconds' => 0,
                'remainingSeconds' => $task->intervalSeconds,
            ];
        }

        if ($task->lastRunAt <= 0) {
            return [
                'due' => true,
                'reason' => 'initial_run',
                'elapsedSeconds' => $task->intervalSeconds,
                'remainingSeconds' => 0,
            ];
        }

        $elapsed = \max(0, $nowEpoch - $task->lastRunAt);
        $remaining = $task->intervalSeconds - $elapsed;

        if ($remaining <= 0) {
            return [
                'due' => true,
                'reason' => 'due_interval_reached',
                'elapsedSeconds' => $elapsed,
                'remainingSeconds' => $remaining,
            ];
        }

        if ($this->timingMode === CronTimingMode::Late) {
            return [
                'due' => false,
                'reason' => 'waiting_late_mode',
                'elapsedSeconds' => $elapsed,
                'remainingSeconds' => $remaining,
            ];
        }

        // Early / Half-time rounding mode (`CRON_RUN_LATE=false`):
        // 1) When effective cron tick is known (`> 0`), start early if remaining <= tick * halfThresholdRatio (e.g. <= 30m on 1h cron).
        // 2) When tick period is unknown (`0`), start early if at least half of the task's own interval has elapsed.
        if ($effectiveTickSeconds > 0) {
            $earlyWindowSeconds = (int) \floor($effectiveTickSeconds * $this->halfThresholdRatio);
            if ($remaining <= $earlyWindowSeconds) {
                return [
                    'due' => true,
                    'reason' => 'early_half_tick_window',
                    'elapsedSeconds' => $elapsed,
                    'remainingSeconds' => $remaining,
                ];
            }
        } else {
            $halfIntervalSeconds = (int) \ceil($task->intervalSeconds * $this->halfThresholdRatio);
            if ($elapsed >= $halfIntervalSeconds) {
                return [
                    'due' => true,
                    'reason' => 'early_half_task_interval',
                    'elapsedSeconds' => $elapsed,
                    'remainingSeconds' => $remaining,
                ];
            }
        }

        return [
            'due' => false,
            'reason' => 'not_yet_due',
            'elapsedSeconds' => $elapsed,
            'remainingSeconds' => $remaining,
        ];
    }

    /**
     * Executes all due tasks at `$nowEpoch` (defaults to `time()`), respecting `CRON_ON`,
     * distributed locks, midpoint rounding, and `Atom\Async\Async` concurrency.
     */
    public function runDue(?int $nowEpoch = null): CronExecutionReport
    {
        $now = $nowEpoch ?? \time();

        if (!$this->enabled) {
            return new CronExecutionReport(
                enabled: false,
                evaluatedAtEpoch: $now,
                effectiveTickSeconds: $this->configuredTickSeconds,
                timingMode: $this->timingMode,
                evaluatedCount: 0,
            );
        }

        $previousTick = $this->store->getLastSchedulerTick();
        $measuredTick = ($previousTick !== null && $now > $previousTick) ? ($now - $previousTick) : 0;
        $effectiveTick = $this->configuredTickSeconds > 0 ? $this->configuredTickSeconds : $measuredTick;

        $this->store->setLastSchedulerTick($now);

        $evaluatedCount = 0;
        $skipped = [];
        $dueReasons = [];
        /** @var list<CronTaskRecord> $dueAsyncTasks */
        $dueAsyncTasks = [];
        /** @var list<CronTaskRecord> $dueSyncTasks */
        $dueSyncTasks = [];

        foreach ($this->store->listTasks() as $task) {
            $evaluatedCount++;
            $decision = $this->evaluateDue($task, $now, $effectiveTick);

            if (!$decision['due']) {
                $skipped[$task->name] = $decision['reason'];
                continue;
            }

            $lockTtl = \max($this->lockTtlSeconds, $task->timeoutSeconds + 15);
            if (!$this->store->acquireLock($task->name, $this->workerOwnerId, $now, $lockTtl)) {
                $skipped[$task->name] = 'locked_by_another_worker';
                continue;
            }

            $dueReasons[$task->name] = $decision['reason'];
            if ($this->asyncExecution && $task->runAsync) {
                $dueAsyncTasks[] = $task;
            } else {
                $dueSyncTasks[] = $task;
            }
        }

        if (\array_any([...$dueAsyncTasks, ...$dueSyncTasks], $this->needsApplication(...))) {
            $this->startApplication();
        }

        $executed = [];
        $failed = [];

        if ($dueAsyncTasks !== []) {
            $callables = [];
            foreach ($dueAsyncTasks as $task) {
                $callables[$task->name] = fn(): ?string => $this->executeLockedTask($task, $now);
            }

            $outcomes = $this->async->allSettled($callables, $this->maxConcurrency);
            foreach ($outcomes as $taskName => $outcome) {
                if ($outcome['status'] === 'fulfilled' && ($outcome['value'] ?? null) === null) {
                    $executed[] = $taskName;
                } else {
                    $answer = $outcome['value'] ?? null;
                    $errMsg = isset($outcome['reason'])
                        ? $outcome['reason']->getMessage()
                        : (\is_string($answer) ? $answer : 'Unknown async cron failure');
                    $failed[$taskName] = $errMsg;
                }
            }
        }

        foreach ($dueSyncTasks as $task) {
            $errMsg = $this->executeLockedTask($task, $now);
            if ($errMsg === null) {
                $executed[] = $task->name;
            } else {
                $failed[$task->name] = $errMsg;
            }
        }

        return new CronExecutionReport(
            enabled: true,
            evaluatedAtEpoch: $now,
            effectiveTickSeconds: $effectiveTick,
            timingMode: $this->timingMode,
            evaluatedCount: $evaluatedCount,
            executedTasks: $executed,
            skippedTasks: $skipped,
            failedTasks: $failed,
            dueReasons: $dueReasons,
        );
    }

    private function needsApplication(CronTaskRecord $task): bool
    {
        return !isset($this->callableRegistry[$task->handler])
            && !isset($this->callableRegistry[$task->name])
            && !\str_starts_with($task->handler, 'cli:');
    }

    /**
     * Gives the tasks the same `Atom::$app` that controllers have. A task that does not use it still runs when the
     * application cannot start.
     */
    private function startApplication(): void
    {
        if (!$this->startApplication || isset(Atom::$app) || $this->projectRoot === null) {
            return;
        }

        $this->startApplication = false;
        try {
            new Atom($this->projectRoot);
        } catch (Throwable $e) {
            $this->logger?->captureThrowable($e, 'cron_scheduler', ['stage' => 'application_start']);
        }
    }

    /**
     * Executes a single already-locked task, records execution metadata, and releases the distributed lock in `finally`.
     *
     * @return string|null `null` on success, or error message string on failure
     */
    private function executeLockedTask(CronTaskRecord $task, int $nowEpoch): ?string
    {
        $startNs = \hrtime(true);
        $errorMessage = null;
        $succeeded = false;

        try {
            $this->async->timeout(
                fn(): mixed => $this->invokeHandler($task),
                Duration::fromSeconds($task->timeoutSeconds),
            );
            $succeeded = true;
        } catch (Throwable $e) {
            $errorMessage = $e::class . ': ' . $e->getMessage();
            $this->logger?->captureThrowable($e, 'cron_scheduler', [
                'task' => $task->name,
                'handler' => $task->handler,
                'interval_seconds' => $task->intervalSeconds,
            ]);
        } finally {
            $durationMs = (int) \round((\hrtime(true) - $startNs) / 1_000_000);
            $nextDue = $nowEpoch + $task->intervalSeconds;
            try {
                $this->store->markExecuted(
                    name: $task->name,
                    executedAtEpoch: $nowEpoch,
                    nextDueEpoch: $nextDue,
                    durationMs: $durationMs,
                    succeeded: $succeeded,
                    errorMessage: $errorMessage,
                    server: $this->serverUuid,
                );
            } finally {
                $this->store->releaseLock($task->name, $this->workerOwnerId);
            }
        }

        return $errorMessage;
    }

    /**
     * The name of the class comes from the storage, so it must not lead to any class of an installed package.
     */
    private function isAllowedNamespace(string $class): bool
    {
        return \array_any(
            $this->handlerNamespaces,
            static fn(string $namespace): bool => \stripos($class, \trim($namespace, '\\ ') . '\\') === 0,
        );
    }

    private function invokeHandler(CronTaskRecord $task): mixed
    {
        if (isset($this->callableRegistry[$task->handler])) {
            return ($this->callableRegistry[$task->handler])($task->payload, $task);
        }

        if (isset($this->callableRegistry[$task->name])) {
            return ($this->callableRegistry[$task->name])($task->payload, $task);
        }

        if (\str_starts_with($task->handler, 'cli:')) {
            $cliCmd = \trim(\substr($task->handler, 4));
            $tokens = \array_values(\array_filter(\explode(' ', $cliCmd), static fn(string $s): bool => $s !== ''));
            $terminal = Terminal::forApplication($this->projectRoot);
            $exitCode = $terminal->run(['atom', ...$tokens]);
            if ($exitCode !== 0) {
                throw new RuntimeException("Cron CLI command '{$cliCmd}' exited with code {$exitCode}.");
            }
            return $exitCode;
        }

        if (\str_contains($task->handler, '::')) {
            [$className, $methodName] = \explode('::', $task->handler, 2);
            $fqcn = \ltrim(\trim($className), '\\');
            $method = \trim($methodName);
            if (!isset($this->registeredHandlers[$task->handler]) && !$this->isAllowedNamespace($fqcn)) {
                throw new RuntimeException("Cron handler '{$fqcn}::{$method}()' is outside the namespaces allowed in config/cron.php.");
            }

            if (!\class_exists($fqcn) || !\method_exists($fqcn, $method)) {
                throw new RuntimeException("Cron handler '{$fqcn}::{$method}()' does not exist.");
            }

            $refMethod = new \ReflectionMethod($fqcn, $method);
            if (!$refMethod->isPublic()) {
                throw new RuntimeException("Cron handler '{$fqcn}::{$method}()' must be public.");
            }

            if ($refMethod->isStatic()) {
                return $refMethod->getNumberOfParameters() > 0
                    ? $fqcn::$method($task->payload, $task)
                    : $fqcn::$method();
            }

            $instance = new $fqcn();
            return $refMethod->getNumberOfParameters() > 0
                ? $instance->$method($task->payload, $task)
                : $instance->$method();
        }

        $fqcn = \ltrim(\trim($task->handler), '\\');
        if (\class_exists($fqcn)) {
            $instance = new $fqcn();
            if (\is_callable($instance)) {
                return $instance($task->payload, $task);
            }
            if (\method_exists($instance, 'handle')) {
                return $instance->handle($task->payload, $task);
            }
        }

        throw new RuntimeException("Unable to resolve Cron handler '{$task->handler}' for task '{$task->name}'.");
    }

    private function normalizeIntervalSeconds(Duration|int|float $interval): int
    {
        if ($interval instanceof Duration) {
            return \clamp((int) $interval->seconds, 1, 31_536_000);
        }

        return \clamp((int) \round((float) $interval), 1, 31_536_000);
    }

    /**
     * @param array<string, mixed> $driverBlock
     */
    private static function resolveStore(
        string $driverName,
        array $driverBlock,
        string $projectRoot,
        PDO|Database|null $pdo,
        ?RedisAdapterInterface $redis,
    ): CronStoreInterface {
        $driver = Settings::of($driverBlock);

        return match ($driverName) {
            'redis' => new RedisCronStore(
                $redis ?? new RespRedisAdapter([
                    'host' => $driver->string('host', '127.0.0.1'),
                    'port' => $driver->int('port', 6379),
                    'password' => $driverBlock['password'] ?? null,
                    'database' => $driver->int('database'),
                    'prefix' => $driver->string('prefix', 'atom:cron:'),
                    'timeoutMs' => $driver->int('timeoutMs', 500),
                ]),
            ),
            'file' => new FileCronStore(
                $driver->string('path', $projectRoot . '/runtime/cache/cron/cron_tasks.json'),
            ),
            'memory' => new MemoryCronStore(),
            default => self::resolveDatabaseOrFallbackStore($driverBlock, $projectRoot, $pdo),
        };
    }

    /**
     * @param array<string, mixed> $driverBlock
     */
    private static function resolveDatabaseOrFallbackStore(
        array $driverBlock,
        string $projectRoot,
        PDO|Database|null $pdo,
    ): CronStoreInterface {
        $activeDb = isset(Atom::$app) ? Atom::$app->db : null;
        $resolvedPdo = $pdo ?? $activeDb;
        $configuredPrefix = '';

        if (Config::isLoaded('database')) {
            $dbCfg = Config::get('database');
            $configuredPrefix = Settings::of($dbCfg)->section('driver')->string('prefix');

            if ($resolvedPdo === null) {
                $appCfg = Config::isLoaded('app') ? Config::get('app') : [];
                $noDb = Atom::resolveMicroserviceMode($appCfg)
                    || Atom::resolveFlag($appCfg['noDB'] ?? false)
                    || Atom::resolveFlag($dbCfg['noDB'] ?? false);

                if (!$noDb && isset($dbCfg['driver']) && \is_array($dbCfg['driver'])) {
                    $dbClass = Database::resolveWrapperClass($dbCfg);
                    $db = new $dbClass(new DateTime(), Settings::of($dbCfg['driver'])->all());
                    $resolvedPdo = $db;
                    $configuredPrefix = $db->getTablePrefix();
                }
            }
        }

        if ($resolvedPdo !== null) {
            $driver = Settings::of($driverBlock);
            $prefix = isset($driverBlock['prefix'])
                ? $driver->string('prefix')
                : ($activeDb !== null && $activeDb->getTablePrefix() !== ''
                    ? $activeDb->getTablePrefix()
                    : $configuredPrefix);

            return new DatabaseCronStore(
                pdo: $resolvedPdo,
                tableName: $driver->string('table', 'cron_tasks'),
                prefix: $prefix,
                autoCreateTable: $driver->bool('autoCreateTable', true),
            );
        }

        // Stateless / noDB fallback so `cron.php` still works out of the box when no database is configured
        return new FileCronStore($projectRoot . '/runtime/cache/cron/cron_tasks.json');
    }
}
