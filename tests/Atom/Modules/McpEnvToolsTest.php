<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Modules\McpServer\McpSecretGuard;
use Atom\Modules\McpServer\McpServer;
use Atom\Support\DataRegistry;
use Atom\Terminal\Terminal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;

final class McpEnvToolsTest extends TestCase
{
    private const string OPEN = "MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=false\n";
    private const string PASSWORD = 'Invented pass #1';

    private string $root;
    private string $previousRoot;

    protected function setUp(): void
    {
        $this->previousRoot = Atom::$ROOT_DIR;
        $this->root = \dirname(__DIR__, 3) . '/runtime/temp/mcp_env_test_' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/config', 0777, true);
        \file_put_contents(
            $this->root . '/config/sample.php',
            "<?php return [env('APP_LOCALE', 'pl'), env('DB_PASSWORD'), env('DB_USERNAME'), env('MCP_ENV_ON', false), env('MCP_ENV_READ_ONLY', true)];",
        );
        Atom::$ROOT_DIR = $this->root;
        $this->write(self::OPEN . "APP_LOCALE=pl\nDB_PASSWORD='" . self::PASSWORD . "'\nDB_USERNAME=shop\n");
    }

    protected function tearDown(): void
    {
        Atom::$ROOT_DIR = $this->previousRoot;
        new ReflectionClass(Config::class)->getProperty('from')->setValue(null, []);
        $tree = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($tree as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($this->root);
    }

    public function testAgentReadsChangesAndChecksSingleVariables(): void
    {
        $server = $this->server();

        self::assertSame('pl', $this->call($server, 'atom.env.get', ['key' => 'APP_LOCALE'])['value']);
        self::assertTrue($this->call($server, 'atom.env.set', ['key' => 'APP_LOCALE', 'value' => 'en'])['changed']);
        self::assertStringContainsString("APP_LOCALE=en\n", (string) \file_get_contents($this->root . '/.env'));
        self::assertFalse($this->call($server, 'atom.env.validate', ['key' => 'APP_LOCAEL'])['existsInCode']);
        self::assertSame('4.0.0', $this->call($server, 'atom.env.validate')['atomVersion']);

        $names = \array_column($this->call($server, 'atom.env.list')['variables'], 'access', 'key');
        self::assertSame('denied', $names['DB_PASSWORD']);
    }

    public function testSwitchesInTheFileWorkImmediatelyAndCannotBeBypassed(): void
    {
        $server = $this->server();

        $this->write("MCP_ENV_ON=true\nAPP_LOCALE=pl\n");
        self::assertStringContainsString('read-only', $this->refusal($server, 'atom.env.set', ['key' => 'APP_LOCALE', 'value' => 'en']));

        $this->write("APP_LOCALE=pl\n");
        foreach (['atom.env.list', 'atom.env.get', 'atom.env.set', 'atom.env.validate'] as $tool) {
            self::assertStringContainsString('is off', $this->refusal($server, $tool, ['key' => 'APP_LOCALE', 'value' => 'en']));
        }
    }

    public function testChangesNeedWritePermissionAndAuthentication(): void
    {
        $withoutWrite = $this->server(['permissions' => ['allowWriteActions' => false]]);
        self::assertStringContainsString('allowWriteActions', $this->refusal($withoutWrite, 'atom.env.set', ['key' => 'APP_LOCALE', 'value' => 'en']));
        self::assertSame('pl', $this->call($withoutWrite, 'atom.env.get', ['key' => 'APP_LOCALE'])['value']);

        $withoutAuth = $this->server(['auth' => ['on' => false]]);
        self::assertStringContainsString('MCP_AUTH_ON', $this->refusal($withoutAuth, 'atom.env.get', ['key' => 'APP_LOCALE']));

        $closedByConfig = $this->server(['env' => ['on' => false]]);
        self::assertStringContainsString('config/mcp.php', $this->refusal($closedByConfig, 'atom.env.get', ['key' => 'APP_LOCALE']));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function waysAround(): iterable
    {
        $commands = [
            ['env:get', 'APP_LOCALE'], ['ENV:GET', 'APP_LOCALE'], ['config:show', 'database'], ['call', 'Atom\\Config\\Config::get', 'database'],
            ['backup:restore', 'x'], ['updater:key-generate'], ['exchange:keygen'], ['update:downgrade', '--restore-files'],
            ['update:rollback', 'x', ' --Restore-Files'], ['minify', '--css=.env'], ['minify', '--css=runtime/cache/config'], ['minify', '--css=runtime/state/salts.json'], ['salt:save'],
        ];
        foreach ($commands as $command) {
            yield 'terminal ' . \implode(' ', $command) => ['atom.terminal.run', ['command' => $command[0], 'args' => \array_slice($command, 1)]];
        }

        $calls = [
            ['Atom\\Config\\Config', 'get', ['database']], ['\\atom\\config\\DotConfig', 'get', ['database.password']],
            ['Atom\\Config\\Env\\EnvFile', 'load', ['x']], ['Atom\\View', 'renderViewOnly', ['x']],
            ['Atom\\Quick\\Quick', 'render', ['x']], ['Atom\\Security\\LocalSalt', 'saved', ['agent-log']], ['Atom\\Modules\\Updater\\BackupManager', 'restoreBackup', ['x']],
            ['Atom\\Modules\\NameGenerator\\Name', 'generate', ['../.env']],
        ];
        foreach ($calls as [$class, $method, $arguments]) {
            yield "class {$class}" => ['atom.class.invoke', ['class' => $class, 'method' => $method, 'args' => $arguments]];
        }

        yield 'placeholder in page data' => ['atom.data.set', ['path' => 'x', 'value' => ['a' => '{{ config:database.password }}']]];
        yield 'raw placeholder in page data' => ['atom.data.set', ['path' => 'x', 'value' => '{!!config:database.password!!}']];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('waysAround')]
    public function testOtherToolsDoNotOpenASideDoor(string $tool, array $arguments): void
    {
        $server = $this->server(['permissions' => [
            'allowWriteActions' => true, 'allowTerminalCommands' => true, 'allowClassInvocation' => true, 'allowedClassPrefixes' => ['Atom\\', 'atom\\'],
        ]]);

        self::assertNotSame('', $this->refusal($server, $tool, $arguments));
    }

    public function testOptionCannotHideTheRealCommand(): void
    {
        $server = $this->server(['permissions' => ['allowWriteActions' => true, 'allowTerminalCommands' => true]]);
        $error = $this->error($server, 'atom.terminal.run', ['command' => '--quiet', 'args' => ['config:show', 'database']]);

        self::assertSame(-32602, $error['code']);
        self::assertSame(0, $this->call($server, 'atom.terminal.run', ['command' => 'types:list'])['exitCode']);
    }

    public function testConfigurationHidesUserAndDatabaseInEverySection(): void
    {
        $connection = ['driver' => 'mysql', 'host' => '127.0.0.1', 'dbname' => 'shop', 'user' => 'shop_user', 'password' => 'x'];
        new ReflectionClass(Config::class)->getProperty('from')->setValue(null, [
            'database' => ['default' => 'mysql', 'choices' => ['mysql' => $connection]],
            'cluster' => ['remote' => $connection, 'on' => true],
            'mail' => ['username' => 'sender', 'from' => 'someone@example.com', 'port' => 25],
        ]);
        $server = $this->server();
        $read = fn(string $path): mixed => $this->call($server, 'atom.config.get', ['path' => $path])['value'];

        foreach (['database', 'cluster', 'mail'] as $section) {
            $json = (string) \json_encode($read($section));
            foreach (['shop', 'shop_user', 'sender', 'someone@example.com'] as $hidden) {
                self::assertStringNotContainsString('"' . $hidden . '"', $json);
            }
        }
        self::assertSame(McpSecretGuard::REDACTED, $read('database.default'));
        self::assertSame('127.0.0.1', $read('database.choices.mysql.host'));
        self::assertSame(25, $read('mail.port'));
    }

    public function testKnownSecretsAreRemovedFromResultsAndErrors(): void
    {
        $server = $this->server()
            ->registerTool('app.leak', 'Test', [], static fn(): array => ['text' => 'pass=' . self::PASSWORD, 'object' => (object) ['p' => self::PASSWORD]])
            ->registerTool('app.fail', 'Test', [], static fn(): never => throw new RuntimeException(
                "Access denied for user 'shop'@'localhost' to database 'shop' with " . self::PASSWORD,
            ))
            ->registerTool('app.echo', 'Test', [], static fn(array $args): mixed => $args['text']);

        self::assertStringNotContainsString(self::PASSWORD, (string) \json_encode($this->call($server, 'app.leak')));
        self::assertSame(
            'Access denied for user [REDACTED] to database [REDACTED] with [REDACTED]',
            $this->error($server, 'app.fail', [])['message'],
        );
        self::assertSame(['value' => self::PASSWORD], $this->call($server, 'app.echo', ['text' => self::PASSWORD]), 'A guess must not be confirmed.');
    }

    public function testEasySecretDoesNotDamageOrdinaryText(): void
    {
        $this->write(self::OPEN . "DB_PASSWORD=secret\n");

        self::assertSame('a secret garden', new McpSecretGuard($this->root)->clean('a secret garden'));
    }

    public function testConsoleServerUsesTheConfiguredPermissions(): void
    {
        new ReflectionClass(Config::class)->getProperty('from')->setValue(null, [
            'mcp' => ['on' => true, 'permissions' => ['allowWriteActions' => true], 'env' => ['on' => true, 'readOnly' => false]],
        ]);
        $terminal = new McpServer(['on' => true])->registerCommands(new Terminal(projectRoot: $this->root, colorsEnabled: false));
        $terminal->run(['atom.php', 'mcp:status']);

        self::assertMatchesRegularExpression('/Allow Write Actions\s+│ Yes/u', $terminal->getOutputBuffer());
        self::assertMatchesRegularExpression('/Variables from \.env\s+│ read and write/u', $terminal->getOutputBuffer());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function server(array $options = []): McpServer
    {
        return new McpServer([
            'on' => true,
            'permissions' => ['allowWriteActions' => true],
            'env' => ['on' => true, 'readOnly' => false],
            ...$options,
        ])->bindServices(dataRegistry: new DataRegistry());
    }

    private function write(string $content): void
    {
        \file_put_contents($this->root . '/.env', $content);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(McpServer $server, string $tool, array $arguments = []): array
    {
        $response = $this->send($server, $tool, $arguments);
        self::assertArrayHasKey('result', $response, (string) \json_encode($response));

        return $response['result']['structuredContent'];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{code: int, message: string}
     */
    private function error(McpServer $server, string $tool, array $arguments): array
    {
        $response = $this->send($server, $tool, $arguments);
        self::assertArrayHasKey('error', $response, (string) \json_encode($response));

        return $response['error'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function refusal(McpServer $server, string $tool, array $arguments): string
    {
        $error = $this->error($server, $tool, $arguments);
        self::assertSame(-32003, $error['code'], $error['message']);

        return $error['message'];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function send(McpServer $server, string $tool, array $arguments): array
    {
        return (array) $server->handleMessage([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);
    }
}
