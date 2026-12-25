<?php

declare(strict_types=1);

namespace Tests\Atom\Terminal;

use Atom\Config\Config;
use Atom\Config\Env\EnvAccessDeniedException;
use Atom\Terminal\Terminal;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

final class EnvCommandsTest extends TestCase
{
    private string $root;

    /** @var array<string, mixed> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $this->previousEnv = $_ENV;
        $this->root = \dirname(__DIR__, 3) . '/runtime/temp/env_commands_test_' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/config', 0777, true);
        \file_put_contents($this->root . '/config/sample.php', <<<'PHP'
            <?php
            return [
                'locale' => env('APP_LOCALE', 'pl'),
                'shrink' => (bool) env('APP_SHRINK', false),
                'other' => [env('APP_NO_DB', false), env('MCP_ENV_ON', false), env('MCP_ENV_READ_ONLY', true)],
            ];
            PHP);
        $this->write("APP_NO_DB=true\nMCP_ENV_ON=true\nMCP_ENV_READ_ONLY=false\nAPP_LOCALE=pl\n");
    }

    protected function tearDown(): void
    {
        $_ENV = $this->previousEnv;
        foreach (['MODULE_ENV_SWITCHED', 'MCP_ENV_ON', 'MCP_ENV_READ_ONLY', 'APP_LOCALE', 'APP_NO_DB'] as $name) {
            unset($_SERVER[$name]);
        }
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

    public function testReadsAndChangesAVariable(): void
    {
        self::assertSame([0, 'APP_LOCALE=pl'], $this->execute('env:get', 'APP_LOCALE'));
        self::assertSame([0, 'APP_SHRINK is not set in .env, default: false'], $this->execute('env:get', 'APP_SHRINK'));

        [$exitCode, $output] = $this->execute('env:set', 'APP_LOCALE', 'en');
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('changed from pl to en', $output);
        self::assertStringContainsString('already has this value', $this->execute('env:set', 'APP_LOCALE=en')[1]);
        self::assertStringContainsString('APP_LOCALE=en', (string) \file_get_contents($this->root . '/.env'));
    }

    public function testValidationReturnsAnExitCodeForScripts(): void
    {
        [$exitCode, $output] = $this->execute('env:validate');
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('0 errors, 0 warnings', $output);

        $this->write("APP_NO_DB=true\nAPP_SHRINK=off\nAPP_LOCAEL=pl\n");
        [$exitCode, $output] = $this->execute('env:validate');
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Did you mean APP_LOCALE?', $output);
        self::assertStringContainsString('1 errors, 1 warnings', $output);
    }

    public function testOneVariableIsLookedUpInThePhpFiles(): void
    {
        [$exitCode, $output] = $this->execute('env:validate', 'APP_LOCALE');
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('config/sample.php:3', $output);
        self::assertStringContainsString('sample.locale', $output);

        [$exitCode, $output] = $this->execute('env:validate', 'APP_LOCALES');
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('not read by any PHP file', $output);
        self::assertStringContainsString('Similar: APP_LOCALE', $output);
    }

    public function testJsonOutputIsMachineReadable(): void
    {
        self::assertSame('pl', $this->json('env:get', 'APP_LOCALE')['value']);
        self::assertTrue($this->json('env:set', 'APP_SHRINK', 'true')['changed']);
        self::assertTrue($this->json('env:validate')['valid']);
        self::assertContains('APP_LOCALE', \array_column($this->json('env:list'), 'key'));
    }

    public function testSameProtectionAsForAgents(): void
    {
        $this->write("MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=false\nDB_PASSWORD=hidden-value-1\n");
        $this->expectException(EnvAccessDeniedException::class);
        $this->execute('env:get', 'DB_PASSWORD');
    }

    public function testWrongUsageIsExplained(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Usage: env:set KEY VALUE');
        $this->execute('env:set', 'APP_LOCALE');
    }

    public function testConsoleKnowsCommandsOfModulesSwitchedOnInTheEnvFile(): void
    {
        \mkdir($this->root . '/Atom/Modules/EnvSwitchedModule', 0777, true);
        \file_put_contents($this->root . '/config/modul.php', <<<'PHP'
            <?php
            return ['enabled' => ['EnvSwitchedModule' => ['on' => (bool) env('MODULE_ENV_SWITCHED', false)]]];
            PHP);
        \file_put_contents($this->root . '/Atom/Modules/EnvSwitchedModule/EnvSwitchedModule.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Tests\TempModules;
            use Atom\Atom;
            use Atom\Modules\Contract\AtomModuleInterface;
            use Atom\Terminal\Terminal;

            final class EnvSwitchedModule implements AtomModuleInterface {
                public function getName(): string { return 'EnvSwitchedModule'; }
                public function getVersion(): string { return '1.0.0'; }
                public function dependencies(): array { return []; }
                public function boot(Atom $app): void {}
                public function registerCommands(Terminal $terminal): Terminal {
                    return $terminal->withCommand('switched:hello', static fn(): int => 0);
                }
            }
            PHP);

        self::assertNotContains('switched:hello', Terminal::createConsole($this->root, false)->complete('switched:'));

        $this->write("APP_NO_DB=true\nMODULE_ENV_SWITCHED=true\n");
        self::assertContains('switched:hello', Terminal::createConsole($this->root, false)->complete('switched:'));
    }

    public function testConsoleScriptReturnsTheExitCodeOfTheCommand(): void
    {
        $script = \escapeshellarg(PHP_BINARY) . ' ' . \escapeshellarg(\dirname(__DIR__, 3) . '/atom.php') . ' --no-color ';

        \exec($script . 'types:list', $output, $success);
        \exec($script . 'no:such-command', $output, $failure);

        self::assertSame([0, 1], [$success, $failure]);
    }

    public function testBrokenEnvFileDoesNotBlockTheConsole(): void
    {
        $this->write("APP_NAME=two words\n");
        $terminal = Terminal::createConsole($this->root, false);

        self::assertContains('env:validate', $terminal->complete('env:'));
        self::assertSame(1, $this->execute('env:validate')[0]);
    }

    private function write(string $content): void
    {
        \file_put_contents($this->root . '/.env', $content);
    }

    /**
     * @return array{int, string}
     */
    private function execute(string ...$arguments): array
    {
        $terminal = new Terminal(projectRoot: $this->root, colorsEnabled: false);
        $exitCode = $terminal->run(['atom.php', ...\array_values($arguments)]);

        return [$exitCode, \trim($terminal->getOutputBuffer())];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(string ...$arguments): array
    {
        return (array) \json_decode($this->execute(...[...$arguments, '--json'])[1], true, flags: \JSON_THROW_ON_ERROR);
    }
}
