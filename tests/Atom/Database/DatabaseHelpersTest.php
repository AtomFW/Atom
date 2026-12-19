<?php

declare(strict_types=1);

namespace Tests\Atom\DataBase;

use Atom\Atom;
use Atom\DataBase\Database;
use Atom\DataBase\DbModel;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use SortDirection;

final class HelperTestItemModel extends DbModel
{
    public int $id = 0;
    public string $skuCode = '';
    public int $stockQty = 0;

    public static function tableName(): string
    {
        return 'items';
    }

    /**
     * @return list<string>
     */
    public static function attributes(): array
    {
        return ['skuCode', 'stockQty'];
    }
}

final class DatabaseHelpersTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->db = Database::fromExistingPdo($pdo);
        $this->db->setTablePrefix('at_');

        $this->db->rawExecute(
            'CREATE TABLE `{{prefix}}items` (
                `id` INTEGER PRIMARY KEY AUTOINCREMENT,
                `sku_code` VARCHAR(64) NOT NULL UNIQUE,
                `stock_qty` INTEGER NOT NULL DEFAULT 0,
                `category` VARCHAR(32) NULL
            )',
        );
    }

    public function testPrefixHelpersAndSqlTemplateInterpolation(): void
    {
        self::assertTrue($this->db->hasPrefix());
        self::assertSame('at_', $this->db->getPrefix());
        self::assertSame('at_', $this->db->prefix());
        self::assertSame('at_items', $this->db->prefix('items'));
        self::assertSame('at_items', $this->db->prefix('at_items'));
        self::assertSame('items', $this->db->stripPrefix('at_items'));
        self::assertSame('SELECT * FROM at_items', $this->db->interpolatePrefix('SELECT * FROM {{prefix}}items'));
    }

    public function testInsertBatchFetchPluckExistsCountUpdateDeleteUpsertAndStream(): void
    {
        $firstId = $this->db->insertRow('items', [
            'sku_code' => 'ATOM-001',
            'stock_qty' => 10,
            'category' => 'core',
        ]);
        self::assertSame(1, $firstId);

        $insertedCount = $this->db->insertBatch('items', [
            ['sku_code' => 'ATOM-002', 'stock_qty' => 25, 'category' => 'core'],
            ['sku_code' => 'ATOM-003', 'stock_qty' => 5, 'category' => 'edge'],
            ['sku_code' => 'ATOM-004', 'stock_qty' => 40, 'category' => null],
        ], chunkSize: 2);
        self::assertSame(3, $insertedCount);

        self::assertTrue($this->db->exists('items', ['sku_code' => 'ATOM-002']));
        self::assertFalse($this->db->exists('items', ['sku_code' => 'NON-EXISTENT']));
        self::assertSame(4, $this->db->countRows('items'));
        self::assertSame(2, $this->db->countRows('items', ['category' => 'core']));
        self::assertSame(1, $this->db->countRows('items', ['category' => null]));

        self::assertSame(25, (int) $this->db->fetchValue('items', 'stock_qty', ['sku_code' => 'ATOM-002']));

        $row = $this->db->fetchRow('items', ['sku_code' => ['ATOM-003', 'ATOM-004']], ['sku_code', 'stock_qty'], 'stock_qty', SortDirection::Descending);
        self::assertNotNull($row);
        self::assertSame('ATOM-004', $row['sku_code']);

        $skuList = $this->db->pluck('items', 'sku_code', ['category' => 'core'], orderBy: 'id', direction: SortDirection::Ascending);
        self::assertSame(['ATOM-001', 'ATOM-002'], $skuList);

        $qtyMap = $this->db->pluck('items', 'stock_qty', ['category' => 'core'], keyColumn: 'sku_code');
        self::assertSame(10, (int) $qtyMap['ATOM-001']);
        self::assertSame(25, (int) $qtyMap['ATOM-002']);

        // Atomic increment / decrement
        $this->db->incrementColumn('items', 'stock_qty', ['sku_code' => 'ATOM-001'], 7);
        self::assertSame(17, (int) $this->db->fetchValue('items', 'stock_qty', ['sku_code' => 'ATOM-001']));
        $this->db->decrementColumn('items', 'stock_qty', ['sku_code' => 'ATOM-001'], 2);
        self::assertSame(15, (int) $this->db->fetchValue('items', 'stock_qty', ['sku_code' => 'ATOM-001']));

        // Atomic UPSERT (`ON CONFLICT` on SQLite)
        $this->db->upsertRow('items', ['sku_code' => 'ATOM-002', 'stock_qty' => 99, 'category' => 'core'], ['sku_code']);
        self::assertSame(99, (int) $this->db->fetchValue('items', 'stock_qty', ['sku_code' => 'ATOM-002']));

        // O(1) Generator streaming
        $streamedSkus = [];
        foreach ($this->db->streamTable('items', orderBy: 'id', direction: SortDirection::Ascending) as $streamRow) {
            $streamedSkus[] = $streamRow['sku_code'];
            if (\count($streamedSkus) === 2) {
                break; // Early break still releases cursor cleanly in finally!
            }
        }
        self::assertSame(['ATOM-001', 'ATOM-002'], $streamedSkus);

        // Parameterized update & delete
        $updated = $this->db->updateRows('items', ['stock_qty' => 50], ['sku_code' => 'ATOM-003']);
        self::assertSame(1, $updated);
        self::assertSame(50, (int) $this->db->fetchValue('items', 'stock_qty', ['sku_code' => 'ATOM-003']));

        $deleted = $this->db->deleteRows('items', ['sku_code' => 'ATOM-004']);
        self::assertSame(1, $deleted);
        self::assertSame(3, $this->db->countRows('items'));
    }

    public function testEmptyCriteriaGuardPreventsAccidentalFullTableDelete(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->db->deleteRows('items', []);
    }

    public function testDbModelPrefixAndStreamingHelpers(): void
    {
        $prevApp = Atom::$app ?? null;
        $ref = new \ReflectionClass(Atom::class);
        /** @var Atom $fakeApp */
        $fakeApp = $ref->newInstanceWithoutConstructor();
        $fakeApp->db = $this->db;
        Atom::$app = $fakeApp;

        try {
            self::assertSame('at_', HelperTestItemModel::tablePrefix());
            self::assertSame('at_items', HelperTestItemModel::prefixedTableName());
            self::assertSame('at_', \db_prefix());
            self::assertSame('at_users', \db_prefix('users'));

            HelperTestItemModel::insertBatch([
                ['sku_code' => 'MOD-1', 'stock_qty' => 11],
                ['sku_code' => 'MOD-2', 'stock_qty' => 22],
            ]);

            self::assertTrue(HelperTestItemModel::exists(['skuCode' => 'MOD-1']));
            self::assertSame(2, HelperTestItemModel::count());

            $models = \iterator_to_array(HelperTestItemModel::streamAll(orderBy: 'stockQty', direction: SortDirection::Descending));
            self::assertCount(2, $models);
            self::assertSame('MOD-2', $models[0]->skuCode);

            HelperTestItemModel::updateWhere(['stockQty' => 33], ['skuCode' => 'MOD-1']);
            $updated = HelperTestItemModel::findOne(['skuCode' => 'MOD-1']);
            self::assertInstanceOf(HelperTestItemModel::class, $updated);
            self::assertSame(33, $updated->stockQty);

            self::assertSame(1, HelperTestItemModel::deleteWhere(['skuCode' => 'MOD-2']));
            self::assertSame(1, HelperTestItemModel::count());
        } finally {
            if ($prevApp !== null) {
                Atom::$app = $prevApp;
            }
        }
    }
}
