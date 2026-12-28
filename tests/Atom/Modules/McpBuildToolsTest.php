<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\Modules\McpServer\McpSecretGuard;
use Atom\Modules\McpServer\McpServer;
use Atom\Modules\McpServer\PermissionDeniedMcpException;
use Atom\Permission\PublicRoute;
use Atom\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Kernel\TestApplication;

final class McpBuildToolsTest extends TestCase
{
    use TestApplication;

    private string $root = '';
    private string $previousRoot = '';

    protected function setUp(): void
    {
        $this->previousRoot = Atom::$ROOT_DIR;
        $this->root = \strtr(\dirname(__DIR__, 3), '\\', '/') . '/runtime/temp/mcp_build_' . \bin2hex(\random_bytes(5));
        \mkdir($this->root . '/resources/Views', recursive: true);
        Atom::$ROOT_DIR = $this->root . '/';
    }

    protected function tearDown(): void
    {
        Atom::$ROOT_DIR = $this->previousRoot;
        self::removeDirectory($this->root);
    }

    public function testAgentCreatesAPageThatTheApplicationShows(): void
    {
        $server = $this->server();
        $this->call($server, 'atom.view.make', ['view' => 'Layouts/main', 'type' => 'layout']);
        $made = $this->call($server, 'atom.view.write', [
            'view' => 'shop/cart',
            'text' => "@head(['title' => 'Cart'])\n<h1>{{ mb_strtoupper(\$name) }}</h1>\n@foreach (\$items as \$item) <li>{{ \$item }}</li> @endforeach",
        ]);
        self::assertSame(['name', 'items'], $made['needsValues']);
        $route = $this->call($server, 'atom.route.write', ['file' => 'shop', 'routes' => [
            ['address' => '/cart/{name}', 'view' => 'shop/cart', 'public' => true],
            ['address' => '/basket', 'redirect' => '/cart/one'],
        ]]);
        self::assertStringContainsString("\$app->router->files(dirname(__DIR__) . '/app/route');", $route['next'][0]);

        $app = $this->startApplication(null);
        $app->view = new View();
        $app->router->files($this->root . '/app/route');
        self::assertSame(302, $this->send('GET', '/basket')[0]);
        self::assertSame(
            [['method' => 'GET', 'address' => '/basket'], ['method' => 'GET', 'address' => '/cart/{name}']],
            \array_map(static fn(array $one): array => \array_intersect_key($one, ['method' => 1, 'address' => 1]), $app->router->review()),
        );
        self::assertStringContainsString('<h1>ANNA</h1>', $app->view->renderViewOnly('shop/cart', ['name' => 'anna', 'items' => ['a']]));
    }

    public function testNothingIsWrittenUntilBothSwitchesAreOn(): void
    {
        $page = ['view' => 'a', 'text' => 'a'];
        self::assertStringContainsString('MCP_ALLOW_BUILD=true', $this->refusal($this->server(['allowBuild' => false]), 'atom.view.write', $page));
        self::assertStringContainsString('MCP_ALLOW_BUILD=true', $this->refusal($this->server(['allowBuild' => false]), 'atom.view.read', ['view' => 'a']));
        self::assertStringContainsString('allowWriteActions', $this->refusal($this->server(['allowWriteActions' => false]), 'atom.view.write', $page));
        self::assertFalse($this->call($this->server(), 'atom.view.write', [...$page, 'dryRun' => true])['created']);
        self::assertSame(['.', '..'], \scandir($this->root . '/resources/Views'));
    }

    /**
     * @param array<string, mixed> $args
     */
    #[DataProvider('attacks')]
    public function testRefusesCodeSecretsAndOtherPlaces(string $tool, array $args): void
    {
        $this->write('app/Controllers/AdminController.php', '<?php class AdminController { public function remove() {} private function hidden() {} }');
        self::assertNotSame('', $this->refusal($this->server(), $tool, $args));
        self::assertDirectoryDoesNotExist($this->root . '/app/route');
        self::assertSame(['.', '..'], \scandir($this->root . '/resources/Views'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function attacks(): iterable
    {
        $public = ['address' => '/a', 'public' => true];
        $attacks = [
            ['atom.view.write', ['view' => 'a', 'text' => '<?php system("id");']],
            ['atom.view.write', ['view' => 'a', 'text' => '{{ $_ENV["DB_PASSWORD"] }}']],
            ['atom.view.write', ['view' => 'a', 'text' => '{{config:database.driver.password}}']],
            ['atom.view.write', ['view' => '../../public/index', 'text' => 'a']],
            ['atom.view.write', ['view' => 'a', 'text' => '@if ($a) no end']],
            ['atom.view.write', ['view' => 'a', 'text' => "\xff"]],
            ['atom.view.make', ['view' => 'a', 'title' => "\$_ENV['DB_PASSWORD']"]],
            ['atom.view.make', ['view' => 'a', 'title' => '$this->quick']],
            ['atom.view.make', ['view' => 'a', 'title' => '{{config:app.key}}']],
            ['atom.view.make', ['view' => 'a', 'type' => 'unknown']],
            ['atom.route.write', ['file' => '../index', 'routes' => [[...$public, 'view' => 'a']]]],
            ['atom.route.write', ['file' => 'a', 'routes' => []]],
            ['atom.route.write', ['file' => 'a', 'routes' => [['address' => '/a', 'view' => 'a']]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [[...$public, 'view' => "a'); system('id'); //"]]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [['view' => 'a', 'public' => true, 'address' => "/a'); system('id'); //"]]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [['view' => 'a', 'public' => true, 'address' => '/_atom/mcp']]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [['address' => '/a', 'redirect' => 'https://other.example']]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [['address' => '/a', 'redirect' => '//other.example']]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [[...$public, 'controller' => 'AdminController', 'action' => 'remove']]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [['address' => '/a', 'permission' => 'x', 'controller' => 'AdminController', 'action' => 'hidden']]]],
            ['atom.route.write', ['file' => 'a', 'routes' => [['address' => '/a', 'permission' => 'x', 'controller' => '../AdminController']]]],
            ['atom.code.make', ['kind' => 'controller', 'name' => 'Shop {} system("id"); class A']],
            ['atom.code.make', ['kind' => 'controller', 'name' => 'Shop', 'actions' => ['render']]],
            ['atom.code.make', ['kind' => 'controller', 'name' => 'Shop', 'actions' => ['__construct']]],
            ['atom.code.make', ['kind' => 'controller', 'name' => 'Admin']],
            ['atom.code.make', ['kind' => 'model', 'name' => 'List', 'table' => 'a', 'fields' => ['name']]],
            ['atom.code.make', ['kind' => 'model', 'name' => 'Shop', 'table' => "a'; system('id'); '", 'fields' => ['name']]],
            ['atom.code.make', ['kind' => 'model', 'name' => 'Shop', 'table' => 'a', 'fields' => ['name:system']]],
            ['atom.code.make', ['kind' => 'migration', 'table' => 'a', 'fields' => []]],
            ['atom.code.make', ['kind' => 'other', 'name' => 'A']],
            ['atom.quick.preview', ['text' => '{{config:database.driver.password}}']],
        ];
        foreach ($attacks as $number => $attack) {
            yield "{$number} {$attack[0]}" => $attack;
        }
    }

    public function testKeepsTheOldTextAndHidesAPhpViewOnlyWhenAsked(): void
    {
        $server = $this->server();
        $this->call($server, 'atom.view.write', ['view' => 'a', 'text' => 'old']);
        self::assertStringContainsString('already exists', $this->refusal($server, 'atom.view.write', ['view' => 'a', 'text' => 'new']));
        $answer = $this->call($server, 'atom.view.write', ['view' => 'a', 'text' => 'new', 'replace' => true]);
        self::assertSame('old', \file_get_contents("{$this->root}/{$answer['oldText']}"));
        self::assertSame('new', $this->call($server, 'atom.view.read', ['view' => 'a'])['text']);

        $this->write('resources/Views/b.php', '<p><?= htmlspecialchars($name) ?></p>');
        self::assertStringContainsString('would no longer be shown', $this->refusal($server, 'atom.view.write', ['view' => 'b', 'text' => 'new']));
        self::assertSame('<p>{{ $name }}</p>', \trim($this->call($server, 'atom.view.convert', ['view' => 'b'])['text']));
        self::assertSame(
            [['a', 'Runner template'], ['b', 'Runner template']],
            \array_map(static fn(array $view): array => [$view['view'], $view['kind']], $this->call($server, 'atom.view.list')['views']),
        );
    }

    public function testMakesCodeFromNamesOnly(): void
    {
        $server = $this->server();
        $controller = $this->call($server, 'atom.code.make', ['kind' => 'controller', 'name' => 'Shop', 'actions' => ['index', 'showCart']]);
        self::assertSame('app/Controllers/ShopController.php', $controller['file']);
        self::assertStringContainsString("return \$this->render('shop/show-cart');", $controller['text']);
        self::assertFileExists("{$this->root}/{$controller['file']}");
        self::assertSame('migrations/m0001_add_orders.schema.php', $this->call($server, 'atom.code.make', ['kind' => 'migration', 'table' => 'orders', 'fields' => ['name']])['file']);
        self::assertTrue($this->call($server, 'atom.route.write', ['file' => 'shop', 'routes' => [
            ['address' => '/shop', 'controller' => 'ShopController', 'permission' => 'shop.read'],
        ]])['created']);
    }

    public function testDoesNotLeadAroundThePermissionOfAnotherRoute(): void
    {
        $this->write('app/Controllers/SiteController.php', '<?php class SiteController { public function home() {} }');
        $app = $this->startApplication(null);
        $app->router->get('/admin', [\App\Controllers\SiteController::class, 'home'], ['permission' => 'admin.open']);
        $app->router->get('/open', #[PublicRoute] static fn(): string => 'a');
        $server = $this->server();
        new \ReflectionProperty(McpServer::class, 'app')->setValue($server, Atom::$app);

        $route = ['address' => '/other', 'controller' => 'SiteController', 'action' => 'home', 'permission' => 'profile.read'];
        self::assertStringContainsString('already has the route /admin', $this->refusal($server, 'atom.route.write', ['file' => 'a', 'routes' => [$route]]));
        self::assertTrue($this->call($server, 'atom.route.write', ['file' => 'a', 'routes' => [[...$route, 'permission' => 'admin.open']]])['created']);
        self::assertSame([false, true], \array_column($this->call($server, 'atom.route.list')['routes'], 'public'));
    }

    public function testExplainsAndAudits(): void
    {
        \copy(\dirname(__DIR__, 3) . '/README.md', $this->root . '/README.md');
        $server = $this->server(['allowBuild' => false, 'allowWriteActions' => false]);
        self::assertContains('Routes', $this->call($server, 'atom.guide')['topics']);
        self::assertStringStartsWith('## Routes', $this->call($server, 'atom.guide', ['topic' => 'routes'])['text']);
        self::assertStringNotContainsString('## Own Configuration Files', $this->call($server, 'atom.guide', ['topic' => 'routes'])['text']);
        self::assertArrayHasKey('Loops', $this->call($server, 'atom.guide', ['topic' => 'directives'])['directives']);
        self::assertSame('Hi Anna &lt;b&gt;', $this->call($server, 'atom.quick.preview', ['text' => 'Hi {{user.name}}', 'values' => ['user' => ['name' => 'Anna <b>']]])['result']);

        $this->write('resources/Views/a.runner.php', '@if ($a)');
        $audit = $this->call($server, 'atom.audit', ['areas' => ['views'], 'level' => 'error']);
        self::assertSame(1, $audit['errors']);
        self::assertSame('resources/Views/a.runner.php', $audit['areas']['views'][0]['place']);
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('commands')]
    public function testCommandOfTheTerminalCannotPutASecretInAView(array $args): void
    {
        $this->expectException(PermissionDeniedMcpException::class);
        new McpSecretGuard($this->root)->assertCommandAllowed('view:make', $args);
    }

    /**
     * @return iterable<array{list<string>}>
     */
    public static function commands(): iterable
    {
        yield [['a', "--title=\$_ENV['DB_PASSWORD']"]];
        yield [['a', "--title=\$GLOBALS['a']"]];
        yield [['a', '--title={{config:app.key}}']];
    }

    /**
     * @param array<string, bool> $permissions
     */
    private function server(array $permissions = []): McpServer
    {
        return new McpServer(['on' => true, 'permissions' => ['allowRead' => true, 'allowWriteActions' => true, 'allowBuild' => true, ...$permissions]]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function call(McpServer $server, string $tool, array $args = []): array
    {
        $answer = $server->handleMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
        self::assertArrayHasKey('result', $answer ?? [], (string) \json_encode($answer));

        return $answer['result']['structuredContent'];
    }

    /**
     * @param array<string, mixed> $args
     */
    private function refusal(McpServer $server, string $tool, array $args): string
    {
        $answer = $server->handleMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
        self::assertContains($answer['error']['code'] ?? null, [-32602, -32003], (string) \json_encode($answer));

        return $answer['error']['message'];
    }

    private function write(string $file, string $text): void
    {
        if (!\is_dir(\dirname("{$this->root}/{$file}"))) {
            \mkdir(\dirname("{$this->root}/{$file}"), recursive: true);
        }
        \file_put_contents("{$this->root}/{$file}", $text);
    }
}
