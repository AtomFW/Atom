<?php

declare(strict_types=1);

namespace Tests\Atom\Terminal;

use Atom\Modules\NameGenerator\Name;
use Atom\Modules\Shrink\Shrink;
use Atom\Terminal\Terminal;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class TerminalTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = \dirname(__DIR__, 3) . '/runtime/temp/terminal_test_' . \uniqid();
        \mkdir($this->tempDir, 0777, true);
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

    private function terminalWithMinify(): Terminal
    {
        return new Shrink()->registerCommands(new Terminal(projectRoot: $this->tempDir, colorsEnabled: false));
    }

    public function testServerIdIsConstantUntilItIsRenewed(): void
    {
        $previous = $_ENV['APP_SERVER_UUID'] ?? null;
        unset($_ENV['APP_SERVER_UUID']);
        $terminal = new Terminal(projectRoot: $this->tempDir, colorsEnabled: false);
        $uuid = static function (string ...$options) use ($terminal): string {
            self::assertSame(0, $terminal->run(['atom.php', 'server:id', '--json', ...$options]));

            return $terminal->getLastReturnValue()['uuid'];
        };

        try {
            $first = $uuid();
            self::assertSame($first, $uuid());
            self::assertStringContainsString($first, $terminal->getOutputBuffer());
            $second = $uuid('--renew');
            self::assertNotSame($first, $second);
            self::assertSame($second, $uuid());

            $_ENV['APP_SERVER_UUID'] = '01a0b0c0-d0e0-7f00-8a10-203040506070';
            self::assertSame('01a0b0c0-d0e0-7f00-8a10-203040506070', $uuid());
            self::assertSame(1, $terminal->run(['atom.php', 'server:id', '--renew']), 'the UUID from .env is not changed here');
        } finally {
            unset($_ENV['APP_SERVER_UUID']);
            if ($previous !== null) {
                $_ENV['APP_SERVER_UUID'] = $previous;
            }
        }
    }

    public function testMinifyKeepsFilesOfTheSameNameApart(): void
    {
        foreach (['css/global/main.css' => 'body { margin: 0; }', 'css/admin/main.css' => 'nav { margin: 1px; }', 'js/app/main.js' => 'let a = 1;'] as $file => $content) {
            \mkdir(\dirname("{$this->tempDir}/resources/{$file}"), 0777, true);
            \file_put_contents("{$this->tempDir}/resources/{$file}", $content);
        }
        $assets = $this->tempDir . '/storage/assets';

        self::assertSame(0, $this->terminalWithMinify()->run(['atom.php', 'minify']));
        self::assertSame('body{margin:0}', \file_get_contents($assets . '/css/global/main.min.css'));
        self::assertSame('nav{margin:1px}', \file_get_contents($assets . '/css/admin/main.min.css'));
        self::assertSame('let a=1', \file_get_contents($assets . '/js/app/main.min.js'));

        self::assertSame(0, $this->terminalWithMinify()->run(['atom.php', 'minify', '--single']));
        $single = (string) \file_get_contents($assets . '/css/global/main.min.css');
        self::assertStringContainsString('body{margin:0}', $single);
        self::assertStringContainsString('nav{margin:1px}', $single);
        self::assertSame('let a=1', \file_get_contents($assets . '/js/global/main.min.js'));
    }

    public function testServeStartsTheApplicationWithItsRoutes(): void
    {
        \mkdir($this->tempDir . '/public');
        \file_put_contents($this->tempDir . '/public/index.php', '<?php throw new \DomainException("entry file");');
        $options = new \ReflectionClass(\Atom\Atom::class)->getProperty('insteadOfRun');

        try {
            new Terminal(projectRoot: $this->tempDir, colorsEnabled: false)->run(['atom.php', 'serve', '--port=9555']);
            self::fail('The entry file of the application was not used.');
        } catch (\DomainException $e) {
            self::assertSame('entry file', $e->getMessage());
            self::assertSame(['port' => 9555], new \ReflectionFunction($options->getValue())->getClosureUsedVariables()['options']);
        } finally {
            $options->setValue(null, null);
        }
    }

    public function testRouteReviewFindsForgottenRoutes(): void
    {
        \mkdir($this->tempDir . '/public');
        $write = fn(string $routes): int|false => \file_put_contents($this->tempDir . '/public/index.php', <<<PHP
            <?php
            \$app = new \ReflectionClass(\Atom\Atom::class)->newInstanceWithoutConstructor();
            \$app->router = new \Atom\Router(\Atom\HttpFoundation\Request::create(), \Atom\HttpFoundation\Response::createIsolated());
            {$routes}
            \$app->run();
            PHP);
        $run = function (string ...$options): array {
            $terminal = new Terminal(projectRoot: $this->tempDir, colorsEnabled: false);

            return [$terminal->run(['atom.php', 'route:review', ...$options]), $terminal->getOutputBuffer()];
        };

        $write("\$app->router->get('/forgotten', static fn(): string => ''); \$app->router->post('/safe', static fn(): string => '', ['permission' => 'a.b']);");
        [$code, $output] = $run();
        self::assertSame(1, $code);
        self::assertStringContainsString('/forgotten', $output);
        self::assertStringNotContainsString('/safe', $output);

        $write("\$app->router->get('/open', static fn(): string => '', ['public' => true]); \$app->router->post('/safe', static fn(): string => '', ['permission' => 'a.b']);");
        [$code, $output] = $run('--all');
        self::assertSame(0, $code);
        self::assertStringContainsString('nothing, public', $output);
        self::assertStringContainsString('a.b', $output);
    }

    public function testViewCheckFindsMistakesInTemplates(): void
    {
        $directory = $this->tempDir . '/resources/Views/shop';
        \mkdir($directory, recursive: true);
        $run = function (string ...$options): array {
            $terminal = new Terminal(projectRoot: $this->tempDir, colorsEnabled: false);

            return [$terminal->run(['atom.php', 'view:check', ...$options]), $terminal->getOutputBuffer()];
        };
        \file_put_contents("{$directory}/good.runner.php", '@if ($a){{name}}@endif');
        \file_put_contents("{$directory}/plain.php", '@if');
        [$code, $output] = $run();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Templates without mistakes: 1.', $output);

        \file_put_contents("{$directory}/open.runner.php", "\n@foreach (\$a as \$b)");
        \file_put_contents("{$directory}/unsafe.runner.php", '<script>{{name}}</script>');
        \file_put_contents("{$directory}/own.runner.php", '@premium a @else b @endpremium');
        [$code, $output] = $run();
        self::assertSame(1, $code);
        self::assertStringContainsString('@foreach has no @endforeach', $output);
        self::assertStringContainsString('on line 2', $output);
        self::assertStringContainsString('{{js:name}}', $output);
        self::assertStringContainsString('3 of 4 templates have a mistake.', $output);

        \mkdir($this->tempDir . '/public');
        \file_put_contents($this->tempDir . '/public/index.php', <<<'PHP'
            <?php
            $app = new \ReflectionClass(\Atom\Atom::class)->newInstanceWithoutConstructor();
            $app->runner = new \Atom\Runner\Runner()->if('premium', static fn(): bool => true);
            $app->run();
            PHP);
        self::assertStringContainsString('2 of 4 templates have a mistake.', $run('--app')[1], 'The application adds @premium.');
    }

    public function testBannerContainsLogoVersionTsrStatusAndAuthor(): void
    {
        $terminal = new Terminal(colorsEnabled: false);
        $exitCode = $terminal->run(['atom.php', 'version']);

        self::assertSame(0, $exitCode);
        $output = $terminal->getOutputBuffer();
        self::assertStringContainsString('ATOM TERMINAL', $output);
        self::assertStringContainsString('Version:', $output);
        self::assertStringContainsString('TSR / ZTS:', $output);
        self::assertStringContainsString('Author:', $output);
        self::assertStringContainsString('Timonix', $output);
    }

    public function testAnsiStylingAndCustomCommandCompatibility(): void
    {
        $colored = new Terminal(colorsEnabled: true);
        self::assertStringContainsString("\033[", $colored->style('Hello', 'bold', 'cyan'));

        $plain = $colored->withColors(false)->withCommand(
            'ping',
            static fn(array $args): int => $args === ['ok'] ? 0 : 2,
            'Ping check'
        );

        self::assertSame('Hello', $plain->style('Hello', 'bold', 'cyan'));
        self::assertSame(0, $plain->run(['atom.php', 'ping', 'ok']));
    }

    public function testAutocompleteAndFuzzyCommandSuggestions(): void
    {
        $terminal = $this->terminalWithMinify();

        $modCompletions = $terminal->complete('module:');
        self::assertContains('module:list', $modCompletions);
        self::assertContains('module:migrate', $modCompletions);
        self::assertContains('module:downgrade', $modCompletions);

        $classCompletions = $terminal->complete('call Atom\\Filter\\TypeCaster::');
        self::assertContains('Atom\\Filter\\TypeCaster::supportedTypes', $classCompletions);

        $pwshScript = $terminal->generateCompletionScript('pwsh');
        self::assertStringContainsString('Register-ArgumentCompleter', $pwshScript);

        $suggestions = $terminal->suggestCommands('minfy');
        self::assertContains('minify', $suggestions);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown terminal command: 'minfy'. Did you mean:");
        $terminal->run(['atom.php', 'minfy']);
    }

    public function testCallCommandInvokesStaticAndInstanceAtomClassesAndReturnsData(): void
    {
        $terminal = new Terminal(colorsEnabled: false);

        $codeStatic = $terminal->run(['atom.php', 'call', 'Filter\\TypeCaster::supportedTypes']);
        self::assertSame(0, $codeStatic);
        $types = $terminal->getLastReturnValue();
        self::assertIsArray($types);
        self::assertContains('money', $types);

        $codeInstance = $terminal->run(['atom.php', 'call', Name::class . '::generate', '12', 'tok_']);
        self::assertSame(0, $codeInstance);
        $token = $terminal->getLastReturnValue();
        self::assertIsString($token);
        self::assertStringStartsWith('tok_', $token);
        self::assertSame(16, \strlen($token));
    }

    public function testCallCommandRejectsClassesOutsideAtomNamespace(): void
    {
        $terminal = new Terminal(colorsEnabled: false);

        $this->expectException(InvalidArgumentException::class);
        $terminal->invokeAtomClass('\\DateTimeImmutable', 'getLastErrors');
    }

    public function testMinifyCommandMinifiesCssAndJsWithProgressBar(): void
    {
        $srcCss = $this->tempDir . '/src_css';
        $srcJs = $this->tempDir . '/src_js';
        $outCss = $this->tempDir . '/out_css';
        $outJs = $this->tempDir . '/out_js';
        \mkdir($srcCss, 0777, true);
        \mkdir($srcJs, 0777, true);

        \file_put_contents($srcCss . '/theme.css', "body {\n    color: #ffffff;\n}\n");
        \file_put_contents($srcJs . '/app.js', "function greet() {\n    return 42;\n}\n");

        $terminal = $this->terminalWithMinify();
        $code = $terminal->run([
            'atom.php',
            'minify',
            "--css={$srcCss}",
            "--js={$srcJs}",
            "--out-css={$outCss}",
            "--out-js={$outJs}",
        ]);

        self::assertSame(0, $code);
        self::assertFileExists($outCss . '/theme.min.css');
        self::assertFileExists($outJs . '/app.min.js');
        self::assertStringContainsString('Minified 1 CSS and 1 JS file(s).', $terminal->getOutputBuffer());
    }

    public function testModuleMigrateAndDowngradeCommandsExecuteViaTerminal(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $terminal = (new Terminal(colorsEnabled: false))->withPdo($pdo);

        self::assertSame(0, $terminal->run(['atom.php', 'module:migrate', 'ErrorDebugger']));
        self::assertSame(['ErrorDebugger:ed0001_create_error_debugger_snapshots'], $terminal->getLastReturnValue());

        self::assertSame(0, $terminal->run(['atom.php', 'module:downgrade', 'ErrorDebugger', '--steps=1']));
        self::assertSame(['ErrorDebugger:ed0001_create_error_debugger_snapshots'], $terminal->getLastReturnValue());
    }

    public function testManualMigrateAndMigrateStatusCommandsExecuteCoreAndModulesCollisionFree(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $terminal = (new Terminal(colorsEnabled: false))->withPdo($pdo);

        self::assertSame(0, $terminal->run(['atom.php', 'migrate', '--all-modules', '--json']));
        $jsonOut = \trim($terminal->getOutputBuffer());
        self::assertTrue(\json_validate($jsonOut));

        /** @var array{applied: list<string>, core: list<string>, modules: list<string>, app: list<string>} $payload */
        $payload = \json_decode($jsonOut, true);
        self::assertCount(4, $payload['core']);
        self::assertCount(34, $payload['modules']);
        self::assertContains('at0012_insert_allowed_values', $payload['core']);
        self::assertContains('UserAuth:ua0003_insert_users', $payload['modules']);

        // Second manual run applies 0 migrations idempotently
        $terminal->clearOutputBuffer();
        self::assertSame(0, $terminal->run(['atom.php', 'migrate', '--all-modules', '--json']));
        /** @var array{applied: list<string>} $secondPayload */
        $secondPayload = \json_decode(\trim($terminal->getOutputBuffer()), true);
        self::assertSame([], $secondPayload['applied']);

        // migrate:status reports all core and module migrations as applied
        $terminal->clearOutputBuffer();
        self::assertSame(0, $terminal->run(['atom.php', 'migrate:status', '--json']));
        /** @var list<array{scope: string, migration: string, applied: bool}> $statusList */
        $statusList = \json_decode(\trim($terminal->getOutputBuffer()), true);
        self::assertNotEmpty($statusList);
        self::assertTrue(\array_all($statusList, static fn(array $row): bool => $row['applied'] === true));
    }
}
