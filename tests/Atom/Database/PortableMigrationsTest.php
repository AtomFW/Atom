<?php

declare(strict_types=1);

namespace Tests\Atom\Database;

use Atom\DataBase\Database;
use Atom\DataBase\Migrations;
use Atom\DataBase\Schema\SchemaInspector;
use Atom\Modules\ModuleMigrationRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Migrations are applied, repeated and rolled back on every available database.
 */
final class PortableMigrationsTest extends TestCase
{
    use TestDatabases;

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 3) . '/runtime/temp/portable_migrations_' . \bin2hex(\random_bytes(4));
        \mkdir($this->directory, 0o750, true);
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->directory . '/*') ?: [] as $file) {
            \unlink($file);
        }
        \rmdir($this->directory);
    }

    #[DataProvider('databases')]
    public function testAllBuiltInMigrationsGoUpDownAndUpAgain(string $driver): void
    {
        $db = self::openDatabase($driver);
        $modules = new ModuleMigrationRunner($db, $db->tablePrefix);

        $core = $db->getMigrations()->applyCoreMigrations();
        self::assertCount(4, $core);
        self::assertCount(34, $modules->migrateUp());
        $structure = self::structure($db);
        self::assertSame(123, $db->countRows('allowed_values'));
        self::assertSame(0, $db->countRows('servers'), 'servers add themselves when the module AtomCluster is on');

        self::assertSame([], $db->getMigrations()->applyCoreMigrations());
        self::assertSame([], $modules->migrateUp());

        // Numbering continues after the rows added by the migrations with their own ids.
        self::assertSame(124, $db->insertRow('allowed_values', [
            'table_name' => 'x', 'column_name' => 'y', 'value_key' => 'z', 'value_label' => 'own',
        ]));

        self::assertCount(34, $modules->migrateDown(steps: 34));
        self::assertCount(4, $db->getMigrations()->rollbackMigrations(steps: 4));
        self::assertSame([], \array_values(\array_filter(
            self::ownTables($db),
            static fn(string $table): bool => !\str_ends_with($table, 'migrations'),
        )));

        self::assertCount(4, $db->getMigrations()->applyCoreMigrations());
        self::assertCount(34, $modules->migrateUp());
        self::assertSame($structure, self::structure($db));
    }

    #[DataProvider('databases')]
    public function testApplicationMigrationWrittenOnceRunsEverywhere(string $driver): void
    {
        $db = self::openDatabase($driver);
        $this->writeMigration('app0001_notes.schema.php');

        self::assertSame(['app0001_notes'], $this->apply($db));
        self::assertSame(1, $db->insertRow('notes', ['title' => 'first']));
        self::assertSame([], $this->apply($db));

        self::assertSame(['app0001_notes'], $db->getMigrations()->rollbackMigrations(steps: 1, appDir: $this->directory));
        self::assertFalse(new SchemaInspector($db)->tableExists($db->table('notes')));
    }

    public function testPortableFileIsUsedInsteadOfTheSqlFilesOfTheSameName(): void
    {
        $db = self::openDatabase('sqlite');
        $this->writeMigration('app0002_notes.schema.php');
        \file_put_contents($this->directory . '/app0002_notes.up.sql', 'CREATE TABLE {{prefix}}from_sql (id INTEGER)');
        \file_put_contents($this->directory . '/app0002_notes.down.sql', 'DROP TABLE {{prefix}}from_sql');

        self::assertSame(['app0002_notes'], $this->apply($db));
        self::assertTrue(new SchemaInspector($db)->tableExists($db->table('notes')));
        self::assertFalse(new SchemaInspector($db)->tableExists($db->table('from_sql')));
        $db->getMigrations()->rollbackMigrations(steps: 1, appDir: $this->directory);
    }

    #[DataProvider('databases')]
    public function testSqlFilesStillRun(string $driver): void
    {
        $db = self::openDatabase($driver);
        \file_put_contents($this->directory . '/app0003_words.up.sql', "CREATE TABLE {{prefix}}words (word VARCHAR(40) NOT NULL);\nINSERT INTO {{prefix}}words (word) VALUES ('a;b');");
        \file_put_contents($this->directory . '/app0003_words.down.sql', 'DROP TABLE {{prefix}}words;');

        self::assertSame(['app0003_words'], $this->apply($db));
        self::assertSame(['a;b'], $db->pluck('words', 'word'));
        self::assertSame(['app0003_words'], $db->getMigrations()->rollbackMigrations(steps: 1, appDir: $this->directory));
        self::assertFalse(new SchemaInspector($db)->tableExists($db->table('words')));
    }

    public function testFileThatDoesNotReturnAMigrationIsReported(): void
    {
        \file_put_contents($this->directory . '/app0004_wrong.schema.php', '<?php return 5;');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('app0004_wrong.schema.php');
        $this->apply(self::openDatabase('sqlite'));
    }

    /**
     * @return list<string>
     */
    private function apply(Database $db): array
    {
        return $db->getMigrations()->applyMigrations(includeCore: false, includeApp: true, appDir: $this->directory);
    }

    private function writeMigration(string $file): void
    {
        \file_put_contents($this->directory . '/' . $file, <<<'PHP'
            <?php

            declare(strict_types=1);

            use Atom\DataBase\Schema\{SchemaBuilder, SchemaMigration, TableDefinition};

            return new class implements SchemaMigration {
                public function up(SchemaBuilder $schema): void
                {
                    $schema->createTable('notes', static function (TableDefinition $table): void {
                        $table->id();
                        $table->string('title')->unique();
                        $table->dateTime('created_at')->useCurrent();
                    });
                }

                public function down(SchemaBuilder $schema): void
                {
                    $schema->dropTable('notes');
                }
            };
            PHP);
    }

    /**
     * @return array<string, array{list<string>, list<string>}>
     */
    private static function structure(Database $db): array
    {
        $inspector = new SchemaInspector($db);
        $structure = [];
        foreach (self::ownTables($db) as $table) {
            $indexes = $inspector->indexNames($table);
            \sort($indexes);
            $structure[$table] = [$inspector->columnNames($table), $indexes];
        }
        \ksort($structure);

        return $structure;
    }
}
