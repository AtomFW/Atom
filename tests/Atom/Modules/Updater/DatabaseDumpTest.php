<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Updater;

use Atom\DataBase\Database;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaInspector;
use Atom\DataBase\Schema\TableDefinition;
use Atom\Modules\Updater\DatabaseDump;
use Atom\Types\Point;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Database\TestDatabases;

/**
 * A database written to a file and read back is the same as before.
 */
final class DatabaseDumpTest extends TestCase
{
    use TestDatabases;

    private const string DIFFICULT_TEXT = "a;\nb'c\\'d\\;\n-- x;\r\n/* \"q\" */ `z` ;\n# zażółć 🎄 \\";

    private string $file = '';

    protected function setUp(): void
    {
        $this->file = \dirname(__DIR__, 4) . '/runtime/temp/dump_' . \bin2hex(\random_bytes(4)) . '.sql';
    }

    protected function tearDown(): void
    {
        if (\is_file($this->file)) {
            \unlink($this->file);
        }
    }

    #[DataProvider('databases')]
    public function testRowsAndTablesComeBackUnchanged(string $driver): void
    {
        $db = $this->databaseWithRows($driver);
        $before = self::snapshot($db);

        $tables = new DatabaseDump($db, rowsPerInsert: 2)->write($this->file);
        self::assertContains($db->table('notes'), $tables);

        $db->deleteRows('notes', ['id' => [1, 2]]);
        $db->updateRows('notes', ['title' => 'changed'], ['id' => 3]);
        self::assertNotSame($before, self::snapshot($db));

        new DatabaseDump($db)->restore($this->file);
        self::assertSame($before, self::snapshot($db));
        self::assertSame(6, $db->insertRow('notes', ['title' => 'next']), 'Numbering continues after the restored rows');
    }

    #[DataProvider('databasesWithDefinitions')]
    public function testLostTableIsBuiltAgainWithItsIndexesAndTriggers(string $driver): void
    {
        $db = $this->databaseWithRows($driver);
        $table = $db->table('notes');
        $db->rawExecute(<<<SQL
            CREATE TRIGGER {$table}_copy AFTER INSERT ON {$table} FOR EACH ROW
            BEGIN
                UPDATE {$table}_log SET last_title = 'it''s; new' WHERE id = 1;
                DELETE FROM {$table}_log WHERE id = 99;
            END
            SQL);
        $before = self::snapshot($db);

        new DatabaseDump($db)->write($this->file);
        $db->rawExecute("DROP TABLE {$table}");
        new DatabaseDump($db)->restore($this->file);

        self::assertSame($before, self::snapshot($db));
        self::assertTrue(SchemaBuilder::forDatabase($db)->hasIndex('notes', '{{prefix}}ix_title'));

        $db->insertRow('notes', ['title' => 'starts the trigger']);
        self::assertSame("it's; new", $db->fetchValue('notes_log', 'last_title', ['id' => 1]));
    }

    public function testFileMadeByAnOlderVersionIsRead(): void
    {
        $db = self::openDatabase('sqlite');
        \file_put_contents($this->file, <<<'SQL'
            -- Atom Updater Streaming SQL Backup
            -- Driver: sqlite | Created UTC: 2026-01-01 00:00:00

            DROP TABLE IF EXISTS "old_words";
            CREATE TABLE "old_words" (
                id INTEGER PRIMARY KEY,
                word TEXT -- a comment; with a semicolon
            );
            INSERT INTO "old_words" ("id", "word") VALUES ('1', 'a;
            b''c');
            INSERT INTO "old_words" ("id", "word") VALUES ('2', NULL);
            SQL);

        try {
            new DatabaseDump($db)->restore($this->file);
            self::assertSame(
                [['id' => 1, 'word' => "a;\nb'c"], ['id' => 2, 'word' => null]],
                $db->rawQuery('SELECT id, word FROM old_words ORDER BY id'),
            );
        } finally {
            $db->rawExecute('DROP TABLE IF EXISTS old_words');
        }
    }

    public function testMissingFileIsReported(): void
    {
        $this->expectException(\RuntimeException::class);

        \set_error_handler(static fn(): bool => true);
        try {
            new DatabaseDump(self::openDatabase('sqlite'))->restore($this->file);
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function databasesWithDefinitions(): array
    {
        return ['SQLite' => ['sqlite'], 'MySQL' => ['mysql']];
    }

    private function databaseWithRows(string $driver): Database
    {
        $db = self::openDatabase($driver);
        self::dropOwnTables($db);
        if (new SchemaInspector($db)->tableNames() !== []) {
            // Reading a dump replaces the whole database, so other people's tables must not be there.
            self::markTestSkipped('This test needs a database without other tables.');
        }

        $schema = SchemaBuilder::forDatabase($db);
        $schema->createTable('notes', static function (TableDefinition $table): void {
            $table->id();
            $table->string('title');
            $table->flag('is_open')->storedNullStateOf('closed_at');
            $table->binary('title_hash', 32)->storedSha256Of('title');
            $table->varBinary('token', 40)->nullable();
            $table->double('rate')->nullable();
            $table->point('place')->nullable();
            $table->json('data')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->index(['title'], '{{prefix}}ix_title');
        });
        $schema->createTable('notes_log', static function (TableDefinition $table): void {
            $table->id();
            $table->string('last_title')->nullable();
        });

        $db->insertRow('notes_log', ['last_title' => null]);
        $db->insertRow('notes', ['title' => self::DIFFICULT_TEXT, 'data' => ['a' => "v;\n'"], 'rate' => 0.1 + 0.2]);
        $db->insertRow('notes', ['title' => '', 'token' => "\x00\xff'\\;\n" . \random_bytes(20)], ['token' => 'binary']);
        $db->insertRow('notes', ['title' => '0x41', 'closed_at' => '2030-01-02 03:04:05.678', 'rate' => 1e-300]);
        $db->insertRow('notes', ['title' => 'NULL', 'place' => new Point(-52.2296756, 21.0122287)]);
        $db->insertRow('notes', ['title' => '007', 'token' => ''], ['token' => 'binary']);

        return $db;
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(Database $db): array
    {
        $inspector = new SchemaInspector($db);
        $snapshot = [];
        foreach (self::ownTables($db) as $table) {
            $rows = $db->rawQuery("SELECT * FROM {$table} ORDER BY id");
            $indexes = $inspector->indexNames($table);
            \sort($indexes);
            $snapshot[$table] = [$rows, $indexes];
        }
        \ksort($snapshot);

        return $snapshot;
    }

    public function testBinaryValueGivenAsAStreamIsWrittenWithItsContent(): void
    {
        $stream = \fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        \fwrite($stream, "a\0b");
        \rewind($stream);
        $dump = new DatabaseDump($this->databaseWithRows('sqlite'));

        self::assertSame("a\0b", new \ReflectionMethod($dump, 'literal')->invoke($dump, $stream, true));
    }
}
