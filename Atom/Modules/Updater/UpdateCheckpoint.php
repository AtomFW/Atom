<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\Config\Settings;
use InvalidArgumentException;
use JsonSerializable;
use Override;

/**
 * Immutable checkpoint snapshot tracking an update batch (`Core` + `Modules` + `App` migrations and linked backup ID)
 * so an external updater can downgrade the exact database changes introduced by a specific update.
 */
final readonly class UpdateCheckpoint implements JsonSerializable
{
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_UPGRADED = 'upgraded';
    public const string STATUS_DOWNGRADED = 'downgraded';
    public const string STATUS_FAILED = 'failed';

    /**
     * @param list<string> $beforeCoreAndAppMigrations
     * @param list<string> $beforeModuleMigrations
     * @param list<string> $appliedCoreMigrations
     * @param list<string> $appliedModuleMigrations
     * @param list<string> $appliedAppMigrations
     * @param list<string> $rolledBackMigrations
     */
    public function __construct(
        public string $updateId,
        public string $fromVersion,
        public string $toVersion,
        public string $status,
        public string $createdAtUtc,
        public string $updatedAtUtc,
        public ?string $backupId = null,
        public array $beforeCoreAndAppMigrations = [],
        public array $beforeModuleMigrations = [],
        public array $appliedCoreMigrations = [],
        public array $appliedModuleMigrations = [],
        public array $appliedAppMigrations = [],
        public array $rolledBackMigrations = [],
        public string $notes = '',
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     * @throws InvalidArgumentException When a list of migrations has an entry that is not a text
     */
    public static function fromArray(array $data): self
    {
        $saved = Settings::of($data);

        $backupIdRaw = $data['backupId'] ?? null;

        return new self(
            updateId: $saved->string('updateId'),
            fromVersion: $saved->string('fromVersion'),
            toVersion: $saved->string('toVersion'),
            status: $saved->string('status', self::STATUS_PENDING),
            createdAtUtc: $saved->string('createdAtUtc'),
            updatedAtUtc: $saved->string('updatedAtUtc'),
            backupId: \is_string($backupIdRaw) && $backupIdRaw !== '' ? $backupIdRaw : null,
            beforeCoreAndAppMigrations: Settings::texts($saved->section('beforeCoreAndAppMigrations')->all()),
            beforeModuleMigrations: Settings::texts($saved->section('beforeModuleMigrations')->all()),
            appliedCoreMigrations: Settings::texts($saved->section('appliedCoreMigrations')->all()),
            appliedModuleMigrations: Settings::texts($saved->section('appliedModuleMigrations')->all()),
            appliedAppMigrations: Settings::texts($saved->section('appliedAppMigrations')->all()),
            rolledBackMigrations: Settings::texts($saved->section('rolledBackMigrations')->all()),
            notes: $saved->string('notes'),
        );
    }

    /**
     * Total number of database migrations (`Core` + `Modules` + `App`) applied in this update batch.
     */
    public function totalAppliedCount(): int
    {
        return \count($this->appliedCoreMigrations)
            + \count($this->appliedModuleMigrations)
            + \count($this->appliedAppMigrations);
    }

    /**
     * Returns a modified immutable copy with updated status, rolled-back list, and timestamp using PHP 8.5+ `clone($this, [...])`.
     *
     * @param list<string>|null $rolledBackMigrations
     */
    public function withStatus(
        string $status,
        ?array $rolledBackMigrations = null,
        ?string $notes = null,
    ): self {
        return clone($this, [
            'status' => $status,
            'updatedAtUtc' => \gmdate('Y-m-d\TH:i:s\Z'),
            'rolledBackMigrations' => $rolledBackMigrations ?? $this->rolledBackMigrations,
            'notes' => $notes ?? $this->notes,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'updateId' => $this->updateId,
            'fromVersion' => $this->fromVersion,
            'toVersion' => $this->toVersion,
            'status' => $this->status,
            'createdAtUtc' => $this->createdAtUtc,
            'updatedAtUtc' => $this->updatedAtUtc,
            'backupId' => $this->backupId,
            'beforeCoreAndAppMigrations' => $this->beforeCoreAndAppMigrations,
            'beforeModuleMigrations' => $this->beforeModuleMigrations,
            'appliedCoreMigrations' => $this->appliedCoreMigrations,
            'appliedModuleMigrations' => $this->appliedModuleMigrations,
            'appliedAppMigrations' => $this->appliedAppMigrations,
            'totalAppliedCount' => $this->totalAppliedCount(),
            'rolledBackMigrations' => $this->rolledBackMigrations,
            'notes' => $this->notes,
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
