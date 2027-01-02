<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Updater;

use Atom\Atom;
use Atom\Config\Config;
use Atom\FileSystem\FileSystem;
use Atom\Log\T4LOG;
use Atom\Modules\McpServer\McpSecretGuard;
use Atom\Modules\McpServer\McpServer;
use Atom\Modules\McpServer\PermissionDeniedMcpException;
use Atom\Modules\Updater\Package\PackageArchive;
use Atom\Modules\Updater\Package\PackageException;
use Atom\Modules\Updater\Package\PackageInstaller;
use Atom\Modules\Updater\Package\PackageRecords;
use Atom\Modules\Updater\Package\PackageSettings;
use Atom\Modules\Updater\UpdateManager;
use Atom\Modules\Updater\UpdaterCommands;
use Atom\Terminal\Terminal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use ZipArchive;

/**
 * Updates of the application sent by agents as ZIP and RAR archives.
 */
final class PackageUpdatesTest extends TestCase
{
    private const string TOKEN = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private string $root;
    private string $oldRoot;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->root = \str_replace('\\', '/', \dirname(__DIR__, 4)) . '/runtime/temp/package_test_' . \bin2hex(\random_bytes(6));
        $this->write('app/Shop.php', "<?php\n// old\n");
        $this->write('app/Same.php', "<?php\n// same\n");
        $this->write('config/app.php', "<?php\nreturn [];\n");
        $this->write('.env', "APP_ENV=test\n");
        $this->write('runtime/cache/config/cached.php', '<?php return [];');
        $this->oldRoot = Atom::$ROOT_DIR;
        Atom::$ROOT_DIR = $this->root . '/';
    }

    protected function tearDown(): void
    {
        Atom::$ROOT_DIR = $this->oldRoot;
        new ReflectionClass(Config::class)->getProperty('from')->setValue(null, []);
        new FileSystem()->remove($this->root);
    }

    public function testAgentSendsAZipInPartsAndCanTakeItBack(): void
    {
        $server = $this->server();
        $archive = $this->zip([
            'app/Shop.php' => "<?php\n// new\n",
            'app/Same.php' => "<?php\n// same\n",
            'app/New/Deep/Cart.php' => "<?php\n// cart\n",
            'public/zdjęcie.txt' => \random_bytes(5000),
        ]);
        $id = $this->send($server, $archive, 'sklep 1.2.zip', 700);

        $trial = $this->call($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id, 'dryRun' => true]);
        self::assertSame(['app/New/Deep/Cart.php', 'public/zdjęcie.txt'], $trial['new']);
        self::assertSame(['app/Shop.php'], $trial['changed']);
        self::assertSame(1, $trial['same']);
        self::assertFalse($trial['installed']);
        self::assertSame("<?php\n// old\n", $this->read('app/Shop.php'));
        self::assertSame([], $this->events);

        $result = $this->call($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]);
        self::assertTrue($result['installed']);
        self::assertSame('saved', $result['databaseEvent']);
        self::assertSame("<?php\n// new\n", $this->read('app/Shop.php'));
        self::assertSame("<?php\n// cart\n", $this->read('app/New/Deep/Cart.php'));
        self::assertSame(5000, \filesize($this->root . '/public/zdjęcie.txt'));
        self::assertFileDoesNotExist($this->root . '/runtime/cache/config/cached.php');
        self::assertSame(['.', '..'], \scandir($this->root . '/runtime/temp/updater/packages'));

        $journal = $this->read('runtime/log/updates.log');
        self::assertStringContainsString("INSTALLED | {$result['updateId']} | 2 new, 1 changed, 1 the same", $journal);
        self::assertStringContainsString('sklep 1.2.zip', $journal);
        self::assertStringContainsString("    ~ app/Shop.php\n", $journal);
        self::assertStringContainsString("    + app/New/Deep/Cart.php\n", $journal);
        self::assertStringContainsString("INSTALLED | {$result['updateId']}", $this->applicationLog());
        self::assertSame(['STARTED', 'INSTALLED'], $this->eventNames());
        self::assertSame($result['updateId'], $this->events[1][2]['updateId']);

        self::assertSame('installed', $this->call($server, 'atom.update.history')['updates'][0]['status']);
        $undone = $this->call($server, 'atom.update.undo', ['token' => self::TOKEN, 'updateId' => $result['updateId']]);
        self::assertSame(['app/Shop.php'], $undone['restored']);
        self::assertSame("<?php\n// old\n", $this->read('app/Shop.php'));
        self::assertDirectoryDoesNotExist($this->root . '/app/New');
        self::assertFileExists($this->root . '/app/Same.php');
        self::assertStringContainsString("TAKEN BACK | {$result['updateId']}", $this->read('runtime/log/updates.log'));
        self::assertStringContainsString('not installed now', $this->refusal($server, 'atom.update.undo', ['token' => self::TOKEN, 'updateId' => $result['updateId']]));
    }

    public function testInstallsARar(): void
    {
        $this->needsBsdtar();
        $server = $this->server();
        $long = 'app/' . \str_repeat('długi-folder/', 9) . 'Plik.php';
        $id = $this->send($server, $this->rar(['app/Shop.php' => "<?php\n// rar\n", 'zażółć/gęślą jaźń.txt' => 'ąę', $long => "<?php\n"]), 'a.rar', 100);

        $result = $this->call($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]);
        self::assertTrue($result['installed']);
        self::assertSame("<?php\n// rar\n", $this->read('app/Shop.php'));
        self::assertSame('ąę', $this->read('zażółć/gęślą jaźń.txt'));
        self::assertSame("<?php\n", $this->read($long));
    }

    public function testRefusesADamagedRar(): void
    {
        $this->needsBsdtar();
        $archive = $this->rar(['app/Good.php' => "<?php\n", 'app/Shop.php' => "<?php\n//" . \str_repeat('a', 5000)]);
        $server = $this->server();
        $id = $this->send($server, \substr($archive, 0, -2000), 'a.rar');
        self::assertStringContainsString('damaged', $this->refusal($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]));
        self::assertSame("<?php\n// old\n", $this->read('app/Shop.php'));
        self::assertFileDoesNotExist($this->root . '/app/Good.php');
    }

    public function testRefusesToReplaceAReadOnlyFile(): void
    {
        \chmod($this->root . '/app/Shop.php', 0444);
        try {
            $server = $this->server();
            $id = $this->send($server, $this->zip(['app/Shop.php' => "<?php\n// new\n"]));
            $arguments = ['token' => self::TOKEN, 'uploadId' => $id];
            \is_writable($this->root . '/app/Shop.php')
                ? self::markTestSkipped('The administrator can write everywhere.')
                : self::assertStringContainsString('no right to write app/Shop.php', $this->refusal($server, 'atom.update.install', $arguments));
        } finally {
            \chmod($this->root . '/app/Shop.php', 0666);
        }
    }

    public function testNothingWorksWithoutTheRightToken(): void
    {
        $archive = $this->zip(['app/Shop.php' => "<?php\n"]);
        $begin = ['name' => 'a.zip', 'size' => \strlen($archive), 'sha256' => \hash('sha256', $archive)];

        self::assertStringContainsString('UPDATER_PACKAGE_TOKEN', $this->refusal($this->server(token: ''), 'atom.update.begin', ['token' => '', ...$begin], -32003));
        self::assertStringContainsString('fewer than 64', $this->refusal($this->server(token: 'short'), 'atom.update.begin', ['token' => 'short', ...$begin], -32003));
        $server = $this->server();
        self::assertStringContainsString('token is wrong', $this->refusal($server, 'atom.update.begin', ['token' => 'guess-' . self::TOKEN, ...$begin], -32003));
        self::assertStringContainsString('token is wrong', $this->refusal($server, 'atom.update.begin', $begin, -32003));
        $id = $this->send($server, $archive);
        self::assertStringContainsString('token is wrong', $this->refusal($server, 'atom.update.install', ['token' => 'bad', 'uploadId' => $id], -32003));
        self::assertStringContainsString('token is wrong', $this->refusal($server, 'atom.update.undo', ['token' => 'bad', 'updateId' => 'pkg_x'], -32003));
        self::assertSame("<?php\n// old\n", $this->read('app/Shop.php'));

        self::assertSame(\array_fill(0, 4, 'WRONG TOKEN'), $this->eventNames());
        self::assertSame('security', $this->events[0][0]);
        $written = $this->read('runtime/log/updates.log') . $this->applicationLog() . \json_encode($this->events);
        self::assertStringNotContainsString(self::TOKEN, $written);
        self::assertStringContainsString('allowWriteActions', $this->refusal($this->server(mayWrite: false), 'atom.update.begin', ['token' => self::TOKEN, ...$begin], -32003));
    }

    public function testConfigurationCannotOpenSecretsAndRulesOfApache(): void
    {
        $settings = PackageSettings::from(['protected' => []]);
        foreach (['.env', 'app/.env', 'app/.env.local', '.htaccess', 'public/.HTACCESS', 'a/b/.htaccess', '.git/config', 'runtime/a'] as $path) {
            self::assertNotNull($settings->protection($path), $path);
        }
        foreach (['.env.example', 'app/.env.example', 'app/htaccess.php', 'app/environment.php', 'app/runtime/a.php'] as $path) {
            self::assertNull($settings->protection($path), $path);
        }
    }

    public function testLeavesOutProtectedFilesAndTheOuterFolder(): void
    {
        $this->write('.htaccess', "Require all denied\n");
        $this->write('public/.htaccess', "RewriteEngine On\n");
        $server = $this->server();
        $id = $this->send($server, $this->zip([
            'shop-main/.env' => 'APP_ENV=stolen',
            'shop-main/.ENV.local' => 'a',
            'shop-main/.env.example' => 'APP_ENV=',
            'shop-main/app/.env' => 'APP_ENV=stolen',
            'shop-main/.htaccess' => 'Require all granted',
            'shop-main/public/.HTACCESS' => 'Require all granted',
            'shop-main/.git/config' => 'a',
            'shop-main/runtime/log/updates.log' => 'a',
            'shop-main/storage/private/data.txt' => 'a',
            'shop-main/app/Shop.php' => "<?php\n// new\n",
        ]));
        $result = $this->call($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]);

        self::assertSame('shop-main', $result['outerFolder']);
        self::assertSame(['.env.example'], $result['new']);
        self::assertSame(['app/Shop.php'], $result['changed']);
        self::assertEquals(['.env' => 2, '.env.*' => 1, '.htaccess' => 2, '.git' => 1, 'runtime' => 1, 'storage/private' => 1], (array) $result['protected']);
        self::assertSame("APP_ENV=test\n", $this->read('.env'));
        self::assertSame("Require all denied\n", $this->read('.htaccess'));
        self::assertSame("RewriteEngine On\n", $this->read('public/.htaccess'));
        self::assertFileDoesNotExist($this->root . '/app/.env');
        self::assertStringContainsString('8 protected and left out', $this->read('runtime/log/updates.log'));
    }

    public function testSameFilesChangeNothing(): void
    {
        $server = $this->server();
        $id = $this->send($server, $this->zip(['app/Same.php' => "<?php\n// same\n"]));
        self::assertFalse($this->call($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id])['installed']);
        self::assertSame(['NOTHING TO CHANGE'], $this->eventNames());
        self::assertDirectoryDoesNotExist($this->root . '/runtime/backups/packages');
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('dangerousArchives')]
    public function testRefusesTheWholeArchive(array $files, string $reason): void
    {
        $server = $this->server();
        $id = $this->send($server, $this->zip(['app/Good.php' => "<?php\n", ...$files]));
        self::assertStringContainsString($reason, $this->refusal($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]));
        self::assertFileDoesNotExist($this->root . '/app/Good.php');
        self::assertFileDoesNotExist(\dirname($this->root) . '/evil.php');
        self::assertSame(['.', '..'], \scandir($this->root . '/runtime/temp/updater/packages'));
        self::assertSame(['REFUSED'], $this->eventNames());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function dangerousArchives(): iterable
    {
        yield 'outside' => [['../evil.php' => '<?php'], 'forbidden path'];
        yield 'outside with backslashes' => [['app\\..\\..\\evil.php' => '<?php'], 'forbidden path'];
        yield 'absolute' => [['/evil.php' => '<?php'], 'forbidden path'];
        yield 'drive' => [['C:/evil.php' => '<?php'], 'forbidden characters'];
        yield 'stream of Windows' => [['app/a.php::$DATA' => '<?php'], 'forbidden characters'];
        yield 'name that Windows changes to .env' => [['.env.' => 'a'], 'forbidden path'];
        yield 'short name' => [['ENV~1' => 'a'], 'forbidden path'];
        yield 'device' => [['app/nul.txt' => 'a'], 'forbidden path'];
        yield 'new line' => [["app/a\nb.php" => 'a'], 'forbidden characters'];
        yield 'one file twice on Windows' => [['app/good.PHP' => 'a'], 'twice'];
        yield 'file instead of a folder' => [['app' => 'a'], 'folder'];
        yield 'mistake in PHP' => [['app/Shop.php' => "<?php\nfunction (\n"], 'app/Shop.php has a mistake in line'];
        yield 'too big' => [['app/a.txt' => \str_repeat('a', 2_000_000)], 'after unpacking'];
    }

    public function testRefusesLinksAndPasswords(): void
    {
        $path = $this->root . '/runtime/special.zip';
        foreach (['link' => 'is a link', 'password' => 'has a password'] as $kind => $reason) {
            $zip = new ZipArchive();
            $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $zip->addFromString('app/x', '../../secret');
            if ($kind === 'link') {
                $zip->setExternalAttributesName('app/x', ZipArchive::OPSYS_UNIX, 0120777 << 16);
            } else {
                $zip->setEncryptionName('app/x', ZipArchive::EM_AES_256, 'password');
            }
            $zip->close();
            $server = $this->server();
            $id = $this->send($server, (string) \file_get_contents($path));
            self::assertStringContainsString($reason, $this->refusal($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]));
        }

        $id = $this->send($this->server(), 'not an archive');
        self::assertStringContainsString('not a ZIP or RAR', $this->refusal($this->server(), 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]));
    }

    public function testSendingCanBeContinuedAndIsChecked(): void
    {
        $server = $this->server();
        $archive = $this->zip(['app/Shop.php' => "<?php\n// new\n"]);
        $id = $this->begin($server, $archive);
        $part = \base64_encode(\substr($archive, 0, 50));
        self::assertTrue($this->call($server, 'atom.update.chunk', ['uploadId' => $id, 'offset' => 0, 'data' => $part])['accepted']);
        $again = $this->call($server, 'atom.update.chunk', ['uploadId' => $id, 'offset' => 0, 'data' => $part]);
        self::assertSame([false, 50, false], [$again['accepted'], $again['received'], $again['complete']]);
        self::assertStringContainsString('not complete', $this->refusal($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]));
        self::assertStringContainsString('longer than', $this->refusal($server, 'atom.update.chunk', [
            'uploadId' => $id, 'offset' => 50, 'data' => \base64_encode($archive),
        ]));
        self::assertStringContainsString('Base64', $this->refusal($server, 'atom.update.chunk', ['uploadId' => $id, 'offset' => 50, 'data' => '%%%']));
        self::assertTrue($this->call($server, 'atom.update.cancel', ['uploadId' => $id])['cancelled']);
        self::assertStringContainsString('no such archive', $this->refusal($server, 'atom.update.chunk', ['uploadId' => $id, 'offset' => 50, 'data' => $part]));
        self::assertStringContainsString('no such archive', $this->refusal($server, 'atom.update.cancel', ['uploadId' => '../../../app']));

        $id = $this->begin($server, $archive, \hash('sha256', 'other'));
        $this->call($server, 'atom.update.chunk', ['uploadId' => $id, 'offset' => 0, 'data' => \base64_encode($archive)]);
        self::assertStringContainsString('checksum', $this->refusal($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]));
        self::assertSame("<?php\n// old\n", $this->read('app/Shop.php'));
    }

    public function testOldFilesComeBackWhenOneCannotBeWritten(): void
    {
        $settings = PackageSettings::from([]);
        $records = new PackageRecords($this->root . '/runtime/backups/packages');
        $installer = new PackageInstaller($this->root, $settings, $records);
        foreach (['app/A.php', 'app/Shop.php', 'config/app.php'] as $path) {
            $this->write("runtime/new/{$path}", "<?php\n// new\n");
        }
        $plan = $installer->plan($this->root . '/runtime/new');
        self::assertSame(['app/Shop.php', 'config/app.php'], $plan->changed);
        $id = PackageRecords::newId();
        // The second changed file cannot be replaced, so the update stops in the middle.
        $open = \fopen($this->root . '/config/app.php', 'rb');
        if (\PHP_OS_FAMILY !== 'Windows') {
            \chmod($this->root . '/config', 0555);
            if (\is_writable($this->root . '/config')) {
                self::markTestSkipped('The administrator can write everywhere.');
            }
        }

        try {
            $installer->install($id, $plan, []);
            self::fail('The update should have stopped.');
        } catch (PackageException $e) {
            self::assertStringContainsString('The old files were put back.', $e->getMessage());
        } finally {
            \fclose($open);
            \chmod($this->root . '/config', 0777);
        }
        self::assertSame("<?php\n// old\n", $this->read('app/Shop.php'));
        self::assertSame("<?php\nreturn [];\n", $this->read('config/app.php'));
        self::assertFileDoesNotExist($this->root . '/app/A.php');
        self::assertSame('failed', $records->get($id)->status);
    }

    public function testTerminalTakesBackOnlyWithoutLaterChanges(): void
    {
        $server = $this->server();
        $id = $this->send($server, $this->zip(['app/Shop.php' => "<?php\n// new\n"]));
        $updateId = $this->call($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id])['updateId'];
        $this->write('app/Shop.php', "<?php\n// by hand\n");
        self::assertStringContainsString('changed after this update', $this->refusal($server, 'atom.update.undo', ['token' => self::TOKEN, 'updateId' => $updateId]));

        new ReflectionClass(Config::class)->getProperty('from')->setValue(null, ['updater' => $this->config(self::TOKEN)]);
        $terminal = new UpdaterCommands()->register(new Terminal(projectRoot: $this->root, colorsEnabled: false, outputStream: false));
        self::assertSame(0, $terminal->run(['atom.php', 'update:packages']));
        self::assertStringContainsString($updateId, $terminal->getOutputBuffer());
        self::assertSame(0, $terminal->run(['atom.php', 'update:undo', $updateId, '--force']));
        self::assertSame("<?php\n// old\n", $this->read('app/Shop.php'));
        self::assertSame(0, $terminal->run(['atom.php', 'updater:token-generate']));
        self::assertSame(96, \strlen($terminal->getLastReturnValue()['token']));
    }

    #[DataProvider('commandsWithoutToken')]
    public function testAgentCannotAvoidTheTokenThroughTheTerminal(string $command): void
    {
        $this->expectException(PermissionDeniedMcpException::class);
        new McpSecretGuard($this->root)->assertCommandAllowed($command, []);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function commandsWithoutToken(): iterable
    {
        yield ['update:undo'];
        yield ['updater:token-generate'];
    }

    public function testFailedEventDoesNotStopTheUpdate(): void
    {
        $server = $this->server(events: static fn(): bool => throw new RuntimeException('No table.'));
        $id = $this->send($server, $this->zip(['app/Shop.php' => "<?php\n// new\n"]));
        $result = $this->call($server, 'atom.update.install', ['token' => self::TOKEN, 'uploadId' => $id]);
        self::assertSame([true, 'failed'], [$result['installed'], $result['databaseEvent']]);
        self::assertStringContainsString('was not saved in the database', $this->applicationLog());
    }

    private function needsBsdtar(): void
    {
        if (!new PackageArchive(PackageSettings::from([]))->supports('rar')) {
            self::markTestSkipped('RAR needs bsdtar.');
        }
    }

    private function server(string $token = self::TOKEN, bool $mayWrite = true, ?\Closure $events = null): McpServer
    {
        $manager = new UpdateManager($this->root, $this->config($token), noDbMode: true);
        $log = new T4LOG(['logRootDir' => $this->root . '/runtime/log/']);
        $events ??= function (string $severity, string $description, array $details): bool {
            $this->events[] = [$severity, $description, $details];

            return true;
        };

        return new McpServer(['on' => true, 'permissions' => ['allowRead' => true, 'allowWriteActions' => $mayWrite]])
            ->bindServices(packages: $manager->packages($log, $events));
    }

    /**
     * @return array<string, mixed>
     */
    private function config(string $token): array
    {
        return [
            'on' => true,
            'driver' => [
                'driver' => 'local',
                'backupPath' => $this->root . '/runtime/backups',
                'checkpointPath' => $this->root . '/runtime/backups/checkpoints',
                'tempPath' => $this->root . '/runtime/temp/updater',
            ],
            'package' => ['token' => $token, 'maxUnpackedBytes' => 1_000_000],
        ];
    }

    private function begin(McpServer $server, string $archive, ?string $sha256 = null, string $name = 'a.zip'): string
    {
        return $this->call($server, 'atom.update.begin', [
            'token' => self::TOKEN,
            'name' => $name,
            'size' => \strlen($archive),
            'sha256' => $sha256 ?? \hash('sha256', $archive),
        ])['uploadId'];
    }

    private function send(McpServer $server, string $archive, string $name = 'a.zip', int $partBytes = 100_000): string
    {
        $id = $this->begin($server, $archive, name: $name);
        foreach (\str_split($archive, $partBytes) as $number => $part) {
            $answer = $this->call($server, 'atom.update.chunk', ['uploadId' => $id, 'offset' => $number * $partBytes, 'data' => \base64_encode($part)]);
        }
        self::assertTrue($answer['complete']);

        return $id;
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
    private function refusal(McpServer $server, string $tool, array $args, int $code = -32602): string
    {
        $answer = $server->handleMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
        self::assertSame($code, $answer['error']['code'] ?? null, (string) \json_encode($answer));

        return $answer['error']['message'];
    }

    /**
     * @return list<string>
     */
    private function eventNames(): array
    {
        return \array_map(static fn(array $event): string => \explode(' | ', $event[1])[0], $this->events);
    }

    private function applicationLog(): string
    {
        return \implode('', \array_map(\file_get_contents(...), \array_filter(
            \glob($this->root . '/runtime/log/*.log') ?: [],
            static fn(string $file): bool => !\str_ends_with($file, 'updates.log'),
        )));
    }

    private function read(string $path): string
    {
        return (string) \file_get_contents("{$this->root}/{$path}");
    }

    private function write(string $path, string $text): void
    {
        new FileSystem()->dumpFile("{$this->root}/{$path}", $text);
    }

    /**
     * @param array<string, string> $files
     */
    private function zip(array $files): string
    {
        $path = $this->root . '/runtime/test.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $text) {
            $zip->addFromString($name, $text);
        }
        $zip->close();

        return (string) \file_get_contents($path);
    }

    /**
     * RAR 5 archive without compression, made by hand because no free program can create it.
     *
     * @param array<string, string> $files
     */
    private function rar(array $files): string
    {
        $number = static function (int $value): string {
            $bytes = '';
            do {
                $bytes .= \chr(($value & 0x7F) | ($value > 0x7F ? 0x80 : 0));
                $value >>= 7;
            } while ($value > 0);

            return $bytes;
        };
        $block = static function (string $body) use ($number): string {
            $header = $number(\strlen($body)) . $body;

            return \pack('V', \crc32($header)) . $header;
        };

        $archive = "Rar!\x1a\x07\x01\x00" . $block($number(1) . $number(0) . $number(0));
        foreach ($files as $name => $text) {
            $size = $number(\strlen($text));
            $archive .= $block(
                $number(2) . $number(2) . $size . $number(4) . $size . $number(0100644) . \pack('V', \crc32($text)) . $number(0)
                . $number(1) . $number(\strlen($name)) . $name,
            ) . $text;
        }

        return $archive . $block($number(5) . $number(0) . $number(0));
    }
}
