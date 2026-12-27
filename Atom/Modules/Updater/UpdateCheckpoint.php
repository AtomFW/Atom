<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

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
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $toStringList = static fn(mixed $v): array => \is_array($v)
            ? \array_values(\array_map(\strval(...), $v))
            : [];

        $backupIdRaw = $data['backupId'] ?? null;

        return new self(
            updateId: (string) ($data['updateId'] ?? ''),
            fromVersion: (string) ($data['fromVersion'] ?? ''),
            toVersion: (string) ($data['toVersion'] ?? ''),
            status: (string) ($data['status'] ?? self::STATUS_PENDING),
            createdAtUtc: (string) ($data['createdAtUtc'] ?? ''),
            updatedAtUtc: (string) ($data['updatedAtUtc'] ?? ''),
            backupId: \is_string($backupIdRaw) && $backupIdRaw !== '' ? $backupIdRaw : null,
            beforeCoreAndAppMigrations: $toStringList($data['beforeCoreAndAppMigrations'] ?? []),
            beforeModuleMigrations: $toStringList($data['beforeModuleMigrations'] ?? []),
            appliedCoreMigrations: $toStringList($data['appliedCoreMigrations'] ?? []),
            appliedModuleMigrations: $toStringList($data['appliedModuleMigrations'] ?? []),
            appliedAppMigrations: $toStringList($data['appliedAppMigrations'] ?? []),
            rolledBackMigrations: $toStringList($data['rolledBackMigrations'] ?? []),
            notes: (string) ($data['notes'] ?? ''),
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
