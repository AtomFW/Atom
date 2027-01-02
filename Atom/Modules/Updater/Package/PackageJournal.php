<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Atom\FileSystem\FileSystem;
use Atom\Log\T4LOG;
use Closure;
use Throwable;

/**
 * Tells what happened with updates from packages in three places: `runtime/log/updates.log` for people, the log of the application,
 * and the table `system_events` when the application saves events in the database.
 */
final readonly class PackageJournal
{
    public const string SAVED = 'saved';
    public const string OFF = 'off';
    public const string FAILED = 'failed';

    private const int MOST_LINES = 200;

    /**
     * @param (Closure(string, string, array<string, mixed>): bool)|null $events Saves severity, description and details in the
     *     database, and returns false when events are off
     */
    public function __construct(
        private string $file,
        private T4LOG $log,
        private ?Closure $events = null,
        private FileSystem $files = new FileSystem(),
    ) {
    }

    /**
     * @param string $severity Name from the list `system_events.severity_id`: info, warning, error, security
     * @param list<string> $lines Written only in `updates.log`, for example names of files
     * @param array<string, mixed> $details
     * @return string `saved`, `off` or `failed`: what happened with the event in the database
     */
    public function write(string $what, string $severity, string $message, array $details = [], array $lines = []): string
    {
        $more = \count($lines) - self::MOST_LINES;
        $lines = \array_slice($lines, 0, self::MOST_LINES);
        if ($more > 0) {
            $lines[] = "... and {$more} more";
        }
        $entry = '[' . \gmdate('Y-m-d H:i:s') . " UTC] {$what} | {$message}\n" . \implode('', \array_map(static fn(string $line): string => "    {$line}\n", $lines));

        try {
            $this->files->appendToFile($this->file, $entry, lock: true);
        } catch (Throwable $e) {
            $this->log->error('runtime/log/updates.log cannot be written: ' . $e->getMessage());
        }
        // A change of the code is written also with LOG_LEVEL=warning.
        $this->log->on($severity === 'error' ? T4LOG::PRIORITY_ERR : T4LOG::PRIORITY_WARNING, "Update from a package: {$what} | {$message}");

        return $this->saveEvent($severity, "{$what} | {$message}", $details);
    }

    /**
     * @param array<string, mixed> $details
     */
    private function saveEvent(string $severity, string $description, array $details): string
    {
        if ($this->events === null) {
            return self::OFF;
        }

        try {
            // The column has 255 characters.
            return ($this->events)($severity, \mb_substr($description, 0, 250, 'UTF-8'), $details) ? self::SAVED : self::OFF;
        } catch (Throwable $e) {
            // Without the database the update is still described in both logs.
            $this->log->error('The event about the update was not saved in the database: ' . $e->getMessage());

            return self::FAILED;
        }
    }
}
