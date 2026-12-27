<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\FileSystem\FileSystem;
use Atom\HttpFoundation\ErrorPageInterface;
use Atom\Log\T4LOG;
use Atom\Modules\Contract\PageModuleInterface;
use Atom\Modules\ErrorDebugger\ErrorDebugger;
use Atom\Modules\Exception\MissingRequiredModuleException;
use Atom\Modules\Modul;
use Atom\Terminal\Terminal;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ModulTest extends TestCase
{
    private string $tempDir;
    private T4LOG $logger;
    private FileSystem $filesystem;

    protected function setUp(): void
    {
        $this->tempDir = \dirname(__DIR__, 3) . '/runtime/temp/modul_test_' . \uniqid();
        $logDir = $this->tempDir . '/logs/';
        \mkdir($logDir, 0777, true);

        $this->logger = new T4LOG(['logRootDir' => $logDir]);
        $this->filesystem = new FileSystem();
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->tempDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $p = $file->getPathname();
                $file->isDir() ? \rmdir($p) : \unlink($p);
            }
            \rmdir($this->tempDir);
        }
    }

    public function testLoadsConfiguredBuiltInModules(): void
    {
        $config = [
            'enabled' => [
                'NameGenerator' => ['on' => true],
                'ErrorDebugger' => ['on' => true],
            ],
            'required' => ['NameGenerator'],
        ];

        $modul = new Modul($config, $this->filesystem, $this->logger);

        self::assertTrue($modul->has('NameGenerator'));
        self::assertInstanceOf(ErrorDebugger::class, $modul->find(ErrorPageInterface::class));
        self::assertNull($modul->find(PageModuleInterface::class));
        self::assertTrue($modul->has('ErrorDebugger'));
        self::assertInstanceOf(ErrorDebugger::class, $modul->get('ErrorDebugger'));

        $terminal = $modul->registerTerminalCommands(new Terminal());
        self::assertContains('debug:preview', $terminal->getRegisteredCommands());
    }

    public function testThrowsEnglishMessageWhenRequiredModuleIsDisabled(): void
    {
        $config = [
            'enabled' => [
                'NameGenerator' => ['on' => false],
                'ErrorDebugger' => ['on' => true],
            ],
            'required' => ['NameGenerator'],
        ];

        $this->expectException(MissingRequiredModuleException::class);
        $this->expectExceptionMessage("Required Atom module 'NameGenerator' is disabled or not enabled in configuration.");

        new Modul($config, $this->filesystem, $this->logger);
    }

    public function testGivesOptionsToTheConstructorOfAModule(): void
    {
        $modsDir = $this->tempDir . '/Modules';
        \mkdir($modsDir . '/WithOptions', 0777, true);
        \file_put_contents($modsDir . '/WithOptions/WithOptions.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace Tests\TempModules;

final readonly class WithOptions {
    /** @param array<string, mixed> $options */
    public function __construct(public array $options = []) {}
}
PHP);

        $modul = new Modul(
            ['enabled' => ['WithOptions' => ['on' => true]], 'options' => ['WithOptions' => ['prefix' => 'atom_']]],
            $this->filesystem,
            $this->logger,
            $modsDir,
        );

        self::assertSame('atom_', $modul->get('WithOptions')?->options['prefix'] ?? null);
    }

    public function testThrowsEnglishMessageWhenModuleDependencyIsMissing(): void
    {
        $modsDir = $this->tempDir . '/Modules';
        \mkdir($modsDir . '/ChildMod', 0777, true);

        $childCode = <<<'PHP'
<?php
declare(strict_types=1);
namespace Tests\TempModules;
use Atom\Atom;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Terminal\Terminal;

final class ChildMod implements AtomModuleInterface {
    public function getName(): string { return 'ChildMod'; }
    public function getVersion(): string { return '1.0.0'; }
    public function dependencies(): array { return ['ParentMod']; }
    public function boot(Atom $app): void {}
    public function registerCommands(Terminal $terminal): Terminal { return $terminal; }
}
PHP;
        \file_put_contents($modsDir . '/ChildMod/ChildMod.php', $childCode);

        $this->expectException(MissingRequiredModuleException::class);
        $this->expectExceptionMessage("Module 'ChildMod' requires module 'ParentMod', which is currently disabled or not enabled in configuration.");

        new Modul(
            ['enabled' => ['ChildMod' => ['on' => true]]],
            $this->filesystem,
            $this->logger,
            $modsDir,
        );
    }
}
