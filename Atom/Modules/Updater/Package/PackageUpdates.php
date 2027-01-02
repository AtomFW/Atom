<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Closure;
use SensitiveParameter;
use Throwable;

/**
 * Updates of the application sent as a ZIP or RAR archive, mostly by agents through the tools `atom.update.*` of the MCP server.
 *
 * The archive waits in `runtime/` and its files go to the main folder of the application only after the sender confirms it with
 * `UPDATER_PACKAGE_TOKEN`.
 */
final readonly class PackageUpdates
{
    private const int LONGEST_WORK_SECONDS = 600;

    /**
     * @param Closure(Closure(): array<string, mixed>): array<string, mixed> $alone Runs the work when no other update is running
     * @param Closure(): int $clearCache
     */
    public function __construct(
        private PackageSettings $settings,
        private PackageArchive $archive,
        private PackageUploads $uploads,
        private PackageInstaller $installer,
        private PackageRecords $records,
        private PackageJournal $journal,
        private Closure $alone,
        private Closure $clearCache,
    ) {
    }

    /**
     * @param string $sender Who sends it, for example `agent 10.0.0.5`; written in the log
     */
    public function begin(#[SensitiveParameter] string $token, string $name, int $size, string $sha256, string $sender): string
    {
        $this->authorize($token, 'begin', $sender);
        $format = \strtolower(\pathinfo($name, \PATHINFO_EXTENSION));
        if (!\in_array($format, ['zip', 'rar'], true)) {
            throw new PackageException('Send a .zip or .rar archive.');
        }
        if (!$this->archive->supports($format)) {
            throw new PackageException($format === 'rar'
                ? 'This server cannot unpack RAR: install bsdtar (Debian: apt install libarchive-tools) or send a ZIP.'
                : 'This server cannot unpack ZIP: install the PHP extension zip.');
        }

        return $this->uploads->begin($name, $size, $sha256);
    }

    /**
     * @return array{accepted: bool, received: int, size: int, complete: bool}
     */
    public function append(string $uploadId, int $offset, string $part): array
    {
        $this->assertOn();

        return $this->uploads->append($uploadId, $offset, $part);
    }

    public function cancel(string $uploadId): void
    {
        $this->assertOn();
        $this->uploads->remove($uploadId);
    }

    /**
     * Unpacks the archive and puts its files in the application.
     *
     * @param bool $isTrial Only tell what would change
     * @return array<string, mixed>
     */
    public function install(#[SensitiveParameter] string $token, string $uploadId, bool $isTrial, string $sender): array
    {
        $this->authorize($token, 'install', $sender);

        return ($this->alone)(function () use ($uploadId, $isTrial, $sender): array {
            self::keepWorking();
            $upload = $this->uploads->describe($uploadId);
            $about = [...$upload, 'sender' => $sender];
            $text = "archive {$upload['name']}, {$upload['size']} bytes, SHA-256 {$upload['sha256']} | {$sender}";

            $path = $this->uploads->complete($uploadId);
            try {
                $about['format'] = PackageArchive::format($path);
                $folder = $this->uploads->emptyFolder($uploadId);
                $this->archive->unpack($path, $folder);
                $plan = $this->installer->plan($folder);
            } catch (Throwable $e) {
                // The same archive would be refused again.
                $this->uploads->remove($uploadId);
                $this->journal->write('REFUSED', 'error', "{$e->getMessage()} | {$text}", $about);
                throw $e;
            }

            try {
                if ($isTrial) {
                    return ['installed' => false, 'dryRun' => true, ...$plan->toArray()];
                }
                $result = $plan->isEmpty()
                    ? ['installed' => false, 'databaseEvent' => $this->journal->write('NOTHING TO CHANGE', 'info', "{$plan->summary()} | {$text}", $about)]
                    : $this->installPlan($plan, $about, $text);
            } finally {
                $this->uploads->removeUnpacked($uploadId);
            }
            $this->uploads->remove($uploadId);

            return [...$result, 'dryRun' => false, ...$plan->toArray()];
        });
    }

    /**
     * Takes back an update on the request of an agent.
     *
     * @return array<string, mixed>
     */
    public function undo(#[SensitiveParameter] string $token, string $updateId, string $sender): array
    {
        $this->authorize($token, 'undo', $sender);

        return $this->takeBack($updateId, false, $sender);
    }

    /**
     * Takes back an update without the token, for the terminal, when the MCP server does not work after an update.
     *
     * @return array<string, mixed>
     */
    public function takeBack(string $updateId, bool $isForced, string $sender): array
    {
        return ($this->alone)(function () use ($updateId, $isForced, $sender): array {
            self::keepWorking();
            $record = $this->records->get($updateId);
            if (!\in_array($record->status, [PackageRecord::INSTALLED, PackageRecord::INSTALLING], true)) {
                throw new PackageException("The update {$updateId} is not installed now (status: {$record->status}).");
            }

            $this->installer->takeBack($record, $isForced);
            $this->records->save($record->withStatus(PackageRecord::TAKEN_BACK));
            ($this->clearCache)();
            $summary = \count($record->changed) . ' restored, ' . \count($record->new) . ' removed';

            return [
                'updateId' => $updateId,
                'restored' => \array_keys($record->changed),
                'removed' => \array_keys($record->new),
                'databaseEvent' => $this->journal->write(
                    'TAKEN BACK',
                    'warning',
                    "{$updateId} | {$summary} | {$sender}",
                    ['updateId' => $updateId, 'sender' => $sender],
                    [...self::marked('~', \array_keys($record->changed)), ...self::marked('-', \array_keys($record->new))],
                ),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function history(int $limit = 20): array
    {
        $updates = \array_map(function (string $id): array {
            $record = $this->records->get($id);

            return [
                'updateId' => $id,
                'status' => $record->status,
                'time' => $record->time . ' UTC',
                'new' => \count($record->new),
                'changed' => \count($record->changed),
                'archive' => $record->about['name'] ?? '',
                'sender' => $record->about['sender'] ?? '',
            ];
        }, \array_slice($this->records->ids(), 0, \clamp($limit, 1, 200)));

        return [
            'on' => $this->settings->obstacle() === null,
            'reason' => $this->settings->obstacle(),
            'formats' => ['zip' => $this->archive->supports('zip'), 'rar' => $this->archive->supports('rar')],
            'maxArchiveBytes' => $this->settings->maxArchiveBytes,
            'openUploads' => \count($this->uploads->open()),
            'updates' => $updates,
        ];
    }

    /**
     * @param array<string, mixed> $about
     * @return array<string, mixed>
     */
    private function installPlan(PackagePlan $plan, array $about, string $text): array
    {
        $updateId = PackageRecords::newId();
        $details = ['updateId' => $updateId, ...$about, 'summary' => $plan->summary()];
        // Written before the first change: a stopped update leaves a trace, and PHP has already loaded the classes needed to write
        // the end, so it does not mix them with their new versions.
        $this->journal->write('STARTED', 'info', "{$updateId} | {$plan->summary()} | {$text}", $details);

        try {
            $this->installer->install($updateId, $plan, $about);
        } catch (Throwable $e) {
            $this->journal->write('FAILED', 'error', "{$updateId} | {$e->getMessage()} | {$text}", $details);
            throw $e;
        }
        $event = $this->journal->write('INSTALLED', 'info', "{$updateId} | {$plan->summary()} | {$text}", $details, [
            ...self::marked('+', $plan->new),
            ...self::marked('~', $plan->changed),
        ]);
        ($this->clearCache)();
        $this->records->removeOlderThan($this->settings->keep);

        return ['installed' => true, 'updateId' => $updateId, 'databaseEvent' => $event];
    }

    private function authorize(#[SensitiveParameter] string $token, string $action, string $sender): void
    {
        $this->assertOn();
        if (!$this->settings->accepts(\trim($token))) {
            $this->journal->write('WRONG TOKEN', 'security', "{$action} | {$sender}", ['action' => $action, 'sender' => $sender]);
            throw new PackageDeniedException("The token is wrong. Give the value of UPDATER_PACKAGE_TOKEN in 'token'.");
        }
    }

    private function assertOn(): void
    {
        $obstacle = $this->settings->obstacle();
        if ($obstacle !== null) {
            throw new PackageDeniedException($obstacle);
        }
    }

    /**
     * Half of an update is worse than none, so a closed connection does not stop it.
     */
    private static function keepWorking(): void
    {
        \ignore_user_abort(true);
        // A server working all the time (OpenSwoole) has no limit, and must not get one.
        if ((int) \ini_get('max_execution_time') > 0 && \function_exists('set_time_limit')) {
            \set_time_limit(self::LONGEST_WORK_SECONDS);
        }
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function marked(string $mark, array $paths): array
    {
        return \array_map(static fn(string $path): string => "{$mark} {$path}", $paths);
    }
}
