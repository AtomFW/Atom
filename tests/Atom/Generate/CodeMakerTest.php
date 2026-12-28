<?php

declare(strict_types=1);

namespace Tests\Atom\Generate;

use Atom\DataBase\Database;
use Atom\DataBase\Migrations;
use Atom\DateTime\DateTime;
use Atom\Generate\CodeMaker;
use Atom\Modules\Contract\Module;
use Atom\Terminal\Terminal;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Kernel\TestApplication;

final class CodeMakerTest extends TestCase
{
    use TestApplication;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = \strtr(\dirname(__DIR__, 3), '\\', '/') . '/runtime/temp/maker_' . \bin2hex(\random_bytes(5));
        \mkdir($this->root, recursive: true);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->root);
    }

    public function testModelAndMigrationWorkTogetherInADatabase(): void
    {
        $fields = ['title', 'contact:email', 'unit_price:money', 'amount:int', 'is_open:bool', 'note:?text', 'weight:?float'];
        $maker = new CodeMaker($this->root);
        $maker->write($migration = $maker->migration('maker_orders', $fields));
        $maker->write($model = $maker->model('MakerOrder', 'maker_orders', $fields));

        $database = new Database(new DateTime(), ['dsn' => 'sqlite::memory:']);
        $this->startApplication($database);
        self::assertSame(['m0001_add_maker_orders'], new Migrations($database, new DateTime())->applyMigrations(includeCore: false, appDir: $this->root . '/migrations'));
        require "{$this->root}/{$model->path}";
        $class = 'App\Models\MakerOrder';
        $order = new $class();
        self::assertFalse($order->validate());
        $order->loadData(['title' => 'Chair', 'contact' => 'a@example.com', 'unitPrice' => '12.50', 'amount' => '3', 'isOpen' => '1', 'id' => 7]);
        self::assertNull($order->id);
        self::assertTrue($order->validate(), (string) \json_encode($order->errors));
        $order->save();

        $found = $class::findOne(['id' => $order->id]);
        self::assertSame(['Chair', 12.5, 3, true, null], [$found->title, $found->unitPrice, $found->amount, $found->isOpen, $found->note]);
        self::assertSame('migrations/m0002_add_others.schema.php', $maker->migration('others', ['name'])->path);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already a migration');
        $maker->migration('maker_orders', ['name']);
        self::assertSame('migrations/m0001_add_maker_orders.schema.php', $migration->path);
    }

    public function testModuleCanBeStarted(): void
    {
        $maker = new CodeMaker($this->root);
        $file = $maker->module('MakerNews');
        $maker->write($file);
        require "{$this->root}/{$file->path}";
        $class = 'Atom\Modules\MakerNews\MakerNews';
        self::assertInstanceOf(Module::class, new $class());
        self::assertSame("Switch it on in .env: MODULE_MAKER_NEWS=true", $file->next[1]);
    }

    public function testCommandsCreateFilesOnlyOnce(): void
    {
        $terminal = new Terminal(projectRoot: $this->root, colorsEnabled: false);
        self::assertSame(0, $terminal->run(['atom.php', 'controller:make', 'ShopController', '--actions=index,show']));
        self::assertStringContainsString('Create the view: view:make shop/show', $terminal->getOutputBuffer());
        self::assertSame(0, $terminal->run(['atom.php', 'model:make', 'Order', 'orders', '--fields=name:string,price:money']));
        self::assertSame(0, $terminal->run(['atom.php', 'migration:make', 'orders', '--fields=name:string,price:money']));
        self::assertSame(0, $terminal->run(['atom.php', 'module:make', 'News']));
        foreach (['app/Controllers/ShopController.php', 'app/Models/Order.php', 'migrations/m0001_add_orders.schema.php', 'Atom/Modules/News/News.php'] as $file) {
            self::assertFileExists("{$this->root}/{$file}");
        }
        \file_put_contents("{$this->root}/app/Models/Order.php", 'written by a person');
        try {
            $terminal->run(['atom.php', 'model:make', 'Order', 'orders']);
            self::fail();
        } catch (InvalidArgumentException $e) {
            self::assertSame('app/Models/Order.php already exists.', $e->getMessage());
        }
        self::assertSame('written by a person', \file_get_contents("{$this->root}/app/Models/Order.php"));
    }
}
