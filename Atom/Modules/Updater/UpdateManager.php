<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\DataBase\Database;
use Atom\DataBase\Migrations;
use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\TableDefinition;
use Atom\DateTime\DateTime;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\HttpFoundation\ResponseFormat;
use Atom\Log\T4LOG;
use Atom\Modules\ModuleMigrationRunner;
use Atom\Modules\Updater\Package\PackageArchive;
use Atom\Modules\Updater\Package\PackageInstaller;
use Atom\Modules\Updater\Package\PackageJournal;
use Atom\Modules\Updater\Package\PackageRecords;
use Atom\Modules\Updater\Package\PackageSettings;
use Atom\Modules\Updater\Package\PackageUpdates;
use Atom\Modules\Updater\Package\PackageUploads;
use Atom\Permission\PublicRoute;
use Atom\Security\ReplayGuard;
use Closure;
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
use Throwable;
use Time\Duration;

/**
 * Turnkey System Updater, Checkpointed Migration Upgrade/Downgrade & Backup facade (`Atom\Modules\Updater\UpdateManager`).
 *
 * Designed for seamless integration with external updater applications via:
 * 1. Direct PHP API (`$app->updater()` or `UpdateManager::fromProjectRoot($root)`)
 * 2. Atom CLI Terminal (`php atom.php update:run --json`, `update:downgrade --json`, `backup:create --json`, ...)
 * 3. Optional HMAC-SHA256 signed HTTP control endpoint (`POST /_atom/updater`, disabled by default)
 */
final class UpdateManager
{
    private const string CHECKPOINTS_TABLE = 'updater_checkpoints';

    private string $projectRoot;
    private bool $enabled;
    private string $checkpointDir;
    private string $tempDir;
    private bool $includeCoreDefault;
    private bool $includeModulesDefault;
    private bool $includeAppDefault;
    private bool $onlyEnabledModules;
    private bool $autoBackupBeforeUpgrade;
    private bool $autoRollbackOnFailure;
    private bool $clearCacheAfterUpdate;
    private bool $mirrorCheckpointsDb;
    private bool $endpointEnabled;
    private string $endpointPath;
    private string $safeTablePrefix;
    private BackupManager $backupManager;
    private UpdaterCrypto $archiveCrypto;
    private UpdaterCrypto $endpointCrypto;
    private Randomizer $randomizer;
    private PackageSettings $packageSettings;

    /**
     * @param array<string, mixed> $config Resolved `updater` configuration array
     */
    public function __construct(
        string $projectRoot,
        #[SensitiveParameter]
        array $config = [],
        private readonly PDO|Database|null $pdo = null,
        string $tablePrefix = '',
        private readonly bool $noDbMode = false,
    ) {
        $realRoot = \realpath($projectRoot);
        $this->projectRoot = $realRoot !== false ? $realRoot : \rtrim($projectRoot, '/\\');
        $this->safeTablePrefix = Database::sanitizePrefix($tablePrefix);
        $settings = Settings::of($config);
        $this->enabled = $settings->bool('on', true);

        $driver = $settings->section('driver');
        if ($driver->all() === [] && isset($config['default'])) {
            $chosen = $settings->section('choices')->all()[$settings->string('default')] ?? null;
            if (\is_array($chosen)) {
                $driver = Settings::of($chosen);
                $config['driver'] = $chosen;
            }
        }

        $defaultCheckpointDir = $this->projectRoot . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'backups' . \DIRECTORY_SEPARATOR . 'checkpoints';
        $defaultTempDir = $this->projectRoot . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'temp' . \DIRECTORY_SEPARATOR . 'updater';

        $this->checkpointDir = \rtrim($driver->string('checkpointPath', $defaultCheckpointDir), '/\\');
        $this->tempDir = \rtrim($driver->string('tempPath', $defaultTempDir), '/\\');

        $migrations = $settings->section('migrations');
        $this->includeCoreDefault = $migrations->bool('includeCore', true);
        $this->includeModulesDefault = $migrations->bool('includeModules', true);
        $this->includeAppDefault = $migrations->bool('includeApp', true);
        $this->onlyEnabledModules = $migrations->bool('onlyEnabledModules');
        $this->autoBackupBeforeUpgrade = $migrations->bool('autoBackupBeforeUpgrade', true);
        $this->autoRollbackOnFailure = $migrations->bool('autoRollbackOnFailure', true);
        $this->clearCacheAfterUpdate = $migrations->bool('clearCacheAfterUpdate', true);
        $this->mirrorCheckpointsDb = $migrations->bool('mirrorCheckpointsInDatabase', true);

        $encryption = $settings->section('backup')->section('encryption');
        $this->archiveCrypto = new UpdaterCrypto(
            secretKey: $encryption->string('secretKey'),
            keyId: $encryption->string('keyId', 'atom-upd-k1'),
        );

        $endpoint = $settings->section('endpoint');
        $this->endpointEnabled = $endpoint->bool('on');
        $this->endpointPath = '/' . \ltrim(\trim($endpoint->string('path', '/_atom/updater')), '/');
        $epSecret = $endpoint->string('secretKey', $encryption->string('secretKey'));
        $epKeyId = $endpoint->string('keyId', $encryption->string('keyId', 'atom-upd-k1'));
        $replaySec = \clamp($endpoint->int('replayWindowSeconds', 60), 5, 3600);

        $addresses = $endpoint->all()['allowedIps'] ?? null;

        $this->endpointCrypto = new UpdaterCrypto(
            secretKey: $epSecret,
            keyId: $epKeyId,
            replayWindow: Duration::fromSeconds($replaySec),
            allowedIps: \is_array($addresses) ? Settings::texts($addresses) : $endpoint->string('allowedIps'),
            replayGuard: ReplayGuard::shared('updater-replay'),
        );

        $this->backupManager = new BackupManager(
            projectRoot: $this->projectRoot,
            config: $config,
            pdo: $this->noDbMode ? null : $this->pdo,
            crypto: $this->archiveCrypto,
        );
        $this->randomizer = new Randomizer(new Secure());
        $this->packageSettings = PackageSettings::from(
            $settings->section('package')->all(),
            $settings->section('backup')->int('retentionCount', 10),
        );
    }

    /**
     * Instantiates an `UpdateManager` directly from a project root directory (loading `config/updater.php`
     * and connecting to the configured database unless `noDB` / `microservice` mode is active).
     */
    public static function fromProjectRoot(string $projectRoot, PDO|Database|null $pdo = null, ?string $tablePrefix = null): self
    {
        $realRoot = \realpath($projectRoot);
        $normRoot = $realRoot !== false ? $realRoot : \rtrim($projectRoot, '/\\');

        $updaterConfig = [];
        $noDb = false;
        $prefix = $tablePrefix ?? '';
        $resolvedPdo = $pdo;

        $envFile = $normRoot . \DIRECTORY_SEPARATOR . '.env';
        if (!Config::isLoaded('updater') && \is_file($envFile)) {
            try {
                Config::autoLoad($normRoot, false);
            } catch (Throwable) {
                // Fall back to direct config file loading when DB env vars are not yet provisioned
            }
        }

        if (Config::isLoaded('updater')) {
            $updaterConfig = Config::get('updater');
        } else {
            $updaterFile = $normRoot . \DIRECTORY_SEPARATOR . 'config' . \DIRECTORY_SEPARATOR . 'updater.php';
            if (\is_file($updaterFile)) {
                $updaterConfig = Settings::of(require $updaterFile)->all();
            }
        }

        if ($resolvedPdo === null) {
            if (Config::isLoaded('app') && Config::isLoaded('database')) {
                $appArr = Config::get('app');
                $dbArr = Config::get('database');

                $noDb = Atom::resolveMicroserviceMode($appArr)
                    || Atom::resolveFlag($appArr['noDB'] ?? false)
                    || Atom::resolveFlag($dbArr['noDB'] ?? false);

                if (!$noDb && isset($dbArr['driver']) && \is_array($dbArr['driver'])) {
                    $connection = Settings::of($dbArr['driver']);
                    $prefix = $tablePrefix ?? $connection->string('prefix');
                    $dt = new DateTime();
                    $dbClass = Database::resolveWrapperClass($dbArr);
                    $db = new $dbClass($dt, $connection->all());
                    $resolvedPdo = $db;
                }
            } else {
                $noDb = true;
            }
        } elseif ($tablePrefix === null && Config::isLoaded('database')) {
            $prefix = Settings::of(Config::get('database'))->section('driver')->string('prefix');
        }

        return new self(
            projectRoot: $normRoot,
            config: $updaterConfig,
            pdo: $resolvedPdo,
            tablePrefix: $prefix,
            noDbMode: $noDb,
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isEndpointEnabled(): bool
    {
        return $this->enabled && $this->endpointEnabled;
    }

    public function endpointPath(): string
    {
        return $this->endpointPath;
    }

    public function backups(): BackupManager
    {
        return $this->backupManager;
    }

    /**
     * Updates sent as a ZIP or RAR archive and confirmed with `UPDATER_PACKAGE_TOKEN`.
     *
     * @param (Closure(string, string, array<string, mixed>): bool)|null $events Saves severity, description and details of an event
     *     in the database, and returns false when events are off
     */
    public function packages(T4LOG $log, ?Closure $events = null): PackageUpdates
    {
        $this->assertUpdaterEnabled();
        $settings = $this->packageSettings;
        $records = new PackageRecords($this->backupManager->getBackupDirectory() . '/packages');

        return new PackageUpdates(
            settings: $settings,
            archive: new PackageArchive($settings),
            uploads: new PackageUploads($this->tempDir . '/packages', $settings->maxArchiveBytes),
            installer: new PackageInstaller($this->projectRoot, $settings, $records),
            records: $records,
            journal: new PackageJournal($this->projectRoot . '/runtime/log/updates.log', $log, $events),
            alone: $this->withUpdateLock(...),
            clearCache: fn(): int => $this->clearCacheAfterUpdate ? $this->clearRuntimeCaches() : 0,
        );
    }

    public function endpointCrypto(): UpdaterCrypto
    {
        return $this->endpointCrypto;
    }

    public function isDatabaseActive(): bool
    {
        return !$this->noDbMode && $this->pdo !== null;
    }

    /**
     * Returns comprehensive system, backup, checkpoint, and pending migration readiness diagnostics
     * for external updater inspection.
     *
     * @return array<string, mixed>
     */
    public function status(
        ?string $coreDir = null,
        ?string $appDir = null,
        ?string $modulesDir = null,
    ): array {
        $atomVersion = $this->detectAtomVersion();
        $pendingCore = [];
        $pendingModules = [];
        $pendingApp = [];
        $appliedCoreAndApp = [];
        $appliedModules = [];

        if ($this->isDatabaseActive()) {
            $migrations = $this->createMigrationsInstance();
            foreach ($migrations->status(true, true, $coreDir, $appDir) as $row) {
                if ($row['applied']) {
                    $appliedCoreAndApp[] = $row['migration'];
                } elseif ($row['scope'] === 'core') {
                    $pendingCore[] = $row['migration'];
                } else {
                    $pendingApp[] = $row['migration'];
                }
            }

            $modRunner = $this->createModuleMigrationRunner($modulesDir);
            foreach ($modRunner->status() as $mRow) {
                $label = $mRow['module'] . ':' . $mRow['migration'];
                if ($mRow['applied']) {
                    $appliedModules[] = $label;
                } else {
                    $pendingModules[] = $label;
                }
            }
        }

        $latestCheckpoint = $this->latestCheckpoint();
        $backups = $this->backupManager->listBackups(SortDirection::Descending);
        $latestBackup = \array_first($backups);

        return [
            'atomVersion' => $atomVersion,
            'phpVersion' => \PHP_VERSION,
            'updaterEnabled' => $this->enabled,
            'endpointEnabled' => $this->isEndpointEnabled(),
            'databaseActive' => $this->isDatabaseActive(),
            'pendingMigrations' => [
                'core' => $pendingCore,
                'modules' => $pendingModules,
                'app' => $pendingApp,
                'total' => \count($pendingCore) + \count($pendingModules) + \count($pendingApp),
            ],
            'appliedMigrations' => [
                'coreAndApp' => $appliedCoreAndApp,
                'modules' => $appliedModules,
                'total' => \count($appliedCoreAndApp) + \count($appliedModules),
            ],
            'backupsCount' => \count($backups),
            'latestBackup' => $latestBackup?->toArray(),
            'latestCheckpoint' => $latestCheckpoint?->toArray(),
        ];
    }

    /**
     * Creates a backup of critical Atom files, configurations, current migration snapshot,
     * and optional SQL database dump.
     *
     * @param list<string> $extraPaths
     */
    public function createBackup(
        BackupProfile|string|null $profile = null,
        array $extraPaths = [],
        ?bool $includeDatabaseDump = null,
        ?bool $encrypt = null,
        string $label = '',
        ?string $coreDir = null,
        ?string $appDir = null,
        ?string $modulesDir = null,
    ): BackupManifest {
        $this->assertUpdaterEnabled();

        $snapshot = $this->captureMigrationSnapshot($coreDir, $appDir, $modulesDir);

        return $this->backupManager->createBackup(
            profile: $profile,
            extraPaths: $extraPaths,
            includeDatabaseDump: $includeDatabaseDump,
            encrypt: $encrypt,
            label: $label,
            migrationSnapshot: $snapshot,
            atomVersion: $this->detectAtomVersion(),
        );
    }

    /**
     * @return list<BackupManifest>
     */
    public function listBackups(SortDirection $direction = SortDirection::Descending): array
    {
        return $this->backupManager->listBackups($direction);
    }

    public function verifyBackup(string $backupId): bool
    {
        return $this->backupManager->verifyBackup($backupId);
    }

    /**
     * @return list<string>
     */
    public function pruneBackups(?int $keepLatest = null): array
    {
        $this->assertUpdaterEnabled();
        return $this->backupManager->pruneBackups($keepLatest);
    }

    /**
     * Restores files/configs (and optionally the SQL database dump) from a backup archive inside an exclusive lock.
     *
     * @param list<string> $onlyPaths
     */
    public function restoreBackup(
        string $backupId,
        ?string $targetRoot = null,
        bool $restoreDatabase = false,
        array $onlyPaths = [],
    ): UpdateReport {
        $this->assertUpdaterEnabled();
        $startedNs = \hrtime(true);
        $currentVersion = $this->detectAtomVersion();

        return $this->withUpdateLock(function () use ($backupId, $targetRoot, $restoreDatabase, $onlyPaths, $startedNs, $currentVersion): UpdateReport {
            $result = $this->backupManager->restoreBackup(
                backupId: $backupId,
                targetRoot: $targetRoot,
                restoreDatabase: $restoreDatabase,
                onlyPaths: $onlyPaths,
            );

            $clearedCache = $this->clearCacheAfterUpdate ? $this->clearRuntimeCaches() : 0;
            $elapsedNs = \hrtime(true) - $startedNs;

            return new UpdateReport(
                success: true,
                action: 'backup:restore',
                updateId: $result['manifest']->backupId,
                fromVersion: $currentVersion,
                toVersion: $result['manifest']->atomVersion,
                duration: Duration::fromNanoseconds(\clamp($elapsedNs, 0, \PHP_INT_MAX)),
                backup: $result['manifest'],
                restoredFiles: $result['restoredFiles'],
                databaseRestored: $result['databaseRestored'],
                clearedCacheFiles: $clearedCache,
            );
        });
    }

    /**
     * Executes a checkpointed Atom database upgrade (`Core` -> `Modules` -> `App`), optionally creating
     * a pre-upgrade backup and automatically rolling back newly applied migrations if any step fails.
     */
    public function upgrade(
        ?string $targetVersion = null,
        ?string $updateId = null,
        ?bool $createBackup = null,
        BackupProfile|string|null $backupProfile = null,
        ?bool $includeDatabaseDump = null,
        ?bool $encryptBackup = null,
        ?bool $includeCore = null,
        ?bool $includeModules = null,
        ?bool $includeApp = null,
        ?string $moduleFilter = null,
        ?string $coreDir = null,
        ?string $appDir = null,
        ?string $modulesDir = null,
        bool $throwOnError = true,
    ): UpdateReport {
        $this->assertUpdaterEnabled();
        $startedNs = \hrtime(true);

        return $this->withUpdateLock(function () use (
            $targetVersion,
            $updateId,
            $createBackup,
            $backupProfile,
            $includeDatabaseDump,
            $encryptBackup,
            $includeCore,
            $includeModules,
            $includeApp,
            $moduleFilter,
            $coreDir,
            $appDir,
            $modulesDir,
            $throwOnError,
            $startedNs,
        ): UpdateReport {
            $fromVersion = $this->detectAtomVersion();
            $toVersion = $targetVersion !== null && \trim($targetVersion) !== '' ? \trim($targetVersion) : $fromVersion;
            $resolvedUpdateId = $updateId !== null && \trim($updateId) !== ''
                ? $this->sanitizeIdentifier($updateId, 'updateId')
                : 'upd_' . \gmdate('Ymd_His') . '_' . \bin2hex($this->randomizer->getBytes(4));

            $snapshot = $this->captureMigrationSnapshot($coreDir, $appDir, $modulesDir);
            $shouldBackup = $createBackup ?? $this->autoBackupBeforeUpgrade;
            $backupManifest = null;

            if ($shouldBackup) {
                $backupManifest = $this->backupManager->createBackup(
                    profile: $backupProfile,
                    includeDatabaseDump: $includeDatabaseDump,
                    encrypt: $encryptBackup,
                    label: $resolvedUpdateId,
                    migrationSnapshot: $snapshot,
                    atomVersion: $fromVersion,
                );
            }

            $nowUtc = \gmdate('Y-m-d\TH:i:s\Z');
            $checkpoint = new UpdateCheckpoint(
                updateId: $resolvedUpdateId,
                fromVersion: $fromVersion,
                toVersion: $toVersion,
                status: UpdateCheckpoint::STATUS_PENDING,
                createdAtUtc: $nowUtc,
                updatedAtUtc: $nowUtc,
                backupId: $backupManifest?->backupId,
                beforeCoreAndAppMigrations: $snapshot['coreAndApp'],
                beforeModuleMigrations: $snapshot['modules'],
            );
            $this->saveCheckpoint($checkpoint);

            $appliedCore = [];
            $appliedModules = [];
            $appliedApp = [];
            $rolledBackCoreAndApp = [];
            $rolledBackModules = [];

            $doCore = $includeCore ?? $this->includeCoreDefault;
            $doModules = $includeModules ?? $this->includeModulesDefault;
            $doApp = $includeApp ?? $this->includeAppDefault;

            try {
                if ($this->isDatabaseActive()) {
                    $migrations = $this->createMigrationsInstance();
                    $modRunner = $this->createModuleMigrationRunner($modulesDir);

                    if ($doCore) {
                        $appliedCore = $migrations->applyMigrations(
                            includeCore: true,
                            includeApp: false,
                            coreDir: $coreDir,
                            appDir: $appDir,
                        );
                    }

                    if ($doModules) {
                        if ($moduleFilter !== null && \trim($moduleFilter) !== '') {
                            $appliedModules = $modRunner->migrateUp(\trim($moduleFilter));
                        } elseif ($this->onlyEnabledModules) {
                            foreach ($this->resolveEnabledModuleNames() as $modName) {
                                $appliedModules = [...$appliedModules, ...$modRunner->migrateUp($modName)];
                            }
                        } else {
                            $appliedModules = $modRunner->migrateUp();
                        }
                    }

                    if ($doApp) {
                        $appliedApp = $migrations->applyMigrations(
                            includeCore: false,
                            includeApp: true,
                            coreDir: $coreDir,
                            appDir: $appDir,
                        );
                    }
                }
            } catch (Throwable $e) {
                if ($this->autoRollbackOnFailure && $this->isDatabaseActive()) {
                    $migrations = $this->createMigrationsInstance();
                    $modRunner = $this->createModuleMigrationRunner($modulesDir);

                    $newlyAppliedModules = \array_values(\array_diff(
                        $modRunner->listAppliedMigrations(),
                        $snapshot['modules'],
                    ));
                    $newlyAppliedCoreAndApp = \array_values(\array_diff(
                        $migrations->listAppliedMigrations(),
                        $snapshot['coreAndApp'],
                    ));

                    if ($newlyAppliedCoreAndApp !== []) {
                        try {
                            $rolledBackCoreAndApp = $migrations->rollbackSpecificMigrations(
                                \array_reverse($newlyAppliedCoreAndApp),
                                $coreDir,
                                $appDir,
                            );
                        } catch (Throwable) {
                        }
                    }

                    if ($newlyAppliedModules !== []) {
                        try {
                            $rolledBackModules = $modRunner->rollbackSpecificMigrations(
                                \array_reverse($newlyAppliedModules),
                            );
                        } catch (Throwable) {
                        }
                    }
                }

                $failedCheckpoint = new UpdateCheckpoint(
                    updateId: $resolvedUpdateId,
                    fromVersion: $fromVersion,
                    toVersion: $toVersion,
                    status: UpdateCheckpoint::STATUS_FAILED,
                    createdAtUtc: $nowUtc,
                    updatedAtUtc: \gmdate('Y-m-d\TH:i:s\Z'),
                    backupId: $backupManifest?->backupId,
                    beforeCoreAndAppMigrations: $snapshot['coreAndApp'],
                    beforeModuleMigrations: $snapshot['modules'],
                    appliedCoreMigrations: $appliedCore,
                    appliedModuleMigrations: $appliedModules,
                    appliedAppMigrations: $appliedApp,
                    rolledBackMigrations: [...$rolledBackCoreAndApp, ...$rolledBackModules],
                    notes: $e->getMessage(),
                );
                $this->saveCheckpoint($failedCheckpoint);

                $elapsedNs = \hrtime(true) - $startedNs;
                $failedReport = new UpdateReport(
                    success: false,
                    action: 'upgrade',
                    updateId: $resolvedUpdateId,
                    fromVersion: $fromVersion,
                    toVersion: $toVersion,
                    duration: Duration::fromNanoseconds(\clamp($elapsedNs, 0, \PHP_INT_MAX)),
                    backup: $backupManifest,
                    checkpoint: $failedCheckpoint,
                    appliedCoreMigrations: $appliedCore,
                    appliedModuleMigrations: $appliedModules,
                    appliedAppMigrations: $appliedApp,
                    rolledBackCoreAndAppMigrations: $rolledBackCoreAndApp,
                    rolledBackModuleMigrations: $rolledBackModules,
                    error: $e->getMessage(),
                );

                if ($throwOnError) {
                    throw new UpdaterException(
                        "Atom update '{$resolvedUpdateId}' failed: " . $e->getMessage(),
                        $failedReport,
                        $e,
                    );
                }

                return $failedReport;
            }

            $finalCheckpoint = new UpdateCheckpoint(
                updateId: $resolvedUpdateId,
                fromVersion: $fromVersion,
                toVersion: $toVersion,
                status: UpdateCheckpoint::STATUS_UPGRADED,
                createdAtUtc: $nowUtc,
                updatedAtUtc: \gmdate('Y-m-d\TH:i:s\Z'),
                backupId: $backupManifest?->backupId,
                beforeCoreAndAppMigrations: $snapshot['coreAndApp'],
                beforeModuleMigrations: $snapshot['modules'],
                appliedCoreMigrations: $appliedCore,
                appliedModuleMigrations: $appliedModules,
                appliedAppMigrations: $appliedApp,
            );
            $this->saveCheckpoint($finalCheckpoint);

            $clearedCache = $this->clearCacheAfterUpdate ? $this->clearRuntimeCaches() : 0;
            $elapsedNs = \hrtime(true) - $startedNs;

            return new UpdateReport(
                success: true,
                action: 'upgrade',
                updateId: $resolvedUpdateId,
                fromVersion: $fromVersion,
                toVersion: $toVersion,
                duration: Duration::fromNanoseconds(\clamp($elapsedNs, 0, \PHP_INT_MAX)),
                backup: $backupManifest,
                checkpoint: $finalCheckpoint,
                appliedCoreMigrations: $appliedCore,
                appliedModuleMigrations: $appliedModules,
                appliedAppMigrations: $appliedApp,
                clearedCacheFiles: $clearedCache,
            );
        });
    }

    /**
     * Downgrades a specific update checkpoint (or the most recent `'upgraded'` checkpoint, or `$steps` migrations),
     * rolling back its exact `App` -> `Modules` -> `Core` migrations in reverse order and optionally restoring
     * backed-up files/configurations or SQL dump.
     */
    public function downgrade(
        ?string $updateId = null,
        ?int $steps = null,
        bool $restoreFilesFromBackup = false,
        bool $restoreDatabaseDump = false,
        ?string $targetRestoreRoot = null,
        ?string $moduleFilter = null,
        ?string $coreDir = null,
        ?string $appDir = null,
        ?string $modulesDir = null,
    ): UpdateReport {
        $this->assertUpdaterEnabled();
        $startedNs = \hrtime(true);

        return $this->withUpdateLock(function () use (
            $updateId,
            $steps,
            $restoreFilesFromBackup,
            $restoreDatabaseDump,
            $targetRestoreRoot,
            $moduleFilter,
            $coreDir,
            $appDir,
            $modulesDir,
            $startedNs,
        ): UpdateReport {
            $currentVersion = $this->detectAtomVersion();
            $rolledBackCoreAndApp = [];
            $rolledBackModules = [];
            $restoredFiles = [];
            $dbRestored = false;
            $restoredManifest = null;

            // Step-count mode (explicit --steps=N without an updateId)
            if ($steps !== null && ($updateId === null || \trim($updateId) === '')) {
                $safeSteps = \clamp($steps, 1, 100_000);
                if ($this->isDatabaseActive()) {
                    if ($moduleFilter !== null && \trim($moduleFilter) !== '') {
                        $modRunner = $this->createModuleMigrationRunner($modulesDir);
                        $rolledBackModules = $modRunner->migrateDown(\trim($moduleFilter), $safeSteps);
                    } else {
                        $migrations = $this->createMigrationsInstance();
                        $rolledBackCoreAndApp = $migrations->rollbackMigrations($safeSteps, $coreDir, $appDir);
                        $modRunner = $this->createModuleMigrationRunner($modulesDir);
                        $rolledBackModules = $modRunner->migrateDown(null, $safeSteps);
                    }
                }

                $clearedCache = $this->clearCacheAfterUpdate ? $this->clearRuntimeCaches() : 0;
                $elapsedNs = \hrtime(true) - $startedNs;

                return new UpdateReport(
                    success: true,
                    action: 'downgrade',
                    updateId: 'steps_' . $safeSteps,
                    fromVersion: $currentVersion,
                    toVersion: $currentVersion,
                    duration: Duration::fromNanoseconds(\clamp($elapsedNs, 0, \PHP_INT_MAX)),
                    rolledBackCoreAndAppMigrations: $rolledBackCoreAndApp,
                    rolledBackModuleMigrations: $rolledBackModules,
                    clearedCacheFiles: $clearedCache,
                );
            }

            // Checkpoint-driven surgical downgrade
            $checkpoint = ($updateId !== null && \trim($updateId) !== '')
                ? $this->getCheckpoint($updateId)
                : $this->latestCheckpoint(UpdateCheckpoint::STATUS_UPGRADED);

            if ($checkpoint === null) {
                $elapsedNs = \hrtime(true) - $startedNs;
                return new UpdateReport(
                    success: true,
                    action: 'downgrade',
                    updateId: 'none',
                    fromVersion: $currentVersion,
                    toVersion: $currentVersion,
                    duration: Duration::fromNanoseconds(\clamp($elapsedNs, 0, \PHP_INT_MAX)),
                );
            }

            if ($restoreDatabaseDump && $checkpoint->backupId !== null) {
                $restoreResult = $this->backupManager->restoreBackup(
                    backupId: $checkpoint->backupId,
                    targetRoot: $targetRestoreRoot,
                    restoreDatabase: true,
                    onlyPaths: $restoreFilesFromBackup ? [] : ['__none__'],
                );
                $dbRestored = $restoreResult['databaseRestored'];
                $restoredManifest = $restoreResult['manifest'];
                if ($restoreFilesFromBackup) {
                    $restoredFiles = $restoreResult['restoredFiles'];
                }
            } else {
                if ($this->isDatabaseActive()) {
                    $migrations = $this->createMigrationsInstance();
                    $modRunner = $this->createModuleMigrationRunner($modulesDir);

                    if ($checkpoint->appliedAppMigrations !== []) {
                        $rolledBackCoreAndApp = [
                            ...$rolledBackCoreAndApp,
                            ...$migrations->rollbackSpecificMigrations(
                                \array_reverse($checkpoint->appliedAppMigrations),
                                $coreDir,
                                $appDir,
                            ),
                        ];
                    }

                    if ($checkpoint->appliedModuleMigrations !== []) {
                        $targetModuleLabels = \array_reverse($checkpoint->appliedModuleMigrations);
                        if ($moduleFilter !== null && \trim($moduleFilter) !== '') {
                            $prefixFilter = \trim($moduleFilter) . ':';
                            $targetModuleLabels = \array_values(\array_filter(
                                $targetModuleLabels,
                                static fn(string $lbl): bool => \str_starts_with($lbl, $prefixFilter),
                            ));
                        }
                        $rolledBackModules = $modRunner->rollbackSpecificMigrations($targetModuleLabels);
                    }

                    if ($checkpoint->appliedCoreMigrations !== []) {
                        $rolledBackCoreAndApp = [
                            ...$rolledBackCoreAndApp,
                            ...$migrations->rollbackSpecificMigrations(
                                \array_reverse($checkpoint->appliedCoreMigrations),
                                $coreDir,
                                $appDir,
                            ),
                        ];
                    }
                }

                if ($restoreFilesFromBackup && $checkpoint->backupId !== null) {
                    $restoreResult = $this->backupManager->restoreBackup(
                        backupId: $checkpoint->backupId,
                        targetRoot: $targetRestoreRoot,
                        restoreDatabase: false,
                    );
                    $restoredFiles = $restoreResult['restoredFiles'];
                    $restoredManifest = $restoreResult['manifest'];
                }
            }

            $updatedCheckpoint = $checkpoint->withStatus(
                status: UpdateCheckpoint::STATUS_DOWNGRADED,
                rolledBackMigrations: [...$rolledBackCoreAndApp, ...$rolledBackModules],
            );
            $this->saveCheckpoint($updatedCheckpoint);

            $clearedCache = $this->clearCacheAfterUpdate ? $this->clearRuntimeCaches() : 0;
            $elapsedNs = \hrtime(true) - $startedNs;

            return new UpdateReport(
                success: true,
                action: 'downgrade',
                updateId: $updatedCheckpoint->updateId,
                fromVersion: $updatedCheckpoint->toVersion,
                toVersion: $updatedCheckpoint->fromVersion,
                duration: Duration::fromNanoseconds(\clamp($elapsedNs, 0, \PHP_INT_MAX)),
                backup: $restoredManifest,
                checkpoint: $updatedCheckpoint,
                rolledBackCoreAndAppMigrations: $rolledBackCoreAndApp,
                rolledBackModuleMigrations: $rolledBackModules,
                restoredFiles: $restoredFiles,
                databaseRestored: $dbRestored,
                clearedCacheFiles: $clearedCache,
            );
        });
    }

    /**
     * Lists all recorded `UpdateCheckpoint` snapshots sorted by `\SortDirection`.
     *
     * @return list<UpdateCheckpoint>
     */
    public function listCheckpoints(SortDirection $direction = SortDirection::Descending): array
    {
        /** @var array<string, UpdateCheckpoint> $byId */
        $byId = [];

        if (\is_dir($this->checkpointDir)) {
            $entries = \scandir($this->checkpointDir);
            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if (!\str_ends_with($entry, '.json')) {
                        continue;
                    }
                    $path = $this->checkpointDir . \DIRECTORY_SEPARATOR . $entry;
                    if (!\is_file($path)) {
                        continue;
                    }
                    $raw = \file_get_contents($path);
                    if ($raw === false || !\json_validate($raw)) {
                        continue;
                    }
                    $decoded = \json_decode($raw, true);
                    if (\is_array($decoded) && isset($decoded['updateId'])) {
                        try {
                            $cp = UpdateCheckpoint::fromArray($decoded);
                        } catch (InvalidArgumentException) {
                            continue;
                        }
                        $byId[$cp->updateId] = $cp;
                    }
                }
            }
        }

        if ($this->mirrorCheckpointsDb && $this->isDatabaseActive()) {
            foreach ($this->fetchCheckpointsFromDatabase() as $dbCp) {
                $byId[$dbCp->updateId] ??= $dbCp;
            }
        }

        $list = \array_values($byId);
        \usort(
            $list,
            static fn(UpdateCheckpoint $a, UpdateCheckpoint $b): int => $direction === SortDirection::Ascending
                ? ($a->createdAtUtc <=> $b->createdAtUtc ?: $a->updateId <=> $b->updateId)
                : ($b->createdAtUtc <=> $a->createdAtUtc ?: $b->updateId <=> $a->updateId),
        );

        return $list;
    }

    /**
     * Returns the most recent `UpdateCheckpoint` (optionally filtered by `$status`).
     */
    public function latestCheckpoint(?string $status = null): ?UpdateCheckpoint
    {
        $all = $this->listCheckpoints(SortDirection::Descending);
        if ($status === null) {
            return \array_first($all);
        }

        return \array_find(
            $all,
            static fn(UpdateCheckpoint $cp): bool => $cp->status === $status,
        );
    }

    /**
     * Loads a specific `UpdateCheckpoint` by its `updateId`.
     */
    public function getCheckpoint(string $updateId): UpdateCheckpoint
    {
        $safeId = $this->sanitizeIdentifier($updateId, 'updateId');
        $path = $this->checkpointDir . \DIRECTORY_SEPARATOR . $safeId . '.json';

        if (\is_file($path)) {
            $raw = \file_get_contents($path);
            if ($raw !== false && \json_validate($raw)) {
                $decoded = \json_decode($raw, true);
                if (\is_array($decoded)) {
                    return UpdateCheckpoint::fromArray($decoded);
                }
            }
        }

        if ($this->mirrorCheckpointsDb && $this->isDatabaseActive()) {
            $found = \array_find(
                $this->fetchCheckpointsFromDatabase(),
                static fn(UpdateCheckpoint $cp): bool => $cp->updateId === $safeId,
            );
            if ($found !== null) {
                return $found;
            }
        }

        throw new RuntimeException("Update checkpoint '{$safeId}' was not found.");
    }

    /**
     * Handles an authenticated HMAC-SHA256 HTTP request from a remote updater program (`POST /_atom/updater`).
     *
     * @return array<string, mixed>
     */
    public function handleHttpRequest(Request $request, Response $response): array
    {
        if (!$this->isEndpointEnabled()) {
            throw new ForbiddenException('Atom Updater HTTP endpoint is disabled.');
        }

        $this->endpointCrypto->assertAuthorizedRequest($request);
        $response->lockFormat(ResponseFormat::Json, strict: true);

        $rawBody = $request->getRawBody();
        $payload = [];
        if ($rawBody !== '') {
            if (!\json_validate($rawBody)) {
                throw new InvalidArgumentException('Updater HTTP request payload must be valid JSON.');
            }
            $decoded = \json_decode($rawBody, true);
            $payload = \is_array($decoded) ? $decoded : [];
        }

        $action = \strtolower(\trim(self::textOf($payload, 'action') ?? 'status'));

        return match ($action) {
            'status' => $this->status(),
            'upgrade', 'update:run', 'update:upgrade' => $this->upgrade(
                targetVersion: self::textOf($payload, 'targetVersion'),
                updateId: self::textOf($payload, 'updateId'),
                createBackup: isset($payload['createBackup']) ? (bool) $payload['createBackup'] : null,
                backupProfile: self::textOf($payload, 'backupProfile'),
                includeDatabaseDump: isset($payload['includeDatabaseDump']) ? (bool) $payload['includeDatabaseDump'] : null,
                encryptBackup: isset($payload['encryptBackup']) ? (bool) $payload['encryptBackup'] : null,
                includeCore: isset($payload['includeCore']) ? (bool) $payload['includeCore'] : null,
                includeModules: isset($payload['includeModules']) ? (bool) $payload['includeModules'] : null,
                includeApp: isset($payload['includeApp']) ? (bool) $payload['includeApp'] : null,
                moduleFilter: self::textOf($payload, 'module'),
                throwOnError: false,
            )->toArray(),
            'downgrade', 'rollback', 'update:downgrade', 'update:rollback' => $this->downgrade(
                updateId: self::textOf($payload, 'updateId'),
                steps: self::numberOf($payload, 'steps'),
                restoreFilesFromBackup: (bool) ($payload['restoreFiles'] ?? false),
                restoreDatabaseDump: (bool) ($payload['restoreDatabase'] ?? false),
                moduleFilter: self::textOf($payload, 'module'),
            )->toArray(),
            'backup:create', 'backup' => $this->createBackup(
                profile: self::textOf($payload, 'profile'),
                extraPaths: self::pathsOf($payload, 'extraPaths'),
                includeDatabaseDump: isset($payload['includeDatabaseDump']) ? (bool) $payload['includeDatabaseDump'] : null,
                encrypt: isset($payload['encrypt']) ? (bool) $payload['encrypt'] : null,
                label: self::textOf($payload, 'label') ?? '',
            )->toArray(),
            'backup:list' => [
                'backups' => \array_map(
                    static fn(BackupManifest $m): array => $m->toArray(),
                    $this->listBackups(),
                ),
            ],
            'backup:verify' => [
                'backupId' => self::textOf($payload, 'backupId') ?? '',
                'verified' => $this->verifyBackup(self::textOf($payload, 'backupId') ?? ''),
            ],
            'backup:restore' => $this->restoreBackup(
                backupId: self::textOf($payload, 'backupId') ?? '',
                restoreDatabase: (bool) ($payload['restoreDatabase'] ?? false),
                onlyPaths: self::pathsOf($payload, 'onlyPaths'),
            )->toArray(),
            'backup:prune' => [
                'deleted' => $this->pruneBackups(self::numberOf($payload, 'keep')),
            ],
            'checkpoints', 'update:checkpoints' => [
                'checkpoints' => \array_map(
                    static fn(UpdateCheckpoint $cp): array => $cp->toArray(),
                    $this->listCheckpoints(),
                ),
            ],
            default => throw new InvalidArgumentException("Unsupported Atom Updater action: '{$action}'."),
        };
    }

    /**
     * @param array<array-key, mixed> $payload
     * @throws InvalidArgumentException When the value has no text, because ignoring it could widen the action
     */
    private static function textOf(array $payload, string $name): ?string
    {
        $value = $payload[$name] ?? null;
        if ($value !== null && !\is_scalar($value)) {
            throw new InvalidArgumentException("Updater parameter '{$name}' must be a text or a number.");
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private static function numberOf(array $payload, string $name): ?int
    {
        $text = self::textOf($payload, $name);

        return $text === null ? null : (int) $text;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return list<string>
     * @throws InvalidArgumentException When the value is not a list, because no list means all files
     */
    private static function pathsOf(array $payload, string $name): array
    {
        $paths = $payload[$name] ?? [];

        return \is_array($paths) ? Settings::texts($paths) : throw new InvalidArgumentException("Updater parameter '{$name}' must be a list.");
    }

    /**
     * Registers the optional signed HTTP control endpoint on `Atom\Router` when `updater.endpoint.on` is enabled.
     */
    public function registerRoutes(Atom $app): void
    {
        if (!$this->isEndpointEnabled()) {
            return;
        }

        $self = $this;
        $app->router->post(
            $this->endpointPath,
            #[PublicRoute] static fn(Request $req, Response $res): array => $self->handleHttpRequest($req, $res),
        );
    }

    /**
     * Clears compiled files inside `runtime/cache`, returning the count of removed cache files.
     */
    public function clearRuntimeCaches(): int
    {
        $cacheDir = $this->projectRoot . \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'cache';
        if (!\is_dir($cacheDir)) {
            return 0;
        }

        $removed = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo && $item->isFile() && $item->getFilename() !== '.gitkeep') {
                if (\unlink($item->getPathname())) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withUpdateLock(callable $callback): mixed
    {
        $this->ensureDirectory($this->tempDir);
        $lockFile = $this->tempDir . \DIRECTORY_SEPARATOR . 'updater.lock';
        $handle = \fopen($lockFile, 'c+');
        if (!\is_resource($handle)) {
            throw new RuntimeException("Unable to open updater lock file: {$lockFile}");
        }

        if (!\flock($handle, \LOCK_EX | \LOCK_NB)) {
            \fclose($handle);
            throw new RuntimeException('Another Atom update or backup restore operation is currently in progress.');
        }

        try {
            \ftruncate($handle, 0);
            \fwrite($handle, (string) \getmypid() . '|' . \gmdate('Y-m-d\TH:i:s\Z'));
            \fflush($handle);
            $result = $callback();
        } finally {
            \flock($handle, \LOCK_UN);
            \fclose($handle);
        }

        return $result;
    }

    /**
     * @return array{coreAndApp: list<string>, modules: list<string>}
     */
    private function captureMigrationSnapshot(
        ?string $coreDir = null,
        ?string $appDir = null,
        ?string $modulesDir = null,
    ): array {
        if (!$this->isDatabaseActive()) {
            return ['coreAndApp' => [], 'modules' => []];
        }

        $migrations = $this->createMigrationsInstance();
        $modRunner = $this->createModuleMigrationRunner($modulesDir);

        return [
            'coreAndApp' => $migrations->listAppliedMigrations(),
            'modules' => $modRunner->listAppliedMigrations(),
        ];
    }

    private function createMigrationsInstance(): Migrations
    {
        if ($this->pdo === null) {
            throw new RuntimeException('Database PDO connection is not available for SQL migrations.');
        }

        $dt = new DateTime();
        $db = $this->store($this->pdo);

        Atom::$ROOT_DIR = $this->projectRoot . \DIRECTORY_SEPARATOR;

        $migrations = new Migrations($db, $dt);
        if ($this->safeTablePrefix !== '') {
            $migrations->config['prefix'] = $this->safeTablePrefix;
        }

        return $migrations;
    }

    private function createModuleMigrationRunner(?string $modulesDir = null): ModuleMigrationRunner
    {
        if ($this->pdo === null) {
            throw new RuntimeException('Database PDO connection is not available for module migrations.');
        }

        $resolvedDir = $modulesDir ?? ($this->projectRoot . \DIRECTORY_SEPARATOR . 'Atom' . \DIRECTORY_SEPARATOR . 'Modules');

        return new ModuleMigrationRunner($this->pdo, $this->safeTablePrefix, $resolvedDir);
    }

    /**
     * @return list<string>
     */
    private function resolveEnabledModuleNames(): array
    {
        $modulCfg = [];
        if (Config::isLoaded('modul')) {
            $modulCfg = Config::get('modul');
        } else {
            $modulFile = $this->projectRoot . \DIRECTORY_SEPARATOR . 'config' . \DIRECTORY_SEPARATOR . 'modul.php';
            if (\is_file($modulFile)) {
                $loaded = require $modulFile;
                $modulCfg = \is_array($loaded) ? $loaded : [];
            }
        }

        $enabledSection = \is_array($modulCfg['enabled'] ?? null) ? $modulCfg['enabled'] : [];
        $names = [];
        foreach ($enabledSection as $modName => $flag) {
            if (\is_string($modName) && Atom::resolveFlag($flag)) {
                $names[] = $modName;
            }
        }

        return $names;
    }

    private function saveCheckpoint(UpdateCheckpoint $checkpoint): void
    {
        $this->ensureDirectory($this->checkpointDir);
        $target = $this->checkpointDir . \DIRECTORY_SEPARATOR . $checkpoint->updateId . '.json';
        $tmp = $target . '.tmp.' . \bin2hex($this->randomizer->getBytes(4));
        $json = (string) \json_encode(
            $checkpoint->toArray(),
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
        );

        if (\file_put_contents($tmp, $json . "\n", \LOCK_EX) === false) {
            throw new RuntimeException("Failed saving update checkpoint: {$target}");
        }

        if (!\rename($tmp, $target)) {
            if (!\copy($tmp, $target)) {
                throw new RuntimeException("Failed committing update checkpoint file: {$target}");
            }
            \unlink($tmp);
        }

        if ($this->mirrorCheckpointsDb && $this->isDatabaseActive()) {
            try {
                $this->persistCheckpointToDatabase($checkpoint);
            } catch (Throwable) {
                // Keep filesystem checkpoint authoritative if DB connection is mid-recovery
            }
        }
    }

    /**
     * Connection that adds the configured table prefix.
     */
    private function store(PDO|Database $pdo): Database
    {
        return ($pdo instanceof PDO ? Database::fromExistingPdo($pdo) : $pdo)->withPrefix($this->safeTablePrefix);
    }

    private function ensureCheckpointsTable(Database $store): void
    {
        SchemaBuilder::forDatabase($store)->createTable(self::CHECKPOINTS_TABLE, static function (TableDefinition $table): void {
            $table->string('update_id', 120)->collation(Collation::Ascii)->primary();
            $table->string('from_version', 64)->collation(Collation::Ascii);
            $table->string('to_version', 64)->collation(Collation::Ascii);
            $table->string('status', 32)->collation(Collation::Ascii);
            $table->string('backup_id', 160)->collation(Collation::Ascii)->nullable();
            $table->json('payload_json');
            $table->string('created_at', 40)->collation(Collation::Ascii);
            $table->string('updated_at', 40)->collation(Collation::Ascii);
        });
    }

    private function persistCheckpointToDatabase(UpdateCheckpoint $checkpoint): void
    {
        if ($this->pdo === null) {
            return;
        }

        $store = $this->store($this->pdo);
        $this->ensureCheckpointsTable($store);
        $store->upsertRow(self::CHECKPOINTS_TABLE, [
            'update_id' => $checkpoint->updateId,
            'from_version' => $checkpoint->fromVersion,
            'to_version' => $checkpoint->toVersion,
            'status' => $checkpoint->status,
            'backup_id' => $checkpoint->backupId,
            'payload_json' => $checkpoint->toArray(),
            'created_at' => $checkpoint->createdAtUtc,
            'updated_at' => $checkpoint->updatedAtUtc,
        ], ['update_id'], ['status', 'backup_id', 'payload_json', 'updated_at']);
    }

    /**
     * @return list<UpdateCheckpoint>
     */
    private function fetchCheckpointsFromDatabase(): array
    {
        if ($this->pdo === null) {
            return [];
        }

        try {
            $store = $this->store($this->pdo);
            $this->ensureCheckpointsTable($store);

            $items = [];
            foreach ($store->pluck(self::CHECKPOINTS_TABLE, 'payload_json', limit: 0) as $payload) {
                $decoded = \is_string($payload) ? \json_decode($payload, true) : $payload;
                if (\is_array($decoded)) {
                    try {
                        $items[] = UpdateCheckpoint::fromArray($decoded);
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                }
            }

            return $items;
        } catch (Throwable) {
            return [];
        }
    }

    private function assertUpdaterEnabled(): void
    {
        if (!$this->enabled) {
            throw new RuntimeException('Atom Updater subsystem is disabled via UPDATER_ON=false.');
        }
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
            return Settings::of(require $aboutPath)->string('version', 'unknown');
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
