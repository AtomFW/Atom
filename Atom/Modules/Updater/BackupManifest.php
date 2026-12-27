<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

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
    ) {}

    /**
     * Reconstructs a `BackupManifest` DTO from a decoded JSON array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?string $resolvedArchivePath = null): self
    {
        $rawFiles = \is_array($data['files'] ?? null) ? $data['files'] : [];
        /** @var array<string, array{size: int, sha256: string}> $files */
        $files = [];
        foreach ($rawFiles as $relPath => $meta) {
            if (\is_string($relPath) && \is_array($meta)) {
                $files[$relPath] = [
                    'size' => (int) ($meta['size'] ?? 0),
                    'sha256' => (string) ($meta['sha256'] ?? ''),
                ];
            }
        }

        $rawTables = \is_array($data['databaseTables'] ?? null) ? $data['databaseTables'] : [];
        $tables = \array_values(\array_map(\strval(...), $rawTables));

        $rawMig = \is_array($data['migrationState'] ?? null) ? $data['migrationState'] : [];
        $coreAndApp = \is_array($rawMig['coreAndApp'] ?? null)
            ? \array_values(\array_map(\strval(...), $rawMig['coreAndApp']))
            : [];
        $modules = \is_array($rawMig['modules'] ?? null)
            ? \array_values(\array_map(\strval(...), $rawMig['modules']))
            : [];

        $durationNs = (int) ($data['durationNs'] ?? 0);

        return new self(
            backupId: (string) ($data['backupId'] ?? ''),
            createdAtUtc: (string) ($data['createdAtUtc'] ?? ''),
            atomVersion: (string) ($data['atomVersion'] ?? '3.0.0'),
            profile: BackupProfile::fromInput((string) ($data['profile'] ?? 'essential')),
            archiveFormat: (string) ($data['archiveFormat'] ?? 'zip'),
            archiveFileName: (string) ($data['archiveFileName'] ?? ''),
            archivePath: $resolvedArchivePath ?? (string) ($data['archivePath'] ?? ''),
            archiveSizeBytes: (int) ($data['archiveSizeBytes'] ?? 0),
            checksumSha256: (string) ($data['checksumSha256'] ?? ''),
            encrypted: (bool) ($data['encrypted'] ?? false),
            cipher: (string) ($data['cipher'] ?? 'none'),
            keyId: (string) ($data['keyId'] ?? ''),
            plaintextChecksumSha256: (string) ($data['plaintextChecksumSha256'] ?? ''),
            databaseDumpIncluded: (bool) ($data['databaseDumpIncluded'] ?? false),
            databaseTables: $tables,
            files: $files,
            migrationState: [
                'coreAndApp' => $coreAndApp,
                'modules' => $modules,
            ],
            duration: Duration::fromNanoseconds(\clamp($durationNs, 0, \PHP_INT_MAX)),
            label: (string) ($data['label'] ?? ''),
            skippedSecrets: \array_values(\array_map(\strval(...), \is_array($data['skippedSecrets'] ?? null) ? $data['skippedSecrets'] : [])),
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
