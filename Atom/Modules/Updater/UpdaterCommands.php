<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\Config\Settings;
use Atom\Terminal\Terminal;
use InvalidArgumentException;

/**
 * Commands `update:*`, `backup:*` and `updater:key-generate`.
 */
final readonly class UpdaterCommands
{
    public function register(Terminal $terminal): Terminal
    {
        return $terminal
            ->withCommand('update:status', $this->status(...), 'Show updater readiness, pending DB migrations, latest checkpoint, and backup summary (`[--json]`)')
            ->withCommand('update:run', $this->upgrade(...), 'Run checkpointed DB migration upgrade with optional backup (`[--to=ver] [--no-backup] [--profile=essential|full] [--with-db-dump] [--json]`)')
            ->withCommand('update:upgrade', $this->upgrade(...), 'Alias for update:run')
            ->withCommand('update:downgrade', $this->downgrade(...), 'Downgrade DB migrations for an update checkpoint or N steps (`[--id=upd_...] [--steps=N] [--restore-files] [--restore-db] [--json]`)')
            ->withCommand('update:rollback', $this->downgrade(...), 'Alias for update:downgrade')
            ->withCommand('update:packages', $this->packages(...), 'List updates sent as archives by agents (`[--json]`)')
            ->withCommand('update:undo', $this->undoPackage(...), 'Take back an update sent as an archive (`update:undo <pkg_...> [--force] [--json]`)')
            ->withCommand('updater:token-generate', $this->generateToken(...), 'Draw a long UPDATER_PACKAGE_TOKEN for updates sent as archives (`[--json]`)')
            ->withCommand('update:checkpoints', $this->checkpoints(...), 'List recorded update checkpoints (`[--json]`)')
            ->withCommand('backup:create', $this->createBackup(...), 'Create backup of configs, .env, migrations, and files (`[--profile=essential|full] [--with-db-dump] [--encrypt] [--label=tag] [--json]`)')
            ->withCommand('backup:list', $this->listBackups(...), 'List available backup archives in runtime/backups (`[--json]`)')
            ->withCommand('backup:verify', $this->verifyBackup(...), 'Verify SHA-256 and AEAD integrity of a backup (`backup:verify <backupId> [--json]`)', self::backupIds(...))
            ->withCommand('backup:restore', $this->restoreBackup(...), 'Restore files/configs and optional DB dump from backup (`backup:restore <backupId> [--with-db] [--only=config,.env] [--json]`)', self::backupIds(...))
            ->withCommand('backup:prune', $this->pruneBackups(...), 'Prune old backup archives keeping N newest (`[--keep=10] [--json]`)')
            ->withCommand('updater:key-generate', $this->generateKey(...), 'Generate a cryptographically secure 256-bit UPDATER_SECRET_KEY (`[--json]`)');
    }

    /**
     * @param list<string> $args
     */
    public function status(array $args, Terminal $terminal): int
    {
        $status = self::manager($terminal)->status();
        $terminal->returnValue($status);

        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($status, \in_array('--pretty', $args, true));
            return 0;
        }

        $pending = \is_array($status['pendingMigrations'] ?? null) ? $status['pendingMigrations'] : [];
        $known = Settings::of($status);
        $latestCp = \is_array($status['latestCheckpoint'] ?? null) ? $known->section('latestCheckpoint') : null;
        $latestBkp = \is_array($status['latestBackup'] ?? null) ? $known->section('latestBackup') : null;

        $terminal->table(
            ['Property', 'Value'],
            [
                ['Atom Version', $known->string('atomVersion', 'unknown')],
                ['Updater Enabled', !empty($status['updaterEnabled']) ? 'YES' : 'NO'],
                ['HTTP Endpoint', !empty($status['endpointEnabled']) ? 'ENABLED' : 'disabled (CLI/PHP only)'],
                ['Database Active', !empty($status['databaseActive']) ? 'YES' : 'noDB / stateless'],
                ['Pending Core Migrations', (string) \count((array) ($pending['core'] ?? []))],
                ['Pending Module Migrations', (string) \count((array) ($pending['modules'] ?? []))],
                ['Pending App Migrations', (string) \count((array) ($pending['app'] ?? []))],
                ['Backups Stored', $known->string('backupsCount', '0')],
                ['Latest Backup', $latestBkp !== null ? $latestBkp->string('backupId', '-') : 'none'],
                ['Latest Checkpoint', $latestCp !== null ? ($latestCp->string('updateId', '-') . ' [' . $latestCp->string('status') . ']') : 'none'],
            ],
        );

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function upgrade(array $args, Terminal $terminal): int
    {
        $json = \in_array('--json', $args, true);
        $pretty = \in_array('--pretty', $args, true);
        $targetVersion = null;
        $updateId = null;
        $createBackup = null;
        $profile = null;
        $withDbDump = null;
        $encrypt = null;
        $moduleFilter = null;
        $includeCore = null;
        $includeModules = null;
        $includeApp = null;

        foreach ($args as $arg) {
            if (\str_starts_with($arg, '--to=')) {
                $targetVersion = \substr($arg, 5);
            } elseif (\str_starts_with($arg, '--id=')) {
                $updateId = \substr($arg, 5);
            } elseif ($arg === '--no-backup') {
                $createBackup = false;
            } elseif ($arg === '--backup') {
                $createBackup = true;
            } elseif (\str_starts_with($arg, '--profile=')) {
                $profile = \substr($arg, 10);
            } elseif ($arg === '--with-db-dump') {
                $withDbDump = true;
            } elseif ($arg === '--encrypt') {
                $encrypt = true;
            } elseif (\str_starts_with($arg, '--module=')) {
                $moduleFilter = \substr($arg, 9);
            } elseif ($arg === '--core-only') {
                $includeCore = true;
                $includeModules = false;
                $includeApp = false;
            } elseif ($arg === '--modules-only') {
                $includeCore = false;
                $includeModules = true;
                $includeApp = false;
            } elseif ($arg === '--app-only') {
                $includeCore = false;
                $includeModules = false;
                $includeApp = true;
            }
        }

        $report = self::manager($terminal)->upgrade(
            targetVersion: $targetVersion,
            updateId: $updateId,
            createBackup: $createBackup,
            backupProfile: $profile,
            includeDatabaseDump: $withDbDump,
            encryptBackup: $encrypt,
            includeCore: $includeCore,
            includeModules: $includeModules,
            includeApp: $includeApp,
            moduleFilter: $moduleFilter,
            throwOnError: false,
        );

        $data = $report->toArray();
        $terminal->returnValue($data);

        if ($json) {
            $terminal->writeJson($data, $pretty);
            return $report->success ? 0 : 1;
        }

        if (!$report->success) {
            $terminal->error(\sprintf("Update '%s' failed: %s", $report->updateId, (string) $report->error));
            return 1;
        }

        $totalApplied = \count($report->appliedCoreMigrations)
            + \count($report->appliedModuleMigrations)
            + \count($report->appliedAppMigrations);

        $terminal->success(\sprintf(
            "Update '%s' completed (applied %d migration(s)%s).",
            $report->updateId,
            $totalApplied,
            $report->backup !== null ? ', backup: ' . $report->backup->backupId : '',
        ));

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function downgrade(array $args, Terminal $terminal): int
    {
        $json = \in_array('--json', $args, true);
        $pretty = \in_array('--pretty', $args, true);
        $updateId = null;
        $steps = null;
        $restoreFiles = false;
        $restoreDb = false;
        $moduleFilter = null;

        foreach ($args as $arg) {
            if (\str_starts_with($arg, '--id=')) {
                $updateId = \substr($arg, 5);
            } elseif (\str_starts_with($arg, '--steps=')) {
                $steps = \max(1, (int) \substr($arg, 8));
            } elseif ($arg === '--restore-files') {
                $restoreFiles = true;
            } elseif ($arg === '--restore-db') {
                $restoreDb = true;
            } elseif (\str_starts_with($arg, '--module=')) {
                $moduleFilter = \substr($arg, 9);
            } elseif (!\str_starts_with($arg, '--') && $updateId === null) {
                $updateId = $arg;
            }
        }

        $report = self::manager($terminal)->downgrade(
            updateId: $updateId,
            steps: $steps,
            restoreFilesFromBackup: $restoreFiles,
            restoreDatabaseDump: $restoreDb,
            moduleFilter: $moduleFilter,
        );

        $data = $report->toArray();
        $terminal->returnValue($data);

        if ($json) {
            $terminal->writeJson($data, $pretty);
            return 0;
        }

        $totalRolledBack = \count($report->rolledBackCoreAndAppMigrations) + \count($report->rolledBackModuleMigrations);
        $terminal->success(\sprintf(
            "Downgrade '%s' completed (rolled back %d migration(s), restored %d file(s)%s).",
            $report->updateId,
            $totalRolledBack,
            \count($report->restoredFiles),
            $report->databaseRestored ? ', SQL dump restored' : '',
        ));

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function checkpoints(array $args, Terminal $terminal): int
    {
        $checkpoints = self::manager($terminal)->listCheckpoints();
        $serialized = \array_map(static fn(UpdateCheckpoint $cp): array => $cp->toArray(), $checkpoints);
        $terminal->returnValue($serialized);

        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($serialized, \in_array('--pretty', $args, true));
            return 0;
        }

        if ($checkpoints === []) {
            $terminal->info('No update checkpoints recorded.');
            return 0;
        }

        $rows = [];
        foreach ($checkpoints as $cp) {
            $rows[] = [
                $cp->updateId,
                $cp->fromVersion . ' -> ' . $cp->toVersion,
                \strtoupper($cp->status),
                (string) $cp->totalAppliedCount(),
                $cp->backupId ?? '-',
                $cp->updatedAtUtc,
            ];
        }
        $terminal->table(['Update ID', 'Versions', 'Status', 'Migrations', 'Backup ID', 'Updated UTC'], $rows);

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function createBackup(array $args, Terminal $terminal): int
    {
        $json = \in_array('--json', $args, true);
        $pretty = \in_array('--pretty', $args, true);
        $profile = null;
        $extraPaths = [];
        $withDbDump = null;
        $encrypt = null;
        $label = '';

        foreach ($args as $arg) {
            if (\str_starts_with($arg, '--profile=')) {
                $profile = \substr($arg, 10);
            } elseif (\str_starts_with($arg, '--path=')) {
                $parts = \array_filter(\array_map(\trim(...), \explode(',', \substr($arg, 7))), static fn(string $p): bool => $p !== '');
                $extraPaths = [...$extraPaths, ...\array_values($parts)];
            } elseif ($arg === '--with-db-dump') {
                $withDbDump = true;
            } elseif ($arg === '--encrypt') {
                $encrypt = true;
            } elseif ($arg === '--no-encrypt') {
                $encrypt = false;
            } elseif (\str_starts_with($arg, '--label=')) {
                $label = \substr($arg, 8);
            }
        }

        $manifest = self::manager($terminal)->createBackup(
            profile: $profile,
            extraPaths: $extraPaths,
            includeDatabaseDump: $withDbDump,
            encrypt: $encrypt,
            label: $label,
        );

        $data = $manifest->toArray();
        $terminal->returnValue($data);

        if ($json) {
            $terminal->writeJson($data, $pretty);
            return 0;
        }

        $terminal->success(\sprintf(
            "Created backup '%s' (%s, %d file(s), %d bytes%s).",
            $manifest->backupId,
            $manifest->profile->value,
            $manifest->filesCount(),
            $manifest->archiveSizeBytes,
            $manifest->encrypted ? ', AEAD encrypted' : '',
        ));
        if ($manifest->skippedSecrets !== []) {
            $terminal->warn(\sprintf(
                '%s was left out, because the backup is not encrypted. Set UPDATER_SECRET_KEY and use --encrypt to include it.',
                \implode(', ', $manifest->skippedSecrets),
            ));
        }

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function listBackups(array $args, Terminal $terminal): int
    {
        $backups = self::manager($terminal)->listBackups();
        $serialized = \array_map(static fn(BackupManifest $m): array => $m->toArray(), $backups);
        $terminal->returnValue($serialized);

        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($serialized, \in_array('--pretty', $args, true));
            return 0;
        }

        if ($backups === []) {
            $terminal->info('No backup archives found in runtime/backups.');
            return 0;
        }

        $rows = [];
        foreach ($backups as $m) {
            $rows[] = [
                $m->backupId,
                $m->profile->value,
                (string) $m->filesCount(),
                $m->databaseDumpIncluded ? 'yes' : 'no',
                $m->encrypted ? $m->cipher : 'plain',
                (string) $m->archiveSizeBytes . ' B',
                $m->createdAtUtc,
            ];
        }
        $terminal->table(['Backup ID', 'Profile', 'Files', 'DB Dump', 'Encryption', 'Size', 'Created UTC'], $rows);

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function verifyBackup(array $args, Terminal $terminal): int
    {
        $backupId = null;
        foreach ($args as $arg) {
            if (!\str_starts_with($arg, '--')) {
                $backupId = $arg;
                break;
            }
        }

        if ($backupId === null || \trim($backupId) === '') {
            throw new InvalidArgumentException('Usage: backup:verify <backupId> [--json]');
        }

        $ok = self::manager($terminal)->verifyBackup($backupId);
        $payload = ['backupId' => $backupId, 'verified' => $ok];
        $terminal->returnValue($payload);

        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($payload, \in_array('--pretty', $args, true));
            return $ok ? 0 : 1;
        }

        if ($ok) {
            $terminal->success("Backup '{$backupId}' passed SHA-256 and archive integrity verification.");
            return 0;
        }

        $terminal->error("Backup '{$backupId}' FAILED integrity verification!");
        return 1;
    }

    /**
     * @param list<string> $args
     */
    public function restoreBackup(array $args, Terminal $terminal): int
    {
        $json = \in_array('--json', $args, true);
        $pretty = \in_array('--pretty', $args, true);
        $backupId = null;
        $withDb = false;
        $onlyPaths = [];
        $targetRoot = null;

        foreach ($args as $arg) {
            if ($arg === '--with-db') {
                $withDb = true;
            } elseif (\str_starts_with($arg, '--only=')) {
                $parts = \array_filter(\array_map(\trim(...), \explode(',', \substr($arg, 7))), static fn(string $p): bool => $p !== '');
                $onlyPaths = [...$onlyPaths, ...\array_values($parts)];
            } elseif (\str_starts_with($arg, '--target=')) {
                $targetRoot = \substr($arg, 9);
            } elseif (!\str_starts_with($arg, '--') && $backupId === null) {
                $backupId = $arg;
            }
        }

        if ($backupId === null || \trim($backupId) === '') {
            throw new InvalidArgumentException('Usage: backup:restore <backupId> [--with-db] [--only=config,.env] [--target=dir] [--json]');
        }

        $report = self::manager($terminal)->restoreBackup(
            backupId: $backupId,
            targetRoot: $targetRoot,
            restoreDatabase: $withDb,
            onlyPaths: $onlyPaths,
        );

        $data = $report->toArray();
        $terminal->returnValue($data);

        if ($json) {
            $terminal->writeJson($data, $pretty);
            return 0;
        }

        $terminal->success(\sprintf(
            "Restored %d file(s) from backup '%s'%s.",
            \count($report->restoredFiles),
            $backupId,
            $report->databaseRestored ? ' (including SQL database dump)' : '',
        ));

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function pruneBackups(array $args, Terminal $terminal): int
    {
        $keep = null;
        foreach ($args as $arg) {
            if (\str_starts_with($arg, '--keep=')) {
                $keep = \max(1, (int) \substr($arg, 7));
            }
        }

        $deleted = self::manager($terminal)->pruneBackups($keep);
        $payload = ['deleted' => $deleted, 'deletedCount' => \count($deleted)];
        $terminal->returnValue($payload);

        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($payload, \in_array('--pretty', $args, true));
            return 0;
        }

        $terminal->success(\sprintf('Pruned %d old backup archive(s).', \count($deleted)));
        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function generateKey(array $args, Terminal $terminal): int
    {
        $key = UpdaterCrypto::generateSecretKey();
        $payload = ['secretKey' => $key, 'envLine' => 'UPDATER_SECRET_KEY=' . $key];
        $terminal->returnValue($payload);
        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($payload, \in_array('--pretty', $args, true));
            return 0;
        }
        $terminal->success('Generated 256-bit UPDATER_SECRET_KEY:');
        $terminal->writeln('  UPDATER_SECRET_KEY=' . $key);
        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function generateToken(array $args, Terminal $terminal): int
    {
        $token = \bin2hex(\random_bytes(48));
        $terminal->returnValue(['token' => $token, 'envLine' => "UPDATER_PACKAGE_TOKEN={$token}"]);
        if (\in_array('--json', $args, true)) {
            $terminal->writeJson(['token' => $token, 'envLine' => "UPDATER_PACKAGE_TOKEN={$token}"], \in_array('--pretty', $args, true));

            return 0;
        }
        $terminal->success('Write this line in .env. Who knows the token and the key of the MCP server can replace the code of the application:');
        $terminal->writeln("  UPDATER_PACKAGE_TOKEN={$token}");

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function packages(array $args, Terminal $terminal): int
    {
        $history = self::manager($terminal)->packages($terminal->logger())->history(200);
        $terminal->returnValue($history);
        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($history, \in_array('--pretty', $args, true));

            return 0;
        }

        $known = Settings::of($history);
        if ($known->string('reason') !== '') {
            $terminal->warn($known->string('reason'));
        }
        $updates = \array_map(Settings::of(...), \array_filter($known->section('updates')->all(), \is_array(...)));
        if ($updates === []) {
            $terminal->info('No updates were sent as archives.');

            return 0;
        }
        $terminal->table(['Update', 'Status', 'Time', 'New', 'Changed', 'Archive', 'Sender'], \array_map(static fn(Settings $update): array => [
            $update->string('updateId'),
            $update->string('status'),
            $update->string('time'),
            $update->string('new', '0'),
            $update->string('changed', '0'),
            $update->string('archive'),
            $update->string('sender'),
        ], \array_values($updates)));

        return 0;
    }

    /**
     * @param list<string> $args
     */
    public function undoPackage(array $args, Terminal $terminal): int
    {
        $updateId = \array_find($args, static fn(string $arg): bool => !\str_starts_with($arg, '--'));
        if ($updateId === null) {
            throw new InvalidArgumentException('Usage: update:undo <pkg_...> [--force] [--json]. The command update:packages shows the updates.');
        }

        $result = self::manager($terminal)->packages($terminal->logger())->takeBack($updateId, \in_array('--force', $args, true), 'terminal');
        $terminal->returnValue($result);
        if (\in_array('--json', $args, true)) {
            $terminal->writeJson($result, \in_array('--pretty', $args, true));

            return 0;
        }
        $known = Settings::of($result);
        $terminal->success(\sprintf(
            "The update '%s' was taken back: %d file(s) restored, %d removed.",
            $updateId,
            \count($known->section('restored')->all()),
            \count($known->section('removed')->all()),
        ));

        return 0;
    }

    /**
     * @return list<string>
     */
    private static function backupIds(Terminal $terminal): array
    {
        return \array_map(static fn(BackupManifest $m): string => $m->backupId, self::manager($terminal)->listBackups());
    }

    private static function manager(Terminal $terminal): UpdateManager
    {
        return UpdateManager::fromProjectRoot($terminal->projectRoot(), $terminal->customPdo(), $terminal->customTablePrefix());
    }
}
