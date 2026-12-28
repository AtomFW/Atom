<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\Config\Settings;
use InvalidArgumentException;
use JsonSerializable;
use Override;
use Time\Duration;

/**
 * Immutable metadata and SHA-256 integrity manifest for an Atom backup archive.
 */
final readonly class BackupManifest implements JsonSerializable
{
    /**
     * @param array<string, array{size: int, sha256: string}> $files
     * @param list<string> $databaseTables
     * @param array{coreAndApp: list<string>, modules: list<string>} $migrationState
     * @param list<string> $skippedSecrets Files with passwords left out, because the archive is not encrypted
     */
    public function __construct(
        public string $backupId,
        public string $createdAtUtc,
        public string $atomVersion,
        public BackupProfile $profile,
        public string $archiveFormat,
        public string $archiveFileName,
        public string $archivePath,
        public int $archiveSizeBytes,
        public string $checksumSha256,
        public bool $encrypted,
        public string $cipher,
        public string $keyId,
        public string $plaintextChecksumSha256,
        public bool $databaseDumpIncluded,
        public array $databaseTables,
        public array $files,
        public array $migrationState,
        public Duration $duration,
        public string $label = '',
        public array $skippedSecrets = [],
    ) {
    }

    /**
     * Reconstructs a `BackupManifest` DTO from a decoded JSON array.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When a list has an entry that is not a text
     */
    public static function fromArray(array $data, ?string $resolvedArchivePath = null): self
    {
        $saved = Settings::of($data);
        $rawFiles = \is_array($data['files'] ?? null) ? $data['files'] : [];
        /** @var array<string, array{size: int, sha256: string}> $files */
        $files = [];
        foreach ($rawFiles as $relPath => $meta) {
            if (\is_string($relPath) && \is_array($meta)) {
                $files[$relPath] = [
                    'size' => Settings::of($meta)->int('size'),
                    'sha256' => Settings::of($meta)->string('sha256'),
                ];
            }
        }

        $migrations = $saved->section('migrationState');

        return new self(
            backupId: $saved->string('backupId'),
            createdAtUtc: $saved->string('createdAtUtc'),
            atomVersion: $saved->string('atomVersion', '3.0.0'),
            profile: BackupProfile::fromInput($saved->string('profile', 'essential')),
            archiveFormat: $saved->string('archiveFormat', 'zip'),
            archiveFileName: $saved->string('archiveFileName'),
            archivePath: $resolvedArchivePath ?? $saved->string('archivePath'),
            archiveSizeBytes: $saved->int('archiveSizeBytes'),
            checksumSha256: $saved->string('checksumSha256'),
            encrypted: $saved->bool('encrypted'),
            cipher: $saved->string('cipher', 'none'),
            keyId: $saved->string('keyId'),
            plaintextChecksumSha256: $saved->string('plaintextChecksumSha256'),
            databaseDumpIncluded: $saved->bool('databaseDumpIncluded'),
            databaseTables: Settings::texts($saved->section('databaseTables')->all()),
            files: $files,
            migrationState: [
                'coreAndApp' => Settings::texts($migrations->section('coreAndApp')->all()),
                'modules' => Settings::texts($migrations->section('modules')->all()),
            ],
            duration: Duration::fromNanoseconds(\clamp($saved->int('durationNs'), 0, \PHP_INT_MAX)),
            label: $saved->string('label'),
            skippedSecrets: Settings::texts($saved->section('skippedSecrets')->all()),
        );
    }

    /**
     * Number of tracked project files stored inside the backup archive.
     */
    public function filesCount(): int
    {
        return \count($this->files);
    }

    /**
     * Converts the manifest into a JSON-ready associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $totalNs = ($this->duration->seconds * 1_000_000_000) + $this->duration->nanoseconds;

        return [
            'backupId' => $this->backupId,
            'label' => $this->label,
            'skippedSecrets' => $this->skippedSecrets,
            'createdAtUtc' => $this->createdAtUtc,
            'atomVersion' => $this->atomVersion,
            'profile' => $this->profile->value,
            'archiveFormat' => $this->archiveFormat,
            'archiveFileName' => $this->archiveFileName,
            'archivePath' => $this->archivePath,
            'archiveSizeBytes' => $this->archiveSizeBytes,
            'checksumSha256' => $this->checksumSha256,
            'encrypted' => $this->encrypted,
            'cipher' => $this->cipher,
            'keyId' => $this->keyId,
            'plaintextChecksumSha256' => $this->plaintextChecksumSha256,
            'databaseDumpIncluded' => $this->databaseDumpIncluded,
            'databaseTables' => $this->databaseTables,
            'filesCount' => \count($this->files),
            'files' => $this->files,
            'migrationState' => $this->migrationState,
            'durationNs' => $totalNs,
            'durationMs' => \round($totalNs / 1_000_000, 3),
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
