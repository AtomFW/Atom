<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Cron;

use Atom\Cache\InMemoryRedisAdapter;
use Atom\Modules\Cron\CronScheduler;
use Atom\Modules\Cron\CronTimingMode;
use Atom\Modules\Cron\Store\DatabaseCronStore;
use Atom\Modules\Cron\Store\FileCronStore;
use Atom\Modules\Cron\Store\RedisCronStore;
use Atom\Server\ServerIdentity;
use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Time\Duration;

final class SampleStaticCronHandler
{
    /** @var list<string> */
    public static array $invocations = [];

    /**
     * @param array<string, mixed> $payload
     */
    public static function execute(array $payload = []): void
    {
        self::$invocations[] = (string) ($payload['job'] ?? 'unknown');
    }
}

final class CronSchedulerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        SampleStaticCronHandler::$invocations = [];
        $this->tempDir = \dirname(__DIR__, 4) . '/runtime/temp/cron_scheduler_test_' . \uniqid();
        \mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->tempDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->tempDir);
        }
    }

    public function testHourlySystemCronOrchestrates40MinAnd90MinTasksWithEarlyHalfRoundingVsLateMode(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $dbStore = new DatabaseCronStore($pdo);

        $anchor = 1_700_000_000;

        // Default Early mode (`CRON_RUN_LATE=false`) with coarse 1h (`3600s`) system cron ticks
        $earlyScheduler = new CronScheduler(
            store: $dbStore,
            enabled: true,
            timingMode: CronTimingMode::Early,
            halfThresholdRatio: 0.5,
            configuredTickSeconds: 3600,
            workerOwnerId: 'worker-a',
        );

        // Task 1: every 40 minutes (`2400s`)
        $earlyScheduler->register(
            name: 'sync_40m',
            interval: Duration::fromMinutes(40),
            handler: SampleStaticCronHandler::class . '::execute',
            payload: ['job' => 'sync_40m'],
            anchorEpoch: $anchor,
        );

        // Task 2: every 1.5 hours (`90 minutes` = `5400s`)
        $earlyScheduler->register(
            name: 'backup_90m',
            interval: Duration::fromMinutes(90),
            handler: SampleStaticCronHandler::class . '::execute',
            payload: ['job' => 'backup_90m'],
            anchorEpoch: $anchor,
        );

        // Tick at +20 minutes (`1200s`):
        // - sync_40m has 20m remaining (< 30m half of 60m tick -> wait: 2400 - 1200 = 1200 <= 1800 if tick=3600;
        //   let's test exact 1h cron ticks: +60m, +120m!)
        // At +60 minutes (`anchor + 3600`, 1st hourly crontab run):
        // - `sync_40m`: elapsed 60m >= 40m -> DUE (`due_interval_reached`)
        // - `backup_90m`: elapsed 60m, remaining 30m <= 30m (half of 60m tick!) -> STARTS EARLIER (`early_half_tick_window`)!
        $reportAt1h = $earlyScheduler->runDue($anchor + 3600);
        self::assertTrue($reportAt1h->enabled);
        self::assertEqualsCanonicalizing(['sync_40m', 'backup_90m'], $reportAt1h->executedTasks);
        self::assertSame('due_interval_reached', $reportAt1h->dueReasons['sync_40m']);
        self::assertSame('early_half_tick_window', $reportAt1h->dueReasons['backup_90m']);

        // Now test Late mode (`CRON_RUN_LATE=true`) with Redis store!
        $redisStore = new RedisCronStore(new InMemoryRedisAdapter());
        $lateScheduler = new CronScheduler(
            store: $redisStore,
            enabled: true,
            timingMode: CronTimingMode::Late,
            halfThresholdRatio: 0.5,
            configuredTickSeconds: 3600,
            workerOwnerId: 'worker-b',
        );

        $lateScheduler->register(
            name: 'sync_40m',
            interval: Duration::fromMinutes(40),
            handler: SampleStaticCronHandler::class . '::execute',
            payload: ['job' => 'late_40m'],
            anchorEpoch: $anchor,
        );
        $lateScheduler->register(
            name: 'backup_90m',
            interval: Duration::fromMinutes(90),
            handler: SampleStaticCronHandler::class . '::execute',
            payload: ['job' => 'late_90m'],
            anchorEpoch: $anchor,
        );

        // At +60 minutes in `Late` mode: `sync_40m` runs, `backup_90m` WAITS for +120 minutes!
        $lateAt1h = $lateScheduler->runDue($anchor + 3600);
        self::assertSame(['sync_40m'], $lateAt1h->executedTasks);
        self::assertSame('waiting_late_mode', $lateAt1h->skippedTasks['backup_90m']);

        // At +120 minutes (`2h` = `7200s`): BOTH `sync_40m` AND `backup_90m` execute!
        $lateAt2h = $lateScheduler->runDue($anchor + 7200);
        self::assertEqualsCanonicalizing(['sync_40m', 'backup_90m'], $lateAt2h->executedTasks);
    }

    public function testCronDisabledSwitchAndFileStoreAndDistributedLocking(): void
    {
        $fileStore = new FileCronStore($this->tempDir . '/cron_state.json');
        $disabledScheduler = new CronScheduler(store: $fileStore, enabled: false);
        $disabledScheduler->register(
            name: 'cleanup',
            interval: 60,
            handler: SampleStaticCronHandler::class . '::execute',
            payload: ['job' => 'cleanup'],
            runImmediatelyOnNextTick: true,
        );

        $disabledReport = $disabledScheduler->runDue(1_700_000_100);
        self::assertFalse($disabledReport->enabled);
        self::assertSame([], $disabledReport->executedTasks);
        self::assertSame([], SampleStaticCronHandler::$invocations);

        // Acquire distributed lock from another node -> active scheduler skips locked task
        self::assertTrue($fileStore->acquireLock('cleanup', 'other-cluster-node', 1_700_000_100, 300));

        $activeScheduler = new CronScheduler(store: $fileStore, enabled: true, workerOwnerId: 'local-node', handlerNamespaces: ['Tests']);
        $lockedReport = $activeScheduler->runDue(1_700_000_110);
        self::assertSame([], $lockedReport->executedTasks);
        self::assertSame('locked_by_another_worker', $lockedReport->skippedTasks['cleanup']);

        // Release lock -> task executes cleanly and persists run_count = 1 in JSON file
        $fileStore->releaseLock('cleanup', 'other-cluster-node');
        $okReport = $activeScheduler->runDue(1_700_000_120);
        self::assertSame(['cleanup'], $okReport->executedTasks);
        self::assertSame(['cleanup'], SampleStaticCronHandler::$invocations);
        self::assertSame(1, $fileStore->getTask('cleanup')?->runCount);
        self::assertSame(ServerIdentity::current()->uuid, $fileStore->getTask('cleanup')?->lastServer);
    }

    public function testTaskFromTheStorageCannotRunAnyClass(): void
    {
        $store = new FileCronStore($this->tempDir . '/cron_state.json');
        new CronScheduler(store: $store)->register(
            name: 'planted',
            interval: 60,
            handler: SampleStaticCronHandler::class . '::execute',
            payload: ['job' => 'planted'],
            runImmediatelyOnNextTick: true,
        );

        new CronScheduler(store: $store)->runDue(1_700_000_100);
        self::assertSame([], SampleStaticCronHandler::$invocations);
        self::assertStringContainsString('outside the namespaces', (string) $store->getTask('planted')?->lastError);

        $config = ['driver' => ['driver' => 'file', 'path' => $this->tempDir . '/cron_state.json'], 'handlerNamespaces' => 'App, \\Tests\\'];
        CronScheduler::fromConfig($config, projectRoot: $this->tempDir)->runDue(1_700_001_000);
        self::assertSame(['planted'], SampleStaticCronHandler::$invocations);
    }
}
