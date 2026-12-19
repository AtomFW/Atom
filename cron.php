#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Standalone Atom Cron entrypoint hookable directly into OS crontab (e.g. `0 * * * * php /path/to/cron.php`).
 *
 * Automatically loads `.env` & `config/cron.php`, checks `CRON_ON`, evaluates due tasks stored in
 * Database / Redis / File with smart midpoint rounding (`40m`, `1.5h`, etc. over coarse `1h` ticks),
 * executes due tasks via `Atom\Async\Async`, and logs errors via `T4LOG`.
 */

use Atom\Cron\CronScheduler;

require_once __DIR__ . '/vendor/autoload.php';

$report = CronScheduler::runFromEnvironment(__DIR__);

if (\PHP_SAPI === 'cli' && !\defined('ATOM_CRON_SILENT')) {
    $line = \json_encode($report->toArray(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    if (\is_string($line) && \defined('STDOUT') && \is_resource(\STDOUT)) {
        \fwrite(\STDOUT, $line . \PHP_EOL);
    }
}

return $report;
