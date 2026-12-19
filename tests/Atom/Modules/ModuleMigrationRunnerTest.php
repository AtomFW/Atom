<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Modules\ModuleMigrationRunner;
use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ModuleMigrationRunnerTest extends TestCase
{
    private string $tempModulesDir;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->tempModulesDir = \dirname(__DIR__, 3) . '/runtime/temp/mod_migrations_' . \uniqid();
        \mkdir($this->tempModulesDir . '/Blog/migration', 0777, true);

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        \file_put_contents(
            $this->tempModulesDir . '/Blog/migration/bl0001_create_posts.up.sql',
            'CREATE TABLE {{prefix}}blog_posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL);'
        );
        \file_put_contents(
            $this->tempModulesDir . '/Blog/migration/bl0001_create_posts.down.sql',
            'DROP TABLE {{prefix}}blog_posts;'
        );

        $combined = <<<'SQL'
-- @up
INSERT INTO {{prefix}}blog_posts (id, title) VALUES (1, 'Hello Module');
-- @down
DELETE FROM {{prefix}}blog_posts WHERE id = 1;
SQL;
        \file_put_contents(
            $this->tempModulesDir . '/Blog/migration/bl0002_seed_post.sql',
            $combined
        );
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->tempModulesDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempModulesDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->tempModulesDir);
        }
    }

    public function testMigrateUpStatusAndMigrateDownSql(): void
    {
        $runner = new ModuleMigrationRunner($this->pdo, 'atom_', $this->tempModulesDir);

        $applied = $runner->migrateUp('Blog');
        self::assertSame(['Blog:bl0001_create_posts', 'Blog:bl0002_seed_post'], $applied);

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM atom_blog_posts WHERE title = 'Hello Module'")->fetchColumn();
        self::assertSame(1, $count);

        $statusAfterUp = $runner->status('Blog');
        self::assertCount(2, $statusAfterUp);
        self::assertTrue($statusAfterUp[0]['applied']);
        self::assertTrue($statusAfterUp[1]['applied']);

        $rolledBackOne = $runner->migrateDown('Blog', steps: 1);
        self::assertSame(['Blog:bl0002_seed_post'], $rolledBackOne);

        $remainingRows = (int) $this->pdo->query('SELECT COUNT(*) FROM atom_blog_posts')->fetchColumn();
        self::assertSame(0, $remainingRows);

        $rolledBackTwo = $runner->migrateDown('Blog', steps: 1);
        self::assertSame(['Blog:bl0001_create_posts'], $rolledBackTwo);

        $tableExists = (int) $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='atom_blog_posts'")->fetchColumn();
        self::assertSame(0, $tableExists);
    }

    public function testAllOfficialAtomModuleMigrationsApplyAndDowngradeCleanly(): void
    {
        $realModulesDir = \dirname(__DIR__, 3) . '/Atom/Modules';
        $runner = new ModuleMigrationRunner($this->pdo, 'at_', $realModulesDir);

        $applied = $runner->migrateUp();
        self::assertCount(15, $applied);
        self::assertContains('AccessGuard:ag0001_create_access_guard_rules', $applied);
        self::assertContains('UserAuth:ua0001_create_users', $applied);
        self::assertContains('UserAuth:ua0003_insert_users', $applied);

        $this->pdo->exec("INSERT INTO at_access_guard_rules (rule_type, rule_value, action, reason, is_active, created_at) VALUES ('ip', '192.0.2.1', 'block', 'test', 1, '2026-12-07 00:00:00')");
        $insertedId = (int) $this->pdo->lastInsertId();
        self::assertGreaterThan(0, $insertedId);

        $rolledBack = $runner->migrateDown(null, steps: \count($applied));
        self::assertCount(15, $rolledBack);
    }

    public function testUserAuthModuleMigrationsRunCollisionFreeOnPrePopulatedUsersTable(): void
    {
        $realModulesDir = \dirname(__DIR__, 3) . '/Atom/Modules';
        $runner = new ModuleMigrationRunner($this->pdo, 'storage_', $realModulesDir, 'https://storage.timonix.pl');

        // Pre-apply ua0001 and ua0002 to simulate an existing production users table + keys,
        // then clear module_migrations and insert a legacy record + custom user id = 1
        $runner->migrateUp('UserAuth', steps: 2);
        $this->pdo->exec("
            INSERT INTO \"storage_users\" (
                \"id\", \"user_uuid\", \"is_online\", \"username\", \"email\", \"country\", \"language\",
                \"gender\", \"account_type_id\", \"role_id\", \"status_id\", \"avatar_uri\",
                \"phone_verified\", \"two_factor_enabled\", \"registration_ip_id\", \"last_login_ip_id\",
                \"password_hash\", \"created_at\", \"updated_at\", \"last_active_at\", \"last_login_at\"
            ) VALUES (
                1, X'11223344556677889900aabbccddeeff', 1, 'Atom', 'atom@localhost', 'PL', 'pl',
                1, 45, 48, 70, 'https://storage.timonix.pl/custom-avatar.webp',
                1, 1, 0, 0, 'prod_hash', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:00:00'
            )
        ");

        $this->pdo->exec('DELETE FROM "storage_module_migrations"');
        $this->pdo->exec("
            INSERT INTO \"storage_module_migrations\" (\"module\", \"migration\", \"migration_hash\", \"applied_at\")
            VALUES ('UserAuth', '0001_create_users', 'legacy_hash', '2026-01-01 00:00:00')
        ");

        // Re-running all UserAuth migrations against the populated table must succeed with zero key/row collisions
        $applied = $runner->migrateUp('UserAuth');
        self::assertSame([
            'UserAuth:ua0001_create_users',
            'UserAuth:ua0002_keys_users',
            'UserAuth:ua0003_insert_users',
            'UserAuth:ua0004_create_password_resets_token',
        ], $applied);

        // Existing user id = 1 must retain its production avatar_uri and password_hash
        $avatarUri = (string) $this->pdo->query('SELECT "avatar_uri" FROM "storage_users" WHERE "id" = 1')->fetchColumn();
        self::assertSame('https://storage.timonix.pl/custom-avatar.webp', $avatarUri);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM "storage_users"')->fetchColumn());
        self::assertNotContains('UserAuth:0001_create_users', $runner->listAppliedMigrations('UserAuth'));
    }
}
