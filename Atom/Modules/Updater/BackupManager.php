<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\Config\Settings;
use Atom\DataBase\Database;
use InvalidArgumentException;
use PDO;
use Random\Engine\Secure;
use Random\Randomizer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SensitiveParameter;
use SortDirection;
use SplFileInfo;
use Time\Duration;
use ZipArchive;

/**
 * Stateless, `O(1)` memory backup & restoration manager for critical Atom files, configurations,
 * migration snapshots, and optional SQL database dumps (`.zip` / pure-PHP POSIX `.tar` + optional AEAD encryption).
 */
final class BackupManager
{
    private const string EMBEDDED_MANIFEST_NAME = '__atom_backup_manifest.json';
    private const string EMBEDDED_DB_DUMP_NAME = '__atom_database_dump.sql';
    private const string FILES_PREFIX = 'files/';

    private string $projectRoot;
    private string $backupDir;
    private string $tempDir;
    private string $preferredFormat;
    private BackupProfile $defaultProfile;
    private bool $defaultIncludeDbDump;
    private int $dbBatchRows;
    /** @var int<1, max> */
    private int $streamChunkBytes;
    private int $retentionCount;
    private bool $defaultEncrypt;
    private UpdaterCrypto $crypto;
    private Randomizer $randomizer;

    /** @var array<string, list<string>> */
    private array $profiles;

    /** @var list<string> */
    private array $excludedPrefixes;

    /**
     * @param array<string, mixed> $config Resolved `updater` configuration array
     */
    public function __construct(
        string $projectRoot,
        #[SensitiveParameter]
        array $config = [],
        private readonly PDO|Database|null $pdo = null,
        ?UpdaterCrypto $crypto = null,
    ) {
        $realRoot = \realpath($projectRoot);
        $this->projectRoot = $realRoot !== false ? $realRoot : \rtrim($projectRoot, '/\\');

        $driver = Settings::of($config)->section('driver');
        $backup = Settings::of($config)->section('backup');
        $encryption = $backup->section('encryption');
        $backupCfg = $backup->all();

        $defaultBackupDir = $this->projectRoot . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'backups';
        $defaultTempDir = $this->projectRoot . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'temp' . \DIRECTORY_SEPARATOR . 'updater';

        $this->backupDir = \rtrim($driver->string('backupPath', $defaultBackupDir), '/\\');
        $this->tempDir = \rtrim($driver->string('tempPath', $defaultTempDir), '/\\');

        $rawFormat = \strtolower(\trim($backup->string('format', 'zip')));
        $this->preferredFormat = \in_array($rawFormat, ['zip', 'tar'], true) ? $rawFormat : 'zip';
        $this->defaultProfile = BackupProfile::fromInput($backup->string('defaultProfile', 'essential'));

        $defaultProfiles = [
            'essential' => ['config', '.env', 'migrations', 'composer.json', 'composer.lock', 'atom.php'],
            'full' => ['config', '.env', 'migrations', 'app', 'Atom', 'resources', 'public', 'composer.json', 'composer.lock', 'atom.php', 'cron.php'],
        ];
        $configuredProfiles = \is_array($backupCfg['profiles'] ?? null) ? $backupCfg['profiles'] : $defaultProfiles;
        $this->profiles = [];
        foreach ($configuredProfiles as $name => $paths) {
            if (\is_string($name) && \is_array($paths)) {
                $this->profiles[\strtolower($name)] = Settings::texts($paths);
            }
        }
        foreach ($defaultProfiles as $k => $v) {
            $this->profiles[$k] ??= $v;
        }

        $rawExcludes = \is_array($backupCfg['exclude'] ?? null)
            ? $backupCfg['exclude']
            : ['runtime', 'vendor', '.git', 'node_modules', 'logs'];
        $this->excludedPrefixes = \array_values(\array_unique([
            'runtime',
            ...\array_map(static fn(string $path): string => \trim(\str_replace('\\', '/', $path), '/'), Settings::texts($rawExcludes)),
        ]));

        $this->defaultIncludeDbDump = $backup->bool('includeDatabaseDump');
        $this->dbBatchRows = \clamp($backup->int('databaseBatchRows', 250), 10, 5_000);
        $this->streamChunkBytes = \max(4096, \min($backup->int('streamChunkBytes', 65_536), 4_194_304));
        $this->retentionCount = \clamp($backup->int('retentionCount', 10), 1, 1_000);
        $this->defaultEncrypt = $driver->bool('encryptArchives') || $encryption->bool('on');

        $this->crypto = $crypto ?? new UpdaterCrypto(
            secretKey: $encryption->string('secretKey'),
            keyId: $encryption->string('keyId', 'atom-upd-k1'),
        );
        $this->randomizer = new Randomizer(new Secure());
    }

    public function getBackupDirectory(): string
    {
        return $this->backupDir;
    }

    /**
     * Creates a timestamped, SHA-256 verified backup archive inside `runtime/backups/`.
     *
     * @param list<string> $extraPaths Additional relative files/directories to include
     * @param array{coreAndApp: list<string>, modules: list<string>}|null $migrationSnapshot
     */
    public function createBackup(
        BackupProfile|string|null $profile = null,
        array $extraPaths = [],
        ?bool $includeDatabaseDump = null,
        ?bool $encrypt = null,
        string $label = '',
        ?array $migrationSnapshot = null,
        ?string $atomVersion = null,
    ): BackupManifest {
        $startedNs = \hrtime(true);
        $this->ensureDirectory($this->backupDir);
        $this->ensureDirectory($this->tempDir);

        $resolvedProfile = $profile !== null ? BackupProfile::fromInput($profile) : $this->defaultProfile;
        $shouldDumpDb = $includeDatabaseDump ?? $this->defaultIncludeDbDump;
        $shouldEncrypt = $encrypt ?? $this->defaultEncrypt;

        if ($shouldEncrypt && !$this->crypto->isConfigured()) {
            throw new RuntimeException('Backup encryption is enabled, but UPDATER_SECRET_KEY is not configured.');
        }

        $safeLabel = $this->sanitizeLabel($label);
        $backupId = 'bkp_' . \gmdate('Ymd_His') . '_' . \bin2hex($this->randomizer->getBytes(4))
            . ($safeLabel !== '' ? '_' . $safeLabel : '');
        $createdAtUtc = \gmdate('Y-m-d\TH:i:s\Z');
        $resolvedVersion = $atomVersion ?? $this->detectAtomVersion();

        $rootsToScan = $resolvedProfile === BackupProfile::Custom
            ? $extraPaths
            : [...($this->profiles[$resolvedProfile->value] ?? []), ...$extraPaths];

        $collectedFiles = $this->collectProjectFiles($rootsToScan);
        $skippedSecrets = [];
        if (!$shouldEncrypt) {
            // Whoever gets a plain archive would also get every password of the application.
            $skippedSecrets = \array_values(\array_filter(\array_keys($collectedFiles), self::isEnvFile(...)));
            $collectedFiles = \array_diff_key($collectedFiles, \array_flip($skippedSecrets));
        }

        /** @var array<string, array{size: int, sha256: string}> $manifestFiles */
        $manifestFiles = [];
        foreach ($collectedFiles as $relPath => $absPath) {
            $size = \filesize($absPath);
            $sha = \hash_file('sha256', $absPath);
            if ($size === false || $sha === false) {
                throw new RuntimeException("Failed computing metadata for backup file: {$relPath}");
            }
            $manifestFiles[$relPath] = [
                'size' => $size,
                'sha256' => $sha,
            ];
        }

        $actualFormat = ($this->preferredFormat === 'zip' && \class_exists(ZipArchive::class)) ? 'zip' : 'tar';
        $stagingToken = \bin2hex($this->randomizer->getBytes(6));
        $tempPlainArchive = $this->tempDir . \DIRECTORY_SEPARATOR . $backupId . '.' . $stagingToken . '.' . $actualFormat;
        $tempSqlDumpFile = null;
        $dumpedTables = [];

        try {
            if ($shouldDumpDb && $this->pdo !== null) {
                $tempSqlDumpFile = $this->tempDir . \DIRECTORY_SEPARATOR . $backupId . '.' . $stagingToken . '.sql';
                $dumpedTables = $this->databaseDump($this->pdo)->write($tempSqlDumpFile);
            }

            $embeddedManifestPayload = [
                'backupId' => $backupId,
                'label' => $safeLabel,
                'createdAtUtc' => $createdAtUtc,
                'atomVersion' => $resolvedVersion,
                'profile' => $resolvedProfile->value,
                'archiveFormat' => $actualFormat,
                'databaseDumpIncluded' => $tempSqlDumpFile !== null,
                'databaseTables' => $dumpedTables,
                'files' => $manifestFiles,
                'migrationState' => $migrationSnapshot ?? ['coreAndApp' => [], 'modules' => []],
            ];
            $manifestJson = (string) \json_encode(
                $embeddedManifestPayload,
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
            );

            if ($actualFormat === 'zip') {
                $this->buildZipArchive($tempPlainArchive, $collectedFiles, $manifestJson, $tempSqlDumpFile);
            } else {
                $this->buildTarArchive($tempPlainArchive, $collectedFiles, $manifestJson, $tempSqlDumpFile);
            }

            $plainSha = \hash_file('sha256', $tempPlainArchive);
            if ($plainSha === false) {
                throw new RuntimeException('Failed computing SHA-256 of assembled backup archive.');
            }

            $finalFileName = $backupId . '.' . $actualFormat . ($shouldEncrypt ? '.enc' : '');
            $finalArchivePath = $this->backupDir . \DIRECTORY_SEPARATOR . $finalFileName;
            $cipherName = 'none';
            $keyId = '';

            if ($shouldEncrypt) {
                $tempEncrypted = $tempPlainArchive . '.enc';
                try {
                    $encInfo = $this->crypto->encryptFile($tempPlainArchive, $tempEncrypted, $this->streamChunkBytes);
                    $cipherName = $encInfo['cipher'];
                    $keyId = $this->crypto->getKeyId();
                    $finalSha = $encInfo['encryptedSha256'];
                    $finalSize = $encInfo['sizeBytes'];
                    $this->moveAtomically($tempEncrypted, $finalArchivePath);
                } finally {
                    if (\is_file($tempEncrypted)) {
                        \unlink($tempEncrypted);
                    }
                }
            } else {
                $finalSizeRaw = \filesize($tempPlainArchive);
                if ($finalSizeRaw === false) {
                    throw new RuntimeException('Failed reading backup archive size.');
                }
                $finalSize = $finalSizeRaw;
                $finalSha = $plainSha;
                $this->moveAtomically($tempPlainArchive, $finalArchivePath);
            }
        } finally {
            if (\is_file($tempPlainArchive)) {
                \unlink($tempPlainArchive);
            }
            if ($tempSqlDumpFile !== null && \is_file($tempSqlDumpFile)) {
                \unlink($tempSqlDumpFile);
            }
        }

        $elapsedNs = \hrtime(true) - $startedNs;
        $manifest = new BackupManifest(
            backupId: $backupId,
            createdAtUtc: $createdAtUtc,
            atomVersion: $resolvedVersion,
            profile: $resolvedProfile,
            archiveFormat: $actualFormat,
            archiveFileName: $finalFileName,
            archivePath: $finalArchivePath,
            archiveSizeBytes: $finalSize,
            checksumSha256: $finalSha,
            encrypted: $shouldEncrypt,
            cipher: $cipherName,
            keyId: $keyId,
            plaintextChecksumSha256: $plainSha,
            databaseDumpIncluded: $dumpedTables !== [] || ($shouldDumpDb && $this->pdo !== null),
            databaseTables: $dumpedTables,
            files: $manifestFiles,
            migrationState: $migrationSnapshot ?? ['coreAndApp' => [], 'modules' => []],
            duration: Duration::fromNanoseconds(\clamp($elapsedNs, 0, \PHP_INT_MAX)),
            label: $safeLabel,
            skippedSecrets: $skippedSecrets,
        );

        $this->writeManifestSidecar($manifest);

        return $manifest;
    }

    /**
     * Lists all discovered backups inside `runtime/backups/` sorted by `\SortDirection`.
     *
     * @return list<BackupManifest>
     */
    public function listBackups(SortDirection $direction = SortDirection::Descending): array
    {
        if (!\is_dir($this->backupDir)) {
            return [];
        }

        $entries = \scandir($this->backupDir);
        if ($entries === false) {
            return [];
        }

        /** @var list<BackupManifest> $manifests */
        $manifests = [];
        foreach ($entries as $entry) {
            if (!\str_ends_with($entry, '.manifest.json')) {
                continue;
            }

            $manifestPath = $this->backupDir . \DIRECTORY_SEPARATOR . $entry;
            if (!\is_file($manifestPath)) {
                continue;
            }

            $raw = \file_get_contents($manifestPath);
            if ($raw === false || !\json_validate($raw)) {
                continue;
            }

            $decoded = \json_decode($raw, true);
            if (!\is_array($decoded)) {
                continue;
            }

            $saved = Settings::of($decoded);
            $archiveFile = $saved->string('archiveFileName');
            $resolvedArchive = $archiveFile !== ''
                ? $this->backupDir . \DIRECTORY_SEPARATOR . \basename($archiveFile)
                : null;

            try {
                $manifests[] = BackupManifest::fromArray($saved->all(), $resolvedArchive);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        \usort(
            $manifests,
            static fn(BackupManifest $a, BackupManifest $b): int => $direction === SortDirection::Ascending
                ? ($a->createdAtUtc <=> $b->createdAtUtc ?: $a->backupId <=> $b->backupId)
                : ($b->createdAtUtc <=> $a->createdAtUtc ?: $b->backupId <=> $a->backupId),
        );

        return $manifests;
    }

    /**
     * Loads a single `BackupManifest` by its `backupId`.
     */
    public function getBackup(string $backupId): BackupManifest
    {
        $safeId = $this->sanitizeIdentifier($backupId, 'backupId');
        $manifestPath = $this->backupDir . \DIRECTORY_SEPARATOR . $safeId . '.manifest.json';

        if (!\is_file($manifestPath)) {
            throw new RuntimeException("Backup '{$safeId}' was not found in {$this->backupDir}.");
        }

        $raw = \file_get_contents($manifestPath);
        $decoded = $raw === false ? null : \json_decode($raw, true);
        if (!\is_array($decoded)) {
            throw new RuntimeException("Backup manifest '{$safeId}' is unreadable or corrupted.");
        }

        $saved = Settings::of($decoded);
        $archiveFile = \basename($saved->string('archiveFileName'));
        $resolvedArchive = $this->backupDir . \DIRECTORY_SEPARATOR . $archiveFile;

        try {
            return BackupManifest::fromArray($saved->all(), $resolvedArchive);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException("Backup manifest '{$safeId}' is unreadable or corrupted.", previous: $e);
        }
    }

    /**
     * Cryptographically verifies archive existence, SHA-256 digest, and AEAD decryption integrity (when encrypted).
     */
    public function verifyBackup(string $backupId): bool
    {
        $manifest = $this->getBackup($backupId);
        if (!\is_file($manifest->archivePath)) {
            return false;
        }

        $actualSha = \hash_file('sha256', $manifest->archivePath);
        if ($actualSha === false || !\hash_equals($manifest->checksumSha256, $actualSha)) {
            return false;
        }

        if (!$manifest->encrypted) {
            return true;
        }

        if (!$this->crypto->isConfigured()) {
            throw new RuntimeException('Cannot verify AEAD-encrypted backup without UPDATER_SECRET_KEY.');
        }

        $this->ensureDirectory($this->tempDir);
        $probeFile = $this->tempDir . \DIRECTORY_SEPARATOR . 'verify_' . \bin2hex($this->randomizer->getBytes(6)) . '.tmp';
        try {
            $plainSha = $this->crypto->decryptFile($manifest->archivePath, $probeFile, $manifest->plaintextChecksumSha256);
            return \hash_equals($manifest->plaintextChecksumSha256, $plainSha);
        } catch (\Throwable) {
            return false;
        } finally {
            if (\is_file($probeFile)) {
                \unlink($probeFile);
            }
        }
    }

    /**
     * Restores files/configs (and optionally the SQL database dump) from a verified backup archive.
     *
     * @param list<string> $onlyPaths Optional relative path prefixes to selectively restore (e.g. `['config', '.env']`)
     * @return array{restoredFiles: list<string>, databaseRestored: bool, manifest: BackupManifest}
     */
    public function restoreBackup(
        string $backupId,
        ?string $targetRoot = null,
        bool $restoreDatabase = false,
        array $onlyPaths = [],
    ): array {
        $manifest = $this->getBackup($backupId);
        if (!\is_file($manifest->archivePath)) {
            throw new RuntimeException("Backup archive file is missing: {$manifest->archivePath}");
        }

        $actualSha = \hash_file('sha256', $manifest->archivePath);
        if ($actualSha === false || !\hash_equals($manifest->checksumSha256, $actualSha)) {
            throw new RuntimeException("Backup archive '{$manifest->backupId}' failed SHA-256 integrity verification.");
        }

        $destinationRoot = $targetRoot !== null ? \rtrim($targetRoot, '/\\') : $this->projectRoot;
        $this->ensureDirectory($destinationRoot);
        $this->ensureDirectory($this->tempDir);

        $normalizedFilters = \array_values(\array_filter(
            \array_map(static fn(string $p): string => \trim(\str_replace('\\', '/', $p), '/'), $onlyPaths),
            static fn(string $p): bool => $p !== '',
        ));

        $decryptedTempPath = null;
        $extractedSqlTempPath = $restoreDatabase
            ? $this->tempDir . \DIRECTORY_SEPARATOR . 'restore_db_' . \bin2hex($this->randomizer->getBytes(6)) . '.sql'
            : null;

        try {
            $workingArchivePath = $manifest->archivePath;
            if ($manifest->encrypted) {
                $decryptedTempPath = $this->tempDir . \DIRECTORY_SEPARATOR
                    . 'dec_' . $manifest->backupId . '_' . \bin2hex($this->randomizer->getBytes(6))
                    . '.' . $manifest->archiveFormat;
                $this->crypto->decryptFile($manifest->archivePath, $decryptedTempPath, $manifest->plaintextChecksumSha256);
                $workingArchivePath = $decryptedTempPath;
            }

            $restoredFiles = $manifest->archiveFormat === 'zip'
                ? $this->extractZipArchive($workingArchivePath, $destinationRoot, $manifest->files, $normalizedFilters, $extractedSqlTempPath)
                : $this->extractTarArchive($workingArchivePath, $destinationRoot, $manifest->files, $normalizedFilters, $extractedSqlTempPath);

            $dbRestored = false;
            if ($restoreDatabase && $extractedSqlTempPath !== null && \is_file($extractedSqlTempPath)) {
                if ($this->pdo === null) {
                    throw new RuntimeException('Cannot restore SQL dump from backup because no active PDO database connection is available.');
                }
                $this->databaseDump($this->pdo)->restore($extractedSqlTempPath);
                $dbRestored = true;
            }
        } finally {
            if ($decryptedTempPath !== null && \is_file($decryptedTempPath)) {
                \unlink($decryptedTempPath);
            }
            if ($extractedSqlTempPath !== null && \is_file($extractedSqlTempPath)) {
                \unlink($extractedSqlTempPath);
            }
        }

        return [
            'restoredFiles' => $restoredFiles,
            'databaseRestored' => $dbRestored,
            'manifest' => $manifest,
        ];
    }

    /**
     * Deletes a backup archive and its sidecar manifest.
     */
    public function deleteBackup(string $backupId): bool
    {
        $safeId = $this->sanitizeIdentifier($backupId, 'backupId');
        $manifestPath = $this->backupDir . \DIRECTORY_SEPARATOR . $safeId . '.manifest.json';
        $removed = false;

        if (\is_file($manifestPath)) {
            try {
                $manifest = $this->getBackup($safeId);
                if (\is_file($manifest->archivePath)) {
                    $removed = \unlink($manifest->archivePath);
                }
            } catch (\Throwable) {
                // Continue removing corrupted sidecar if needed
            }
            $removed = \unlink($manifestPath) || $removed;
        }

        return $removed;
    }

    /**
     * Prunes old backups exceeding `$keepLatest` (defaults to `backup.retentionCount`), returning deleted backup IDs.
     *
     * @return list<string>
     */
    public function pruneBackups(?int $keepLatest = null): array
    {
        $keep = \clamp($keepLatest ?? $this->retentionCount, 1, 1_000);
        $allDesc = $this->listBackups(SortDirection::Descending);
        if (\count($allDesc) <= $keep) {
            return [];
        }

        $toDelete = \array_slice($allDesc, $keep);
        $deletedIds = [];
        foreach ($toDelete as $item) {
            if ($this->deleteBackup($item->backupId)) {
                $deletedIds[] = $item->backupId;
            }
        }

        return $deletedIds;
    }

    /**
     * @param list<string> $relativeRoots
     * @return array<string, string> Map of normalized relative path (`config/app.php`) => absolute file path
     */
    private function collectProjectFiles(array $relativeRoots): array
    {
        /** @var array<string, string> $collected */
        $collected = [];

        foreach ($relativeRoots as $rawRel) {
            $relClean = $this->normalizeSafeRelativePath($rawRel);
            if ($relClean === '' || $this->isExcludedRelativePath($relClean)) {
                continue;
            }

            $candidateAbs = $this->projectRoot . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $relClean);
            if (\is_link($candidateAbs) || !\file_exists($candidateAbs)) {
                continue;
            }

            if (\is_file($candidateAbs)) {
                $collected[$relClean] = $candidateAbs;
                continue;
            }

            if (\is_dir($candidateAbs)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($candidateAbs, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                );

                foreach ($iterator as $fileInfo) {
                    if (!$fileInfo instanceof SplFileInfo || !$fileInfo->isFile() || $fileInfo->isLink()) {
                        continue;
                    }

                    $fullPath = $fileInfo->getPathname();
                    $relFromRoot = $this->toProjectRelativePath($fullPath);
                    if ($relFromRoot === null || $this->isExcludedRelativePath($relFromRoot)) {
                        continue;
                    }

                    $collected[$relFromRoot] = $fullPath;
                }
            }
        }

        \ksort($collected, \SORT_NATURAL);

        return $collected;
    }

    /**
     * @param array<string, string> $collectedFiles
     */
    private function buildZipArchive(
        string $archivePath,
        array $collectedFiles,
        string $manifestJson,
        ?string $sqlDumpPath,
    ): void {
        $zip = new ZipArchive();
        $openRes = $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($openRes !== true) {
            throw new RuntimeException("Unable to create ZIP backup archive at '{$archivePath}' (code: {$openRes}).");
        }

        $closed = false;
        try {
            if (!$zip->addFromString(self::EMBEDDED_MANIFEST_NAME, $manifestJson)) {
                throw new RuntimeException('Failed embedding manifest JSON into ZIP archive.');
            }

            if ($sqlDumpPath !== null && \is_file($sqlDumpPath)) {
                if (!$zip->addFile($sqlDumpPath, self::EMBEDDED_DB_DUMP_NAME)) {
                    throw new RuntimeException('Failed adding SQL dump into ZIP archive.');
                }
            }

            foreach ($collectedFiles as $relPath => $absPath) {
                if (!$zip->addFile($absPath, self::FILES_PREFIX . $relPath)) {
                    throw new RuntimeException("Failed adding '{$relPath}' into ZIP archive.");
                }
            }

            $closed = $zip->close();
        } finally {
            if (!$closed) {
                try {
                    $zip->close();
                } catch (\Throwable) {
                }
            }
        }

        if (!$closed) {
            throw new RuntimeException("Failed finalizing ZIP backup archive at '{$archivePath}'.");
        }
    }

    /**
     * Pure-PHP `O(1)` streaming POSIX UStar `.tar` archive builder (works without `ext-zip` and with `phar.readonly=1`).
     *
     * @param array<string, string> $collectedFiles
     */
    private function buildTarArchive(
        string $archivePath,
        array $collectedFiles,
        string $manifestJson,
        ?string $sqlDumpPath,
    ): void {
        $out = \fopen($archivePath, 'wb');
        if (!\is_resource($out)) {
            throw new RuntimeException("Unable to create TAR backup archive at '{$archivePath}'.");
        }

        $flushOk = true;
        $closeOk = true;

        try {
            $this->writeTarStringEntry($out, self::EMBEDDED_MANIFEST_NAME, $manifestJson);

            if ($sqlDumpPath !== null && \is_file($sqlDumpPath)) {
                $this->writeTarFileEntry($out, self::EMBEDDED_DB_DUMP_NAME, $sqlDumpPath);
            }

            foreach ($collectedFiles as $relPath => $absPath) {
                $this->writeTarFileEntry($out, self::FILES_PREFIX . $relPath, $absPath);
            }

            // End-of-archive marker: two 512-byte zero blocks
            $eofBlocks = \str_repeat("\0", 1024);
            if (\fwrite($out, $eofBlocks) !== 1024) {
                throw new RuntimeException('Failed writing TAR EOF blocks.');
            }

            $flushOk = \fflush($out);
        } finally {
            $closeOk = \fclose($out);
        }

        if (!$flushOk || !$closeOk) {
            throw new RuntimeException("Failed flushing TAR archive: {$archivePath}");
        }
    }

    /**
     * @param array<string, array{size: int, sha256: string}> $expectedFiles
     * @param list<string> $onlyFilters
     * @return list<string>
     */
    private function extractZipArchive(
        string $archivePath,
        string $destinationRoot,
        array $expectedFiles,
        array $onlyFilters,
        ?string $sqlDumpTarget,
    ): array {
        if (!\class_exists(ZipArchive::class)) {
            throw new RuntimeException('ext-zip is required to extract .zip backup archives.');
        }

        $zip = new ZipArchive();
        $res = $zip->open($archivePath);
        if ($res !== true) {
            throw new RuntimeException("Failed opening ZIP backup archive '{$archivePath}' (code: {$res}).");
        }

        $restored = [];
        try {
            $numFiles = $zip->numFiles;
            for ($i = 0; $i < $numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (!\is_string($entryName) || $entryName === '' || \str_ends_with($entryName, '/')) {
                    continue;
                }

                if ($entryName === self::EMBEDDED_DB_DUMP_NAME) {
                    if ($sqlDumpTarget !== null) {
                        $stream = $zip->getStreamIndex($i);
                        if (!\is_resource($stream)) {
                            throw new RuntimeException('Failed streaming embedded SQL dump from ZIP archive.');
                        }
                        try {
                            $this->streamToFileAtomically($stream, $sqlDumpTarget);
                        } finally {
                            \fclose($stream);
                        }
                    }
                    continue;
                }

                if (!\str_starts_with($entryName, self::FILES_PREFIX)) {
                    continue;
                }

                $relPath = $this->normalizeSafeRelativePath(\substr($entryName, \strlen(self::FILES_PREFIX)));
                if ($relPath === '' || !$this->matchesPathFilters($relPath, $onlyFilters)) {
                    continue;
                }

                $stream = $zip->getStreamIndex($i);
                if (!\is_resource($stream)) {
                    throw new RuntimeException("Failed opening entry '{$relPath}' from ZIP archive.");
                }

                $targetFile = $destinationRoot . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $relPath);
                try {
                    $writtenSha = $this->streamToFileAtomically($stream, $targetFile);
                } finally {
                    \fclose($stream);
                }

                if (isset($expectedFiles[$relPath]['sha256']) && $expectedFiles[$relPath]['sha256'] !== '') {
                    if (!\hash_equals($expectedFiles[$relPath]['sha256'], $writtenSha)) {
                        \unlink($targetFile);
                        throw new RuntimeException("Restored file '{$relPath}' failed SHA-256 verification against backup manifest.");
                    }
                }

                $restored[] = $relPath;
            }
        } finally {
            $zip->close();
        }

        return $restored;
    }

    /**
     * @param array<string, array{size: int, sha256: string}> $expectedFiles
     * @param list<string> $onlyFilters
     * @return list<string>
     */
    private function extractTarArchive(
        string $archivePath,
        string $destinationRoot,
        array $expectedFiles,
        array $onlyFilters,
        ?string $sqlDumpTarget,
    ): array {
        $in = \fopen($archivePath, 'rb');
        if (!\is_resource($in)) {
            throw new RuntimeException("Failed opening TAR backup archive '{$archivePath}'.");
        }

        $restored = [];
        try {
            while (true) {
                $header = \fread($in, 512);
                if ($header === false || $header === '' || \strlen($header) < 512) {
                    break;
                }

                if (\trim($header, "\0") === '') {
                    break;
                }

                $name = \rtrim(\substr($header, 0, 100), "\0");
                $prefix = \rtrim(\substr($header, 345, 155), "\0");
                $entryName = $prefix !== '' ? $prefix . '/' . $name : $name;
                $sizeOctal = \trim(\substr($header, 124, 12), "\0 ");
                $fileSize = $sizeOctal !== '' ? (int) \octdec($sizeOctal) : 0;
                $typeFlag = $header[156];

                if ($typeFlag !== '0' && $typeFlag !== "\0") {
                    $this->skipTarPayload($in, $fileSize);
                    continue;
                }

                if ($entryName === self::EMBEDDED_DB_DUMP_NAME) {
                    if ($sqlDumpTarget !== null) {
                        $this->streamBoundedBytesToFile($in, $fileSize, $sqlDumpTarget);
                        $this->skipTarPadding($in, $fileSize);
                    } else {
                        $this->skipTarPayload($in, $fileSize);
                    }
                    continue;
                }

                if (!\str_starts_with($entryName, self::FILES_PREFIX)) {
                    $this->skipTarPayload($in, $fileSize);
                    continue;
                }

                $relPath = $this->normalizeSafeRelativePath(\substr($entryName, \strlen(self::FILES_PREFIX)));
                if ($relPath === '' || !$this->matchesPathFilters($relPath, $onlyFilters)) {
                    $this->skipTarPayload($in, $fileSize);
                    continue;
                }

                $targetFile = $destinationRoot . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $relPath);
                $writtenSha = $this->streamBoundedBytesToFile($in, $fileSize, $targetFile);
                $this->skipTarPadding($in, $fileSize);

                if (isset($expectedFiles[$relPath]['sha256']) && $expectedFiles[$relPath]['sha256'] !== '') {
                    if (!\hash_equals($expectedFiles[$relPath]['sha256'], $writtenSha)) {
                        \unlink($targetFile);
                        throw new RuntimeException("Restored file '{$relPath}' failed SHA-256 verification against backup manifest.");
                    }
                }

                $restored[] = $relPath;
            }
        } finally {
            \fclose($in);
        }

        return $restored;
    }

    private function databaseDump(PDO|Database $pdo): DatabaseDump
    {
        return new DatabaseDump($pdo instanceof PDO ? Database::fromExistingPdo($pdo) : $pdo->withPrefix(''), $this->dbBatchRows);
    }

    /**
     * @param resource $out
     */
    private function writeTarStringEntry(mixed $out, string $entryName, string $content): void
    {
        $size = \strlen($content);
        $header = $this->buildUstarHeader($entryName, $size, \time());
        if (\fwrite($out, $header) !== 512) {
            throw new RuntimeException("Failed writing TAR header for '{$entryName}'.");
        }
        if ($size > 0 && \fwrite($out, $content) !== $size) {
            throw new RuntimeException("Failed writing TAR payload for '{$entryName}'.");
        }
        $remainder = $size % 512;
        if ($remainder > 0) {
            $pad = 512 - $remainder;
            \fwrite($out, \str_repeat("\0", $pad));
        }
    }

    /**
     * @param resource $out
     */
    private function writeTarFileEntry(mixed $out, string $entryName, string $filePath): void
    {
        $size = \filesize($filePath);
        if ($size === false) {
            throw new RuntimeException("Unable to stat file '{$filePath}' for TAR backup.");
        }

        $mtime = \filemtime($filePath);
        $header = $this->buildUstarHeader($entryName, $size, $mtime !== false ? $mtime : \time());
        if (\fwrite($out, $header) !== 512) {
            throw new RuntimeException("Failed writing TAR header for '{$entryName}'.");
        }

        $in = \fopen($filePath, 'rb');
        if (!\is_resource($in)) {
            throw new RuntimeException("Unable to open '{$filePath}' for TAR streaming.");
        }

        $copied = 0;
        try {
            while (!\feof($in)) {
                $chunk = \fread($in, $this->streamChunkBytes);
                if ($chunk === false) {
                    throw new RuntimeException("Failed reading '{$filePath}' during TAR streaming.");
                }
                if ($chunk === '') {
                    break;
                }
                $written = \fwrite($out, $chunk);
                if ($written === false || $written !== \strlen($chunk)) {
                    throw new RuntimeException("Failed writing TAR chunk for '{$entryName}'.");
                }
                $copied += $written;
            }
        } finally {
            \fclose($in);
        }

        if ($copied !== $size) {
            throw new RuntimeException("TAR entry size mismatch while streaming '{$entryName}'.");
        }

        $remainder = $size % 512;
        if ($remainder > 0) {
            \fwrite($out, \str_repeat("\0", 512 - $remainder));
        }
    }

    private function buildUstarHeader(string $entryName, int $size, int $mtime): string
    {
        $normalized = \ltrim(\str_replace('\\', '/', $entryName), '/');
        $nameField = $normalized;
        $prefixField = '';

        if (\strlen($normalized) > 100) {
            $slashPos = \strrpos(\substr($normalized, 0, 156), '/');
            if ($slashPos === false) {
                throw new RuntimeException("Archive path exceeds POSIX UStar limit: {$normalized}");
            }
            $prefixField = \substr($normalized, 0, $slashPos);
            $nameField = \substr($normalized, $slashPos + 1);
            if (\strlen($nameField) > 100 || \strlen($prefixField) > 155) {
                throw new RuntimeException("Archive path exceeds POSIX UStar 255-byte limit: {$normalized}");
            }
        }

        $header = \str_pad($nameField, 100, "\0")
            . \str_pad(\sprintf('%07o', 0644), 8, "\0")
            . \str_pad(\sprintf('%07o', 0), 8, "\0")
            . \str_pad(\sprintf('%07o', 0), 8, "\0")
            . \str_pad(\sprintf('%011o', $size), 12, "\0")
            . \str_pad(\sprintf('%011o', $mtime), 12, "\0")
            . '        ' // 8 spaces placeholder for checksum calculation
            . '0'
            . \str_repeat("\0", 100)
            . "ustar\0"
            . '00'
            . \str_repeat("\0", 32)
            . \str_repeat("\0", 32)
            . \str_repeat("\0", 8)
            . \str_repeat("\0", 8)
            . \str_pad($prefixField, 155, "\0")
            . \str_repeat("\0", 12);

        $checksum = 0;
        for ($i = 0; $i < 512; $i++) {
            $checksum += \ord($header[$i]);
        }

        $checksumField = \sprintf('%06o', $checksum) . "\0 ";

        return \substr_replace($header, $checksumField, 148, 8);
    }

    /**
     * @param resource $sourceStream
     */
    private function streamToFileAtomically(mixed $sourceStream, string $targetFile): string
    {
        $parentDir = \dirname($targetFile);
        $this->ensureDirectory($parentDir);

        $tmpFile = $targetFile . '.tmp.' . \bin2hex($this->randomizer->getBytes(4));
        $out = \fopen($tmpFile, 'wb');
        if (!\is_resource($out)) {
            throw new RuntimeException("Unable to open temporary file for atomic restore: {$tmpFile}");
        }

        $hashCtx = \hash_init('sha256');
        $flushOk = true;
        $closeOk = true;

        try {
            while (!\feof($sourceStream)) {
                $chunk = \fread($sourceStream, $this->streamChunkBytes);
                if ($chunk === false) {
                    throw new RuntimeException("Failed reading archive stream for '{$targetFile}'.");
                }
                if ($chunk === '') {
                    break;
                }
                \hash_update($hashCtx, $chunk);
                if (\fwrite($out, $chunk) !== \strlen($chunk)) {
                    throw new RuntimeException("Failed writing restored chunk for '{$targetFile}'.");
                }
            }
            $flushOk = \fflush($out);
        } finally {
            $closeOk = \fclose($out);
        }

        if (!$flushOk || !$closeOk) {
            if (\is_file($tmpFile)) {
                \unlink($tmpFile);
            }
            throw new RuntimeException("Failed flushing restored file '{$targetFile}'.");
        }

        $this->moveAtomically($tmpFile, $targetFile);

        return \hash_final($hashCtx);
    }

    /**
     * @param resource $in
     */
    private function streamBoundedBytesToFile(mixed $in, int $byteCount, string $targetFile): string
    {
        $parentDir = \dirname($targetFile);
        $this->ensureDirectory($parentDir);

        $tmpFile = $targetFile . '.tmp.' . \bin2hex($this->randomizer->getBytes(4));
        $out = \fopen($tmpFile, 'wb');
        if (!\is_resource($out)) {
            throw new RuntimeException("Unable to open temporary file for TAR restore: {$tmpFile}");
        }

        $hashCtx = \hash_init('sha256');
        $remaining = $byteCount;
        $flushOk = true;
        $closeOk = true;

        try {
            while ($remaining > 0) {
                $readLen = \min($remaining, $this->streamChunkBytes);
                $chunk = \fread($in, $readLen);
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException("Unexpected EOF while extracting '{$targetFile}' from TAR archive.");
                }
                \hash_update($hashCtx, $chunk);
                if (\fwrite($out, $chunk) !== \strlen($chunk)) {
                    throw new RuntimeException("Failed writing TAR extracted chunk to '{$targetFile}'.");
                }
                $remaining -= \strlen($chunk);
            }
            $flushOk = \fflush($out);
        } finally {
            $closeOk = \fclose($out);
        }

        if (!$flushOk || !$closeOk) {
            if (\is_file($tmpFile)) {
                \unlink($tmpFile);
            }
            throw new RuntimeException("Failed flushing TAR restored file '{$targetFile}'.");
        }

        $this->moveAtomically($tmpFile, $targetFile);

        return \hash_final($hashCtx);
    }

    /**
     * @param resource $in
     */
    private function skipTarPayload(mixed $in, int $fileSize): void
    {
        $totalSkip = $fileSize + (($fileSize % 512) > 0 ? (512 - ($fileSize % 512)) : 0);
        $this->discardBytes($in, $totalSkip);
    }

    /**
     * @param resource $in
     */
    private function skipTarPadding(mixed $in, int $fileSize): void
    {
        $remainder = $fileSize % 512;
        if ($remainder > 0) {
            $this->discardBytes($in, 512 - $remainder);
        }
    }

    /**
     * @param resource $in
     */
    private function discardBytes(mixed $in, int $bytes): void
    {
        $remaining = $bytes;
        while ($remaining > 0) {
            $chunk = \fread($in, \clamp($remaining, 1, 65_536));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $remaining -= \strlen($chunk);
        }
    }

    private function writeManifestSidecar(BackupManifest $manifest): void
    {
        $path = $this->backupDir . \DIRECTORY_SEPARATOR . $manifest->backupId . '.manifest.json';
        $tmp = $path . '.tmp.' . \bin2hex($this->randomizer->getBytes(4));
        $json = (string) \json_encode(
            $manifest->toArray(),
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
        );

        if (\file_put_contents($tmp, $json . "\n", \LOCK_EX) === false) {
            throw new RuntimeException("Failed writing backup sidecar manifest: {$path}");
        }

        $this->moveAtomically($tmp, $path);
    }

    private function moveAtomically(string $source, string $destination): void
    {
        $this->ensureDirectory(\dirname($destination));
        if (!\rename($source, $destination)) {
            if (!\copy($source, $destination)) {
                throw new RuntimeException("Failed moving staged file '{$source}' to '{$destination}'.");
            }
            \unlink($source);
        }
    }

    private function normalizeSafeRelativePath(string $rawPath): string
    {
        if (\str_contains($rawPath, "\0")) {
            throw new InvalidArgumentException('Null byte detected in backup path.');
        }

        $normalized = \trim(\str_replace('\\', '/', $rawPath));
        if ($normalized === '' || $normalized === '.') {
            return '';
        }

        if (\str_starts_with($normalized, '/') || \preg_match('/^[a-zA-Z]:/', $normalized) === 1) {
            throw new InvalidArgumentException("Backup paths must be relative to project root; got '{$rawPath}'.");
        }

        $segments = \explode('/', $normalized);
        $cleanSegments = [];
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                throw new InvalidArgumentException("Path traversal segment '..' is forbidden in backup path '{$rawPath}'.");
            }
            $cleanSegments[] = $seg;
        }

        return \implode('/', $cleanSegments);
    }

    private function toProjectRelativePath(string $absolutePath): ?string
    {
        $normRoot = \rtrim(\str_replace('\\', '/', $this->projectRoot), '/') . '/';
        $normFull = \str_replace('\\', '/', $absolutePath);

        if (!\str_starts_with(\strtolower($normFull), \strtolower($normRoot))) {
            return null;
        }

        return $this->normalizeSafeRelativePath(\substr($normFull, \strlen($normRoot)));
    }

    /**
     * Recognizes `.env`, `.env.local` and similar files, but not the example without passwords.
     */
    private static function isEnvFile(string $relPath): bool
    {
        return \preg_match('/^\.env(?!\.example$)(?:\..+)?$/Di', \basename($relPath)) === 1;
    }

    private function isExcludedRelativePath(string $relPath): bool
    {
        foreach ($this->excludedPrefixes as $prefix) {
            if ($prefix === '') {
                continue;
            }
            if ($relPath === $prefix || \str_starts_with($relPath, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $filters
     */
    private function matchesPathFilters(string $relPath, array $filters): bool
    {
        if ($filters === []) {
            return true;
        }

        return \array_any(
            $filters,
            static fn(string $filter): bool => $relPath === $filter || \str_starts_with($relPath, $filter . '/'),
        );
    }

    private function sanitizeLabel(string $rawLabel): string
    {
        $clean = \preg_replace('/[^a-zA-Z0-9_\-.]/', '-', \trim($rawLabel)) ?? '';
        $clean = \trim($clean, '-.');

        return $clean !== '' ? \substr($clean, 0, 40) : '';
    }

    private function sanitizeIdentifier(string $id, string $fieldName): string
    {
        $clean = \trim($id);
        if ($clean === '' || \preg_match('/^[a-zA-Z0-9_\-.]+$/', $clean) !== 1 || \str_contains($clean, '..')) {
            throw new InvalidArgumentException("Invalid {$fieldName}: '{$id}'.");
        }

        return $clean;
    }

    private function detectAtomVersion(): string
    {
        $aboutPath = \dirname(__DIR__, 2) . \DIRECTORY_SEPARATOR . 'AboutAtom.php';
        if (\is_file($aboutPath)) {
            $about = require $aboutPath;

            return Settings::of($about)->string('version', 'unknown');
        }

        return 'unknown';
    }

    private function ensureDirectory(string $dir): void
    {
        if (!\is_dir($dir) && !\mkdir($dir, 0750, true) && !\is_dir($dir)) {
            throw new RuntimeException("Unable to create updater directory: {$dir}");
        }
    }
}
