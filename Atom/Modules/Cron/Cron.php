<?php

declare(strict_types=1);

namespace Atom\Modules\Cron;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Modules\Contract\Module;
use Atom\Terminal\Terminal;
use Override;

/**
 * Tasks done at a set time, kept in the database, in Redis or in a file.
 *
 *     atom_module(Cron::class)->scheduler()->register('reports', Duration::fromHours(1), 'App\Jobs\Reports::send');
 *
 * The crontab of the system runs `cron.php`. Settings are in `config/cron.php`.
 */
final class Cron extends Module
{
    private ?CronScheduler $scheduler = null;

    public function scheduler(): CronScheduler
    {
        return $this->scheduler ??= CronScheduler::fromConfig(
            pdo: isset(Atom::$app) ? Atom::$app->db : null,
        );
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return $terminal
            ->withCommand('cron:run', self::run(...), 'Execute due Cron tasks stored in DB/Redis/File with half-time rounding')
            ->withCommand('cron:list', self::list(...), 'List all registered Cron tasks and their countdown metadata');
    }

    /**
     * @param list<string> $args
     */
    private static function run(array $args, Terminal $terminal): int
    {
        $report = $terminal->customPdo() !== null
            ? self::schedulerOf($terminal)->runDue()
            : CronScheduler::runFromEnvironment($terminal->projectRoot());
        $terminal->returnValue($report->toArray());

        if (!$report->enabled) {
            $terminal->warn('Cron scheduler is disabled via CRON_ON=false.');
            return 0;
        }

        $terminal->success(\sprintf(
            'Cron tick finished (mode: %s, tick: %ds, evaluated: %d, executed: %d, failed: %d).',
            $report->timingMode->value,
            $report->effectiveTickSeconds,
            $report->evaluatedCount,
            \count($report->executedTasks),
            \count($report->failedTasks),
        ));

        return $report->failedTasks === [] ? 0 : 1;
    }

    /**
     * @param list<string> $args
     */
    private static function list(array $args, Terminal $terminal): int
    {
        if ($terminal->customPdo() === null && !Config::isLoaded('cron') && \is_file($terminal->projectRoot() . '/.env')) {
            Config::autoLoad($terminal->projectRoot(), true);
        }

        $rows = [];
        $records = [];
        foreach (self::schedulerOf($terminal)->store()->listTasks() as $task) {
            $records[] = $task->toArray();
            $rows[] = [
                $task->name,
                $task->handler,
                $task->intervalSeconds . 's',
                $task->enabled ? 'ENABLED' : 'PAUSED',
                $task->lastRunAt > 0 ? \gmdate('Y-m-d H:i:s', $task->lastRunAt) : 'never',
                (string) $task->runCount,
                $task->lastStatus,
                $task->lastServer ?? '-',
            ];
        }
        $terminal->returnValue($records);

        if ($rows === []) {
            $terminal->info('No scheduled Cron tasks registered.');
            return 0;
        }
        $terminal->table(['Task', 'Handler', 'Interval', 'State', 'Last Run (UTC)', 'Runs', 'Status', 'Last Server'], $rows);

        return 0;
    }

    private static function schedulerOf(Terminal $terminal): CronScheduler
    {
        return CronScheduler::fromConfig(pdo: $terminal->customPdo(), projectRoot: $terminal->projectRoot());
    }
}
