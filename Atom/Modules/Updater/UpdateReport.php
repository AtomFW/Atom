<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use JsonSerializable;
use Override;
use Time\Duration;

/**
 * Structured execution report returned by `Atom\Modules\Updater\UpdateManager` for external updater consumption.
 */
final readonly class UpdateReport implements JsonSerializable
{
    /**
     * @param list<string> $appliedCoreMigrations
     * @param list<string> $appliedModuleMigrations
     * @param list<string> $appliedAppMigrations
     * @param list<string> $rolledBackCoreAndAppMigrations
     * @param list<string> $rolledBackModuleMigrations
     * @param list<string> $restoredFiles
     */
    public function __construct(
        public bool $success,
        public string $action,
        public string $updateId,
        public string $fromVersion,
        public string $toVersion,
        public Duration $duration,
        public ?BackupManifest $backup = null,
        public ?UpdateCheckpoint $checkpoint = null,
        public array $appliedCoreMigrations = [],
        public array $appliedModuleMigrations = [],
        public array $appliedAppMigrations = [],
        public array $rolledBackCoreAndAppMigrations = [],
        public array $rolledBackModuleMigrations = [],
        public array $restoredFiles = [],
        public bool $databaseRestored = false,
        public int $clearedCacheFiles = 0,
        public ?string $error = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $totalNs = ($this->duration->seconds * 1_000_000_000) + $this->duration->nanoseconds;

        return [
            'success' => $this->success,
            'action' => $this->action,
            'updateId' => $this->updateId,
            'fromVersion' => $this->fromVersion,
            'toVersion' => $this->toVersion,
            'appliedMigrations' => [
                'core' => $this->appliedCoreMigrations,
                'modules' => $this->appliedModuleMigrations,
                'app' => $this->appliedAppMigrations,
                'total' => \count($this->appliedCoreMigrations)
                    + \count($this->appliedModuleMigrations)
                    + \count($this->appliedAppMigrations),
            ],
            'rolledBackMigrations' => [
                'coreAndApp' => $this->rolledBackCoreAndAppMigrations,
                'modules' => $this->rolledBackModuleMigrations,
                'total' => \count($this->rolledBackCoreAndAppMigrations)
                    + \count($this->rolledBackModuleMigrations),
            ],
            'restoredFilesCount' => \count($this->restoredFiles),
            'restoredFiles' => $this->restoredFiles,
            'databaseRestored' => $this->databaseRestored,
            'clearedCacheFiles' => $this->clearedCacheFiles,
            'backup' => $this->backup?->toArray(),
            'checkpoint' => $this->checkpoint?->toArray(),
            'durationNs' => $totalNs,
            'durationMs' => \round($totalNs / 1_000_000, 3),
            'error' => $this->error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
