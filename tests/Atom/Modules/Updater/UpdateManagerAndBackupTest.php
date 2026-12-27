<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Updater;

use Atom\Atom;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\DataBase\Migrations;
use Atom\DateTime\DateTime;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Updater\BackupManager;
use Atom\Modules\Updater\BackupProfile;
use Atom\Modules\Updater\UpdateCheckpoint;
use Atom\Modules\Updater\UpdateManager;
use Atom\Modules\Updater\Updater;
use Atom\Modules\Updater\UpdaterCrypto;
use Atom\Modules\Updater\UpdaterException;
use Atom\Terminal\Terminal;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;

final class UpdateManagerAndBackupTest extends TestCase
{
    private string $sandboxRoot;
    private PDO $pdo;
    private ?Atom $previousApp = null;
    private string $previousRootDir = '';

    protected function setUp(): void
    {
        $this->sandboxRoot = \dirname(__DIR__, 4) . '/runtime/temp/updater_test_' . \uniqid('', true);
        \mkdir($this->sandboxRoot . '/config', 0777, true);
        \mkdir($this->sandboxRoot . '/migrations', 0777, true);
        \mkdir($this->sandboxRoot . '/core_migrations', 0777, true);
        \mkdir($this->sandboxRoot . '/modules/SampleMod/migration', 0777, true);
        \mkdir($this->sandboxRoot . '/app', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/backups/checkpoints', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/temp/updater', 0777, true);
        \mkdir($this->sandboxRoot . '/runtime/cache/config', 0777, true);

        \file_put_contents($this->sandboxRoot . '/.env', "APP_ENV=test\nAPP_DEBUG=true\n");
        \file_put_contents($this->sandboxRoot . '/composer.json', '{"name":"timonix/sandbox-app"}');
        \file_put_contents($this->sandboxRoot . '/config/app.php', "<?php\nreturn ['name' => 'AtomV1'];\n");
        \file_put_contents($this->sandboxRoot . '/app/Service.php', "<?php\n// V1 service\n");
        \file_put_contents($this->sandboxRoot . '/runtime/cache/config/cached.php', "<?php\nreturn [];\n");

        if (isset(Atom::$app)) {
            $this->previousApp = Atom::$app;
        }
        $this->previousRootDir = Atom::$ROOT_DIR;

        /** @var Atom $normalApp */
        $normalApp = (new ReflectionClass(Atom::class))->newInstanceWithoutConstructor();
        Atom::$app = $normalApp;

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $dt = new DateTime();
        $dt::setMacro();
    }

    protected function tearDown(): void
    {
        if ($this->previousApp instanceof Atom) {
            Atom::$app = $this->previousApp;
        }
        Atom::$ROOT_DIR = $this->previousRootDir;

        $ref = new ReflectionClass(Config::class);
        $fromProp = $ref->getProperty('from');
        $fromProp->setValue(null, []);

        if (\is_dir($this->sandboxRoot)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->sandboxRoot, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->sandboxRoot);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function buildUpdaterConfig(array $overrides = []): array
    {
        $base = [
            'on' => true,
            'default' => 'local',
            'choices' => [
                'local' => [
                    'driver' => 'local',
                    'backupPath' => $this->sandboxRoot . '/runtime/backups',
                    'checkpointPath' => $this->sandboxRoot . '/runtime/backups/checkpoints',
                    'tempPath' => $this->sandboxRoot . '/runtime/temp/updater',
                    'encryptArchives' => false,
                ],
            ],
            'backup' => [
                'on' => true,
                'format' => 'zip',
                'defaultProfile' => 'essential',
                'includeDatabaseDump' => false,
                'retentionCount' => 5,
                'encryption' => [
                    'on' => false,
                    'secretKey' => '',
                    'keyId' => 'atom-upd-k1',
                ],
            ],
            'migrations' => [
                'includeCore' => true,
                'includeModules' => true,
                'includeApp' => true,
                'onlyEnabledModules' => false,
                'autoBackupBeforeUpgrade' => true,
                'autoRollbackOnFailure' => true,
                'clearCacheAfterUpdate' => true,
                'mirrorCheckpointsInDatabase' => true,
            ],
            'endpoint' => [
                'on' => false,
                'path' => '/_atom/updater',
                'secretKey' => '',
                'keyId' => 'atom-upd-k1',
                'replayWindowSeconds' => 60,
                'allowedIps' => '',
            ],
        ];

        /** @var array<string, mixed> $merged */
        $merged = \array_replace_recursive($base, $overrides);
        return $merged;
    }

    public function testPasswordsAreNotAddedToAPlainBackup(): void
    {
        \file_put_contents($this->sandboxRoot . '/.env', "DB_PASSWORD=very-secret-password\n");
        \file_put_contents($this->sandboxRoot . '/.env.local', "DB_PASSWORD=very-secret-password\n");
        \file_put_contents($this->sandboxRoot . '/.env.example', "DB_PASSWORD=\n");
        $manager = new BackupManager($this->sandboxRoot, $this->buildUpdaterConfig(), null);

        $plain = $manager->createBackup(profile: 'custom', extraPaths: ['config', '.env', '.env.local', '.env.example'], encrypt: false);
        self::assertSame(['.env', '.env.local'], $plain->skippedSecrets);
        self::assertArrayNotHasKey('.env', $plain->files);
        self::assertArrayHasKey('.env.example', $plain->files);
        self::assertArrayHasKey('config/app.php', $plain->files);
        self::assertSame($plain->skippedSecrets, $manager->listBackups()[0]->skippedSecrets);

        \file_put_contents($this->sandboxRoot . '/.env', "DB_PASSWORD=changed-later\n");
        $manager->restoreBackup($plain->backupId);
        self::assertSame("DB_PASSWORD=changed-later\n", \file_get_contents($this->sandboxRoot . '/.env'));
    }

    public function testEncryptedZipAndTarBackupCreationVerificationSqlDumpRestoreAndPruning(): void
    {
        $secretKey = UpdaterCrypto::generateSecretKey();
        $this->pdo->exec('CREATE TABLE settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
        $this->pdo->exec("INSERT INTO settings (k, v) VALUES ('theme', 'dark'), ('version', '3.0.0')");

        foreach (['zip', 'tar'] as $format) {
            $cfg = $this->buildUpdaterConfig([
                'backup' => [
                    'format' => $format,
                    'encryption' => [
                        'on' => true,
                        'secretKey' => $secretKey,
                        'keyId' => 'k-backup-1',
                    ],
                ],
            ]);

            $manager = new BackupManager($this->sandboxRoot, $cfg, $this->pdo);
            $manifest = $manager->createBackup(
                profile: BackupProfile::Full,
                includeDatabaseDump: true,
                encrypt: true,
                label: 'fmt-' . $format,
            );

            self::assertTrue($manifest->encrypted);
            self::assertTrue($manifest->databaseDumpIncluded);
            self::assertContains('settings', $manifest->databaseTables);
            self::assertArrayHasKey('config/app.php', $manifest->files);
            self::assertArrayHasKey('.env', $manifest->files);
            self::assertArrayHasKey('app/Service.php', $manifest->files);
            // Must never include runtime/ inside backup
            foreach (\array_keys($manifest->files) as $relFile) {
                self::assertStringStartsNotWith('runtime/', $relFile);
            }

            self::assertTrue($manager->verifyBackup($manifest->backupId));

            // Mutate file and database row, then restore from encrypted archive
            \file_put_contents($this->sandboxRoot . '/config/app.php', "<?php\nreturn ['name' => 'Corrupted'];\n");
            $this->pdo->exec("UPDATE settings SET v = 'broken' WHERE k = 'theme'");

            $restored = $manager->restoreBackup(
                backupId: $manifest->backupId,
                restoreDatabase: true,
            );

            self::assertTrue($restored['databaseRestored']);
            self::assertContains('config/app.php', $restored['restoredFiles']);
            self::assertStringContainsString('AtomV1', (string) \file_get_contents($this->sandboxRoot . '/config/app.php'));

            $themeVal = (string) $this->pdo->query("SELECT v FROM settings WHERE k = 'theme'")->fetchColumn();
            self::assertSame('dark', $themeVal);

            // Tamper with encrypted archive and confirm verifyBackup() detects corruption
            \file_put_contents($manifest->archivePath, 'tampered-tail', \FILE_APPEND);
            self::assertFalse($manager->verifyBackup($manifest->backupId));
            $manager->deleteBackup($manifest->backupId);
        }

        // Pruning test
        $plainManager = new BackupManager($this->sandboxRoot, $this->buildUpdaterConfig(), $this->pdo);
        $b1 = $plainManager->createBackup(label: 'one');
        $b2 = $plainManager->createBackup(label: 'two');
        $b3 = $plainManager->createBackup(label: 'three');
        self::assertCount(3, $plainManager->listBackups());

        $pruned = $plainManager->pruneBackups(keepLatest: 2);
        self::assertCount(1, $pruned);
        self::assertCount(2, $plainManager->listBackups());
        self::assertNotNull($b1->backupId);
        self::assertNotNull($b2->backupId);
        self::assertNotNull($b3->backupId);
    }

    public function testBackupRejectsPathTraversalAttempts(): void
    {
        $manager = new BackupManager($this->sandboxRoot, $this->buildUpdaterConfig());

        $this->expectException(InvalidArgumentException::class);
        $manager->createBackup(profile: BackupProfile::Custom, extraPaths: ['../outside.txt']);
    }

    public function testCheckpointedUpgradeAndSurgicalDowngradeRollsBackOnlyUpdateMigrationsAndRestoresFiles(): void
    {
        // 1. Seed pre-existing baseline migrations (v3.0.0)
        \file_put_contents(
            $this->sandboxRoot . '/core_migrations/at0001_baseline.up.sql',
            'CREATE TABLE base_nodes (id INTEGER PRIMARY KEY, label TEXT NOT NULL);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/core_migrations/at0001_baseline.down.sql',
            'DROP TABLE base_nodes;'
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0001_baseline.up.sql',
            'CREATE TABLE base_users (id INTEGER PRIMARY KEY, email TEXT NOT NULL);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0001_baseline.down.sql',
            'DROP TABLE base_users;'
        );

        $dt = new DateTime();
        $db = Database::fromExistingPdo($this->pdo);
        $db->pdo = $this->pdo;
        $baseMigrations = new Migrations($db, $dt);
        $baseApplied = $baseMigrations->applyMigrations(
            includeCore: true,
            includeApp: true,
            coreDir: $this->sandboxRoot . '/core_migrations',
            appDir: $this->sandboxRoot . '/migrations',
        );
        self::assertSame(['at0001_baseline', 'app0001_baseline'], $baseApplied);

        // 2. External updater prepares update v2.2.0: adds 1 Core, 1 Module, and 1 App migration
        \file_put_contents(
            $this->sandboxRoot . '/core_migrations/at0002_release_220.up.sql',
            'CREATE TABLE core_audit_220 (id INTEGER PRIMARY KEY, event TEXT NOT NULL);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/core_migrations/at0002_release_220.down.sql',
            'DROP TABLE core_audit_220;'
        );
        \file_put_contents(
            $this->sandboxRoot . '/modules/SampleMod/migration/sm0001_create_tokens.up.sql',
            'CREATE TABLE sm_tokens (id INTEGER PRIMARY KEY, token TEXT NOT NULL);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/modules/SampleMod/migration/sm0001_create_tokens.down.sql',
            'DROP TABLE sm_tokens;'
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0002_release_220.up.sql',
            'CREATE TABLE app_orders_220 (id INTEGER PRIMARY KEY, amount INTEGER NOT NULL);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0002_release_220.down.sql',
            'DROP TABLE app_orders_220;'
        );

        $updater = new UpdateManager(
            projectRoot: $this->sandboxRoot,
            config: $this->buildUpdaterConfig(),
            pdo: $this->pdo,
        );

        $statusBefore = $updater->status(
            coreDir: $this->sandboxRoot . '/core_migrations',
            appDir: $this->sandboxRoot . '/migrations',
            modulesDir: $this->sandboxRoot . '/modules',
        );
        self::assertSame(3, $statusBefore['pendingMigrations']['total']);

        // 3. Run checkpointed upgrade (pre-update backup captures AtomV1 config)
        $upReport = $updater->upgrade(
            targetVersion: '2.2.0',
            updateId: 'upd_release_2_2_0',
            createBackup: true,
            coreDir: $this->sandboxRoot . '/core_migrations',
            appDir: $this->sandboxRoot . '/migrations',
            modulesDir: $this->sandboxRoot . '/modules',
        );

        self::assertTrue($upReport->success);
        self::assertSame('upd_release_2_2_0', $upReport->updateId);
        self::assertSame(['at0002_release_220'], $upReport->appliedCoreMigrations);
        self::assertSame(['SampleMod:sm0001_create_tokens'], $upReport->appliedModuleMigrations);
        self::assertSame(['app0002_release_220'], $upReport->appliedAppMigrations);
        self::assertNotNull($upReport->backup);
        self::assertSame(1, $upReport->clearedCacheFiles);

        // Simulate post-update config modification that we want reverted on downgrade
        \file_put_contents($this->sandboxRoot . '/config/app.php', "<?php\nreturn ['name' => 'AtomV2_2_0'];\n");

        // 4. Downgrade THIS specific update + restore backed-up files
        $downReport = $updater->downgrade(
            updateId: 'upd_release_2_2_0',
            restoreFilesFromBackup: true,
            coreDir: $this->sandboxRoot . '/core_migrations',
            appDir: $this->sandboxRoot . '/migrations',
            modulesDir: $this->sandboxRoot . '/modules',
        );

        self::assertTrue($downReport->success);
        self::assertSame(['app0002_release_220', 'at0002_release_220'], $downReport->rolledBackCoreAndAppMigrations);
        self::assertSame(['SampleMod:sm0001_create_tokens'], $downReport->rolledBackModuleMigrations);
        self::assertContains('config/app.php', $downReport->restoredFiles);
        self::assertStringContainsString('AtomV1', (string) \file_get_contents($this->sandboxRoot . '/config/app.php'));

        // Baseline v3.0.0 tables MUST still exist, while v2.2.0 tables MUST be gone!
        $existingTables = $this->pdo
            ->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            ->fetchAll(PDO::FETCH_COLUMN);

        self::assertContains('base_nodes', $existingTables);
        self::assertContains('base_users', $existingTables);
        self::assertNotContains('core_audit_220', $existingTables);
        self::assertNotContains('sm_tokens', $existingTables);
        self::assertNotContains('app_orders_220', $existingTables);

        $cp = $updater->getCheckpoint('upd_release_2_2_0');
        self::assertSame(UpdateCheckpoint::STATUS_DOWNGRADED, $cp->status);
    }

    public function testAutomaticRollbackWhenMigrationFailsMidUpgrade(): void
    {
        \file_put_contents(
            $this->sandboxRoot . '/core_migrations/at0001_ok.up.sql',
            'CREATE TABLE partial_core (id INTEGER PRIMARY KEY);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/core_migrations/at0001_ok.down.sql',
            'DROP TABLE partial_core;'
        );
        \file_put_contents(
            $this->sandboxRoot . '/modules/SampleMod/migration/sm0001_ok.up.sql',
            'CREATE TABLE partial_mod (id INTEGER PRIMARY KEY);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/modules/SampleMod/migration/sm0001_ok.down.sql',
            'DROP TABLE partial_mod;'
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0001_broken.up.sql',
            'INVALID SQL SYNTAX THAT MUST FAIL;'
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0001_broken.down.sql',
            'SELECT 1;'
        );

        $updater = new UpdateManager(
            projectRoot: $this->sandboxRoot,
            config: $this->buildUpdaterConfig(),
            pdo: $this->pdo,
        );

        try {
            $updater->upgrade(
                targetVersion: '2.9.0',
                updateId: 'upd_broken_290',
                createBackup: false,
                coreDir: $this->sandboxRoot . '/core_migrations',
                appDir: $this->sandboxRoot . '/migrations',
                modulesDir: $this->sandboxRoot . '/modules',
            );
            self::fail('Expected UpdaterException to be thrown on broken SQL migration.');
        } catch (UpdaterException $ex) {
            $report = $ex->report;
            self::assertFalse($report->success);
            self::assertSame(['at0001_ok'], $report->rolledBackCoreAndAppMigrations);
            self::assertSame(['SampleMod:sm0001_ok'], $report->rolledBackModuleMigrations);
        }

        $tables = $this->pdo
            ->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            ->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotContains('partial_core', $tables);
        self::assertNotContains('partial_mod', $tables);

        $failedCp = $updater->getCheckpoint('upd_broken_290');
        self::assertSame(UpdateCheckpoint::STATUS_FAILED, $failedCp->status);
    }

    public function testTerminalUpdateAndBackupJsonCommandsForExternalProcessIntegration(): void
    {
        \file_put_contents(
            $this->sandboxRoot . '/config/updater.php',
            "<?php\nreturn " . \var_export($this->buildUpdaterConfig(), true) . ";\n"
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0001_cli_feature.up.sql',
            'CREATE TABLE cli_feature (id INTEGER PRIMARY KEY, name TEXT);'
        );
        \file_put_contents(
            $this->sandboxRoot . '/migrations/app0001_cli_feature.down.sql',
            'DROP TABLE cli_feature;'
        );

        $terminal = new Updater()->registerCommands(new Terminal(projectRoot: $this->sandboxRoot, colorsEnabled: false)->withPdo($this->pdo));

        // 1. Key generation JSON
        self::assertSame(0, $terminal->run(['atom.php', 'updater:key-generate', '--json']));
        $keyJson = \trim($terminal->getOutputBuffer());
        self::assertTrue(\json_validate($keyJson));
        $terminal->clearOutputBuffer();

        // 2. Backup create + verify via CLI JSON
        self::assertSame(0, $terminal->run(['atom.php', 'backup:create', '--profile=essential', '--json']));
        /** @var array<string, mixed> $bkpPayload */
        $bkpPayload = \json_decode(\trim($terminal->getOutputBuffer()), true);
        $backupId = (string) $bkpPayload['backupId'];
        self::assertNotEmpty($backupId);
        $terminal->clearOutputBuffer();

        self::assertSame(0, $terminal->run(['atom.php', 'backup:verify', $backupId, '--json']));
        /** @var array<string, mixed> $verPayload */
        $verPayload = \json_decode(\trim($terminal->getOutputBuffer()), true);
        self::assertTrue($verPayload['verified']);
        $terminal->clearOutputBuffer();

        // 3. Upgrade via CLI JSON (--app-only so sandbox doesn't run real Atom core migrations)
        self::assertSame(0, $terminal->run(['atom.php', 'update:run', '--to=2.3.0', '--id=upd_cli_1', '--no-backup', '--app-only', '--json']));
        /** @var array<string, mixed> $upPayload */
        $upPayload = \json_decode(\trim($terminal->getOutputBuffer()), true);
        self::assertTrue($upPayload['success']);
        self::assertSame(['app0001_cli_feature'], $upPayload['appliedMigrations']['app']);
        $terminal->clearOutputBuffer();

        // 4. Downgrade via CLI JSON
        self::assertSame(0, $terminal->run(['atom.php', 'update:downgrade', '--id=upd_cli_1', '--json']));
        /** @var array<string, mixed> $downPayload */
        $downPayload = \json_decode(\trim($terminal->getOutputBuffer()), true);
        self::assertTrue($downPayload['success']);
        self::assertSame(['app0001_cli_feature'], $downPayload['rolledBackMigrations']['coreAndApp']);
    }

    public function testSignedHmacHttpUpdaterEndpointEnforcesSecurityAndExecutesActions(): void
    {
        $secret = UpdaterCrypto::generateSecretKey();
        $updater = new UpdateManager(
            projectRoot: $this->sandboxRoot,
            config: $this->buildUpdaterConfig([
                'endpoint' => [
                    'on' => true,
                    'path' => '/_atom/updater',
                    'secretKey' => $secret,
                    'keyId' => 'upd-http-k1',
                    'replayWindowSeconds' => 60,
                    'allowedIps' => '127.0.0.1,10.10.0.0/16',
                ],
            ]),
            pdo: $this->pdo,
        );

        $rawBody = (string) \json_encode(['action' => 'status']);
        $headers = UpdaterCrypto::createSignedHeaders(
            method: 'POST',
            path: '/_atom/updater',
            rawBody: $rawBody,
            secretKey: $secret,
            keyId: 'upd-http-k1',
        );

        $validRequest = Request::fromRequest(
            method: 'POST',
            uri: '/_atom/updater',
            headers: ['Content-Type' => 'application/json', ...$headers],
            serverParams: ['REMOTE_ADDR' => '10.10.4.25'],
            rawBody: $rawBody,
        );
        $response = Response::createIsolated();

        $statusResult = $updater->handleHttpRequest($validRequest, $response);
        self::assertTrue($statusResult['updaterEnabled']);
        self::assertTrue($statusResult['endpointEnabled']);

        // Replay attack using the exact same nonce must be rejected
        $this->expectException(ForbiddenException::class);
        $updater->handleHttpRequest($validRequest, Response::createIsolated());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('wrongUpdaterParameters')]
    public function testSignedRequestWithAWrongParameterDoesNotWidenTheAction(array $payload, string $name): void
    {
        $secret = UpdaterCrypto::generateSecretKey();
        $updater = new UpdateManager(
            projectRoot: $this->sandboxRoot,
            config: $this->buildUpdaterConfig([
                'endpoint' => ['on' => true, 'path' => '/_atom/updater', 'secretKey' => $secret, 'keyId' => 'k1', 'allowedIps' => ['10.10.4.25']],
            ]),
            pdo: $this->pdo,
        );
        $rawBody = \json_encode($payload, \JSON_THROW_ON_ERROR);
        $request = Request::fromRequest(
            method: 'POST',
            uri: '/_atom/updater',
            headers: ['Content-Type' => 'application/json', ...UpdaterCrypto::createSignedHeaders('POST', '/_atom/updater', $rawBody, $secret, 'k1')],
            serverParams: ['REMOTE_ADDR' => '10.10.4.25'],
            rawBody: $rawBody,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'{$name}'");

        $updater->handleHttpRequest($request, Response::createIsolated());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongUpdaterParameters(): iterable
    {
        yield 'module as a list would update all modules' => [['action' => 'upgrade', 'module' => ['Mail']], 'module'];
        yield 'one path as a text would restore all files' => [['action' => 'backup:restore', 'backupId' => 'b1', 'onlyPaths' => 'config/app.php'], 'onlyPaths'];
        yield 'number of backups as a list' => [['action' => 'backup:prune', 'keep' => [5]], 'keep'];
    }

    public function testDamagedDescriptionOfABackupIsReported(): void
    {
        $manager = new BackupManager($this->sandboxRoot, $this->buildUpdaterConfig());
        $id = $manager->createBackup()->backupId;
        \file_put_contents($manager->getBackupDirectory() . "/{$id}.manifest.json", '"text"');

        self::assertSame([], $manager->listBackups());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unreadable or corrupted');
        $manager->getBackup($id);
    }

    public function testDescriptionWithAWrongListIsReported(): void
    {
        $manager = new BackupManager($this->sandboxRoot, $this->buildUpdaterConfig());
        $id = $manager->createBackup()->backupId;
        \file_put_contents($manager->getBackupDirectory() . "/{$id}.manifest.json", '{"databaseTables":[["users"]]}');

        self::assertSame([], $manager->listBackups());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unreadable or corrupted');
        $manager->getBackup($id);
    }

    public function testCheckpointWithAWrongListIsLeftOutOfTheList(): void
    {
        $directory = $this->sandboxRoot . '/runtime/backups/checkpoints';
        \file_put_contents($directory . '/good.json', '{"updateId":"good","appliedAppMigrations":["app0001"]}');
        \file_put_contents($directory . '/wrong.json', '{"updateId":"wrong","appliedAppMigrations":[["app0001"]]}');
        $updater = new UpdateManager($this->sandboxRoot, $this->buildUpdaterConfig(), null);

        self::assertSame(['good'], \array_map(static fn(UpdateCheckpoint $cp): string => $cp->updateId, $updater->listCheckpoints()));
        $this->expectException(InvalidArgumentException::class);
        $updater->getCheckpoint('wrong');
    }
}
