<?php

declare(strict_types=1);

namespace Tests\Atom\Database;

use Atom\DataBase\Database;
use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\ColumnKind;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaInspector;
use Atom\DataBase\Schema\SchemaTypes;
use Atom\DataBase\Schema\TableDefinition;
use Atom\DataBase\Schema\Type\PointType;
use Atom\Types\Point;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Type;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The same schema and query code run on every available database.
 */
final class PortableDatabaseTest extends TestCase
{
    use TestDatabases;

    /** Text that breaks careless SQL: quotes, backslashes, semicolons, new lines and characters above 3 bytes. */
    private const string DIFFICULT_TEXT = "O'Brien \\' \"x\" `y`;\n-- zażółć 🎄 \\";

    #[DataProvider('databases')]
    public function testTableKeepsItsColumnsIndexesAndGeneratedValues(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_a');
        $inspector = new SchemaInspector($db);

        self::assertTrue($inspector->tableExists($db->table($table)));
        self::assertTrue($inspector->columnExists($db->table($table), 'created_at'));
        self::assertFalse($inspector->columnExists($db->table($table), 'missing'));
        self::assertTrue(SchemaBuilder::forDatabase($db)->hasIndex($table, '{{prefix}}ux_code'));

        $db->insertRow($table, ['code' => 'a', 'name' => self::DIFFICULT_TEXT]);
        $db->insertRow($table, ['code' => 'b', 'name' => 'x', 'ends_at' => '2030-01-02 03:04:05.678']);

        $forever = $db->fetchRow($table, ['code' => 'a']);
        $limited = $db->fetchRow($table, ['code' => 'b']);
        self::assertNotNull($forever);
        self::assertNotNull($limited);
        self::assertSame(self::DIFFICULT_TEXT, $forever['name']);
        self::assertSame([1, 0], [(int) $forever['is_forever'], (int) $limited['is_forever']]);
        self::assertSame(7, (int) $forever['level']);
        self::assertStringStartsWith('2030-01-02 03:04:05.678', (string) $limited['ends_at']);
        self::assertSame(
            $driver === 'sqlite' ? self::DIFFICULT_TEXT : \hash('sha256', self::DIFFICULT_TEXT, true),
            $forever['name_hash'],
        );

        $created = new \DateTimeImmutable((string) $forever['created_at'], new \DateTimeZone('UTC'));
        self::assertEqualsWithDelta(\time(), $created->getTimestamp(), 60, 'Times are kept in UTC');
    }

    #[DataProvider('databases')]
    public function testUniqueIndexRefusesTheSameValue(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_b');
        $db->insertRow($table, ['code' => 'a', 'name' => 'first']);

        $this->expectException(UniqueConstraintViolationException::class);
        $db->insertRow($table, ['code' => 'a', 'name' => 'second']);
    }

    #[DataProvider('databases')]
    public function testSchemaChangesCanBeRepeatedAndUndone(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_c');
        $db->insertRow($table, ['code' => 'a', 'name' => 'kept']);
        $schema = SchemaBuilder::forDatabase($db);

        // The second description differs, yet the existing table and its rows stay.
        $schema->createTable($table, static fn(TableDefinition $new) => $new->id());
        self::assertSame(1, $db->countRows($table));

        $addColumn = static fn(TableDefinition $new) => $new->string('note', 20)->default('none');
        $schema->addColumns($table, $addColumn);
        $schema->addColumns($table, $addColumn);
        self::assertSame('none', $db->fetchValue($table, 'note'));

        $schema->addIndex($table, ['note'], '{{prefix}}ix_note');
        $schema->addIndex($table, ['note'], '{{prefix}}ix_note');
        self::assertTrue($schema->hasIndex($table, '{{prefix}}ix_note'));

        $schema->dropIndexes($table, '{{prefix}}ix_note', '{{prefix}}never_existed');
        self::assertFalse($schema->hasIndex($table, '{{prefix}}ix_note'));

        $schema->dropColumns($table, 'note', 'never_existed');
        self::assertFalse($schema->hasColumn($table, 'note'));
        self::assertSame('kept', $db->fetchValue($table, 'name'));

        $schema->dropTable($table);
        $schema->dropTable($table);
        self::assertFalse($schema->hasTable($table));
    }

    #[DataProvider('databases')]
    public function testUniqueIndexIsLeftOutWhenRowsAlreadyRepeat(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_d');
        $db->insertBatch($table, [['code' => 'a', 'name' => 'same'], ['code' => 'b', 'name' => 'same']]);
        $schema = SchemaBuilder::forDatabase($db);

        $schema->addUnique($table, ['name'], '{{prefix}}ux_name');
        self::assertFalse($schema->hasIndex($table, '{{prefix}}ux_name'));
        self::assertSame(2, $db->countRows($table));
    }

    #[DataProvider('databases')]
    public function testTheSameIndexNameWorksInTwoTables(string $driver): void
    {
        $db = self::openDatabase($driver);
        $schema = SchemaBuilder::forDatabase($db);

        self::assertTrue($schema->hasIndex(self::createVisits($db, 'visits_e'), '{{prefix}}ux_code'));
        self::assertTrue($schema->hasIndex(self::createVisits($db, 'visits_f'), '{{prefix}}ux_code'));
    }

    #[DataProvider('databases')]
    public function testRelationIsCheckedByServersAndLeftOutForOrphans(string $driver): void
    {
        $db = self::openDatabase($driver);
        $schema = SchemaBuilder::forDatabase($db);
        $schema->createTable('owners', static fn(TableDefinition $new) => $new->id(ColumnKind::Integer));
        foreach (['pets', 'strays'] as $table) {
            $schema->createTable($table, static function (TableDefinition $new): void {
                $new->id(ColumnKind::Integer);
                $new->integer('owner_id')->unsigned();
                $new->index(['owner_id'], '{{prefix}}ix_owner');
            });
        }
        $db->insertRow('strays', ['owner_id' => 99]);

        $inspector = new SchemaInspector($db);
        foreach (['pets', 'strays', 'pets'] as $table) {
            $schema->addForeignKey($table, 'owner_id', 'owners', 'id', "{{prefix}}fk_{$table}");
        }

        self::assertSame($driver !== 'sqlite', $inspector->foreignKeyExists($db->table('pets'), $db->table('fk_pets')));
        self::assertFalse($inspector->foreignKeyExists($db->table('strays'), $db->table('fk_strays')));

        $schema->dropForeignKey('pets', '{{prefix}}fk_pets');
        self::assertFalse($inspector->foreignKeyExists($db->table('pets'), $db->table('fk_pets')));
    }

    #[DataProvider('databases')]
    public function testMissingRowsAreAddedOnceAndNumberingContinues(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_g');
        $schema = SchemaBuilder::forDatabase($db);
        $rows = [
            ['id' => 5, 'code' => 'a', 'name' => 'from migration'],
            ['id' => 9, 'code' => 'b', 'name' => 'from migration'],
        ];
        $db->insertRow($table, ['id' => 5, 'code' => 'z', 'name' => 'own row']);

        self::assertSame(1, $schema->insertMissing($table, $rows, [['id'], ['code']], idColumn: 'id'));
        self::assertSame(0, $schema->insertMissing($table, $rows, [['id'], ['code']], idColumn: 'id'));
        self::assertSame('own row', $db->fetchValue($table, 'name', ['id' => 5]));
        self::assertSame(10, $db->insertRow($table, ['code' => 'c', 'name' => 'next']));
    }

    #[DataProvider('databases')]
    public function testInsertUpdateUpsertAndDelete(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_h');

        $id = $db->insertRow($table, ['code' => 'a', 'name' => 'one']);
        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);

        self::assertSame(1, $db->updateRows($table, ['name' => 'two', 'ends_at' => null], ['id' => $id]));
        self::assertSame(0, $db->updateRows($table, ['name' => 'two'], ['id' => $id + 100]));

        $db->upsertRow($table, ['code' => 'a', 'name' => 'three', 'level' => 9], ['code'], ['name']);
        $db->upsertRow($table, ['code' => 'b', 'name' => 'new', 'level' => 9], ['code']);
        self::assertSame(['three', 7], [$db->fetchValue($table, 'name', ['code' => 'a']), (int) $db->fetchValue($table, 'level', ['code' => 'a'])]);
        self::assertSame(2, $db->countRows($table));

        $db->incrementColumn($table, 'level', ['code' => 'b'], 2);
        self::assertSame(11, (int) $db->fetchValue($table, 'level', ['code' => 'b']));

        self::assertSame(2, $db->deleteRows($table, ['code' => ['a', 'b', 'missing']]));
        self::assertFalse($db->exists($table));
    }

    #[DataProvider('databases')]
    public function testReadsWithCriteriaOrderLimitAndOffset(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_i');
        $rows = [];
        foreach (\range(1, 7) as $number) {
            $rows[] = ['code' => "c{$number}", 'name' => 'n', 'level' => $number, 'ends_at' => $number > 5 ? '2030-01-01 00:00:00' : null];
        }
        self::assertSame(7, $db->insertBatch($table, $rows, chunkSize: 3));

        $page = $db->fetchRows($table, ['name' => 'n'], ['level'], 'level', \SortDirection::Descending, 2, 1);
        self::assertSame([6, 5], \array_map(intval(...), \array_column($page, 'level')));
        self::assertSame(5, $db->countRows($table, ['ends_at' => null]));
        self::assertSame(2, $db->countRows($table, ['code' => ['c1', 'c7']]));
        self::assertSame([], $db->fetchRows($table, ['code' => []]));
        self::assertCount(7, \iterator_to_array($db->streamTable($table, orderBy: 'id')));

        $query = $db->selectFrom($table, ['code'])->where('level = :level')->setParameter('level', 3);
        self::assertSame([['code' => 'c3']], $db->fetchBuilt($query));
    }

    #[DataProvider('databases')]
    public function testBinaryValuesComeBackUnchanged(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_j');
        $everyByte = \implode('', \array_map(\chr(...), \range(0, 255)));
        $token = "\x00'\\\xff;\n\x1a\"" . \random_bytes(8);

        $db->insertRow($table, ['code' => 'a', 'name' => 'x', 'token' => $token], ['token' => 'binary']);
        $db->updateRows($table, ['data' => $everyByte], ['token' => $token], ['token' => 'binary', 'data' => 'binary']);

        self::assertSame($token, $db->fetchValue($table, 'token', ['code' => 'a']));
        self::assertSame($everyByte, $db->fetchValue($table, 'data', ['token' => $token], types: ['token' => 'binary']));
        self::assertSame($everyByte, $db->fetchBuilt($db->selectFrom($table, ['data']))[0]['data']);
        foreach ($db->streamTable($table, columns: ['data']) as $row) {
            self::assertSame($everyByte, $row['data']);
        }
    }

    #[DataProvider('databases')]
    public function testPointsAreWrittenAndReadInTheFormOfTheDatabase(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_k');

        $db->insertRow($table, ['code' => 'a', 'name' => 'object', 'place' => new Point(-52.2296756, 21.0122287)]);
        $db->insertRow($table, ['code' => 'b', 'name' => 'pair', 'place' => [1.5, 1e-7]], ['place' => SchemaTypes::POINT]);

        $stored = $db->fetchValue($table, 'place', ['code' => 'a']);
        self::assertSame([-52.2296756, 21.0122287], Type::getType(SchemaTypes::POINT)->convertToPHPValue($stored, $db->getDatabasePlatform()));
        self::assertEquals(new Point(-52.2296756, 21.0122287), Point::fromDatabase($stored));
        self::assertSame([1.5, 1e-7], PointType::coordinates((string) $db->fetchValue($table, 'place', ['code' => 'b'])));
    }

    #[DataProvider('databases')]
    public function testTransactionIsKeptOrRolledBackAsAWhole(string $driver): void
    {
        $db = self::openDatabase($driver);
        $table = self::createVisits($db, 'visits_l');
        $db->rawExecute('CREATE TABLE {{prefix}}plain (word VARCHAR(20) NOT NULL)');

        $db->transactional(static function () use ($db, $table): void {
            // A table without numbering must not break the transaction when the last number is asked for.
            $db->insertRow('plain', ['word' => 'x']);
            $db->insertRow($table, ['code' => 'a', 'name' => 'kept']);
        });

        try {
            $db->transactional(static function () use ($db, $table): never {
                $db->insertRow($table, ['code' => 'b', 'name' => 'undone']);
                throw new \LogicException('stop');
            });
        } catch (\LogicException) {
        }

        self::assertSame(['a'], $db->pluck($table, 'code'));
        self::assertSame(1, $db->countRows('plain'));
    }

    #[DataProvider('databases')]
    public function testCollationsCompareTextInTheSameWay(string $driver): void
    {
        $db = self::openDatabase($driver);
        $schema = SchemaBuilder::forDatabase($db);
        $schema->createTable('texts', static function (TableDefinition $new): void {
            $new->string('exact', 20)->collation(Collation::Binary);
            $new->string('token', 20)->collation(Collation::Ascii);
        });
        $db->insertRow('texts', ['exact' => 'Żółw', 'token' => 'AbC']);

        self::assertTrue($db->exists('texts', ['exact' => 'Żółw']));
        self::assertFalse($db->exists('texts', ['exact' => 'żółw']));
        self::assertFalse($db->exists('texts', ['token' => 'abc']));
    }

    public function testWithPrefixLeavesTheOriginalConnectionUnchanged(): void
    {
        $db = self::openDatabase('sqlite');
        $other = $db->withPrefix('other_');

        self::assertSame('other_users', $other->table('users'));
        self::assertSame($db->tablePrefix . 'users', $db->table('users'));
        self::assertSame($db->getPdo(), $other->getPdo());
    }

    public function testDirectoryOfTheSqliteFileIsCreated(): void
    {
        $directory = \dirname(__DIR__, 3) . '/runtime/temp/sqlite_' . \bin2hex(\random_bytes(4));
        $file = $directory . '/deep/database.sqlite';

        try {
            $db = new Database(new \Atom\DateTime\DateTime(), ['dsn' => 'sqlite:' . $file]);
            $db->rawExecute('CREATE TABLE x (id INTEGER)');
            unset($db);
            \gc_collect_cycles(); // closes the file, otherwise Windows does not delete it
            self::assertFileExists($file);
        } finally {
            foreach ([$file, $directory . '/deep', $directory] as $path) {
                match (true) {
                    \is_file($path) => \unlink($path),
                    \is_dir($path) => \rmdir($path),
                    default => null,
                };
            }
        }
    }

    private static function createVisits(Database $db, string $table): string
    {
        SchemaBuilder::forDatabase($db)->createTable($table, static function (TableDefinition $new): void {
            $new->id(ColumnKind::Integer);
            $new->string('code', 8)->collation(Collation::Ascii);
            $new->string('name');
            $new->tinyInteger('level')->unsigned()->default(7);
            $new->flag('is_forever')->storedNullStateOf('ends_at');
            $new->binary('name_hash', 32)->storedSha256Of('name');
            $new->varBinary('token', 32)->nullable();
            $new->varBinary('data', 256)->nullable();
            $new->point('place')->nullable();
            $new->dateTime('ends_at')->nullable();
            $new->dateTime('created_at')->useCurrent();
            $new->unique(['code'], '{{prefix}}ux_code');
        });

        return $table;
    }
}
