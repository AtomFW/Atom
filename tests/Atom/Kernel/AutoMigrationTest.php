<?php

declare(strict_types=1);

namespace Tests\Atom\Kernel;

use Atom\Atom;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\ModuleMigrationRunner;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Starts the whole application with automatic migrations on a database in a file.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AutoMigrationTest extends TestCase
{
    private const string BROKEN = 'app0002_broken';

    private string $root = '';

    private string $databaseFile = '';

    protected function setUp(): void
    {
        $project = \dirname(__DIR__, 3);
        $this->root = $project . '/runtime/temp/auto_migration_' . \bin2hex(\random_bytes(4));
        $this->databaseFile = $this->root . '/storage/private/test.sqlite';
        foreach (['config', 'migrations', 'resources/css', 'resources/js', 'storage/private', 'storage/assets', 'runtime/log', 'runtime/cache'] as $directory) {
            \mkdir($this->root . '/' . $directory, 0o750, true);
        }
        foreach (\glob($project . '/config/*.php') ?: [] as $file) {
            \copy($file, $this->root . '/config/' . \basename($file));
        }

        \file_put_contents($this->root . '/.env', \implode("\n", [
            'APP_ENV=test',
            'APP_URI=http://localhost',
            'APP_AUTO_MIGRATE=true',
            'DB_DRIVER=sqlite',
            'DB_PATH="' . \strtr($this->databaseFile, '\\', '/') . '"',
            'DB_PREFIX=',
            'CACHE_DRIVER=file',
            'SESSION_DRIVER=file',
            'LOG_GLOBAL_ERRORS=false',
            '',
        ]));
    }

    protected function tearDown(): void
    {
        \gc_collect_cycles();
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            // Windows keeps the file of an open database until the end of this process.
            $file->isDir() ? @\rmdir($file->getPathname()) : @\unlink($file->getPathname());
        }
        @\rmdir($this->root);
    }

    public function testWebsiteWorksAfterFailedMigrationAndTheNextStartTriesAgain(): void
    {
        $this->writeMigration('app0001_notes', 'CREATE TABLE notes (id INTEGER PRIMARY KEY)');
        $this->writeMigration(self::BROKEN, 'INSERT INTO notes (id) VALUES (7)', 'CREATE INDEX idx_x ON notes (missing_column)');

        $app = $this->start();

        self::assertSame('works', $this->answer($app));
        self::assertSame(200, $app->response->getStatusCode());
        self::assertTrue($app->db instanceof Database);
        self::assertFalse($app->db->pdo->inTransaction(), 'the unfinished transaction of the migration is closed');
        self::assertSame(0, $app->db->countRows('notes'), 'the finished migration stays, the failed one is undone');
        self::assertContains('app0001_notes', $app->db->pluck('migrations', 'migration'));
        self::assertNotContains(self::BROKEN, $app->db->pluck('migrations', 'migration'));

        $log = $this->log();
        self::assertStringContainsString('GLOBAL_EXCEPTION:auto-migration', $log);
        self::assertStringContainsString('missing_column', $log);
        self::assertStringContainsString('Automatic SQL migrations executed on startup', $log);

        $this->writeMigration(self::BROKEN, 'INSERT INTO notes (id) VALUES (7)');
        $app = $this->start();
        self::assertSame('works', $this->answer($app));
        self::assertTrue($app->db instanceof Database);
        self::assertSame(1, $app->db->countRows('notes'));
        self::assertContains(self::BROKEN, $app->db->pluck('migrations', 'migration'));
    }

    /**
     * The case from production: `users` without some columns and no records of the module `UserAuth`.
     */
    public function testUsersTableWithoutUnusedColumnsIsAcceptedAndOnlyWarnedAbout(): void
    {
        $db = $this->start()->db;
        self::assertTrue($db instanceof Database);
        $schema = SchemaBuilder::forDatabase($db);
        $schema->dropIndexes('users', '{{prefix}}idx_account_type', '{{prefix}}idx_country', '{{prefix}}idx_is_online', '{{prefix}}idx_name');
        $schema->dropColumns('users', 'account_type_id', 'country', 'is_online', 'first_name', 'last_name', 'password_hash');
        $db->deleteRows('module_migrations', ['module' => 'UserAuth']);

        $app = $this->start();

        self::assertSame('works', $this->answer($app));
        self::assertTrue($app->db instanceof Database);
        self::assertSame(4, $app->db->countRows('module_migrations', ['module' => 'UserAuth']));
        self::assertSame([], new ModuleMigrationRunner($app->db)->migrateUp('UserAuth'));

        $log = $this->log();
        self::assertStringNotContainsString('GLOBAL_EXCEPTION', $log);
        foreach (['account_type_id', 'country', 'is_online', 'last_name, first_name'] as $columns) {
            self::assertStringContainsString("because the table 'users' has no column: {$columns}.", $log);
        }
    }

    public function testCommandOfTheTerminalStillStopsWithTheError(): void
    {
        $this->writeMigration('app0001_wrong', 'CREATE INDEX idx_x ON nowhere (missing_column)');
        $db = $this->start()->db;
        self::assertTrue($db instanceof Database);

        $this->expectException(\PDOException::class);
        $db->getMigrations()->applyAppMigrations();
    }

    private function start(): Atom
    {
        $config = new ReflectionClass(Config::class);
        $config->getProperty('from')->setValue(null, []);
        $config->getProperty('ownFileName')->setValue(null, []);

        $app = new Atom($this->root);
        $app->router->get('/check', static fn(): string => 'works');

        return $app;
    }

    private function answer(Atom $app): string
    {
        return $app->handle(
            Request::create(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/check']),
            Response::createIsolated(),
        );
    }

    private function log(): string
    {
        return \implode('', \array_map(
            static fn(string $file): string => (string) \file_get_contents($file),
            \glob($this->root . '/runtime/log/*.log') ?: [],
        ));
    }

    /**
     * Writes an application migration that runs the statements in one transaction.
     */
    private function writeMigration(string $name, string ...$statements): void
    {
        $list = \var_export($statements, true);
        \file_put_contents($this->root . "/migrations/{$name}.schema.php", <<<PHP
            <?php

            declare(strict_types=1);

            use Atom\DataBase\Schema\{SchemaBuilder, SchemaMigration};

            return new class implements SchemaMigration {
                public function up(SchemaBuilder \$schema): void
                {
                    \$pdo = \$schema->database()->pdo;
                    \$pdo->beginTransaction();
                    foreach ({$list} as \$sql) {
                        \$pdo->exec(\$sql);
                    }
                    \$pdo->commit();
                }

                public function down(SchemaBuilder \$schema): void
                {
                }
            };
            PHP);
    }
}
