<?php

declare(strict_types=1);

namespace Tests\Atom\Terminal;

use Atom\Security\LocalSalt;
use Atom\Terminal\Terminal;
use FilesystemIterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * `salt:save` moves drawn salts to `.env` and never replaces a value that is already used.
 */
final class SaltSaveCommandTest extends TestCase
{
    private string $root;

    #[Override]
    protected function setUp(): void
    {
        $this->root = \strtr(\sys_get_temp_dir(), '\\', '/') . '/atom_salt_save_' . \bin2hex(\random_bytes(5));
        \mkdir($this->root . '/config', recursive: true);
    }

    #[Override]
    protected function tearDown(): void
    {
        \putenv('LOG_AGENT_SALT');
        $found = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($found as $path => $file) {
            $file->isDir() ? \rmdir($path) : \unlink($path);
        }
        \rmdir($this->root);
    }

    public function testWritesTheValuesAlreadyInUse(): void
    {
        $log = (string) LocalSalt::saved(LocalSalt::AGENT_LOG, $this->root);
        $fingerprint = (string) LocalSalt::saved(LocalSalt::FINGERPRINT, $this->root);
        $saltsBefore = $this->read('runtime/state/salts.json');
        \mkdir($this->root . '/runtime/cache/config', recursive: true);
        \file_put_contents($this->root . '/runtime/cache/config/app.php', '<?php return [];');
        $this->env("# Mine\r\nAPP_NAME='Two words' # note\r\nLOG_AGENT_SALT=\r\n\r\nDB_PASSWORD=\"a\\\$b\"\r\n");

        [$exitCode, $output] = $this->save();

        self::assertSame(0, $exitCode);
        self::assertSame(
            "# Mine\r\nAPP_NAME='Two words' # note\r\nLOG_AGENT_SALT={$log}\r\n\r\nDB_PASSWORD=\"a\\\$b\"\r\nSECURITY_FINGERPRINT_SALT={$fingerprint}\r\n",
            $this->read('.env'),
        );
        self::assertSame($saltsBefore, $this->read('runtime/state/salts.json'), 'Running processes still read this file.');
        self::assertFileDoesNotExist($this->root . '/runtime/cache/config/app.php');
        foreach ([$output, $this->read('runtime/log/env_changes.log')] as $visible) {
            self::assertStringContainsString('LOG_AGENT_SALT', $visible);
            self::assertStringNotContainsString($log, $visible);
            self::assertStringNotContainsString($fingerprint, $visible);
        }

        $saved = $this->read('.env');
        [$exitCode, $output] = $this->save();
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('already has its own value', $output);
        self::assertSame($saved, $this->read('.env'));
    }

    public function testDrawsValuesThatWereNotNeededYet(): void
    {
        $this->env("APP_NAME=Atom\n");

        self::assertSame(0, $this->save()[0]);
        $log = LocalSalt::saved(LocalSalt::AGENT_LOG, $this->root);
        $fingerprint = LocalSalt::saved(LocalSalt::FINGERPRINT, $this->root);
        self::assertSame("APP_NAME=Atom\nLOG_AGENT_SALT={$log}\nSECURITY_FINGERPRINT_SALT={$fingerprint}\n", $this->read('.env'));
    }

    public function testOwnValuesAreNeverReplaced(): void
    {
        $this->env("SECURITY_FINGERPRINT_SALT=\nLOG_AGENT_SALT=\n");
        \file_put_contents($this->root . '/config/app.php', "<?php return ['security' => ['blocker' => ['fingerprintSalt' => 'from-config']]];");
        \putenv('LOG_AGENT_SALT=from-system');

        [$exitCode, $output] = $this->save();

        self::assertSame(0, $exitCode);
        self::assertSame(2, \substr_count($output, 'already has its own value'));
        self::assertStringNotContainsString('from-', $output);
        self::assertSame("SECURITY_FINGERPRINT_SALT=\nLOG_AGENT_SALT=\n", $this->read('.env'));
        self::assertFileDoesNotExist($this->root . '/runtime/state/salts.json');
    }

    public function testKnownValueIsShownButNotReplaced(): void
    {
        $this->env("LOG_AGENT_SALT=atom-agent-log-salt\n");

        [$exitCode, $output] = $this->save();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('LOG_AGENT_SALT was not changed: its value is known', $output);
        self::assertStringContainsString("LOG_AGENT_SALT=atom-agent-log-salt\nSECURITY_FINGERPRINT_SALT=", $this->read('.env'));
    }

    /**
     * @return iterable<string, array{string|null, string|null, string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'damaged salts' => ["APP_NAME=Atom\n", '{"agent-log": "abc', 'salts.json is damaged'];
        yield 'unreadable line in .env' => ["APP_NAME=two words\n", null, 'env:validate'];
        yield 'repeated variable' => ["LOG_AGENT_SALT=\nLOG_AGENT_SALT=\n", null, 'more than once'];
        yield 'no .env' => [null, null, 'does not exist'];
    }

    #[DataProvider('brokenFiles')]
    public function testNothingIsChangedWhenAFileIsBroken(?string $env, ?string $salts, string $message): void
    {
        if ($env !== null) {
            $this->env($env);
        }
        if ($salts !== null) {
            \mkdir($this->root . '/runtime/state', recursive: true);
            \file_put_contents($this->root . '/runtime/state/salts.json', $salts);
        }

        try {
            $this->save();
            self::fail('The command should stop.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame($env, \is_file($this->root . '/.env') ? $this->read('.env') : null);
        if ($salts !== null) {
            self::assertSame($salts, $this->read('runtime/state/salts.json'));
        }
    }

    private function env(string $content): void
    {
        \file_put_contents($this->root . '/.env', $content);
    }

    private function read(string $file): string
    {
        return (string) \file_get_contents("{$this->root}/{$file}");
    }

    /**
     * @return array{int, string}
     */
    private function save(): array
    {
        $terminal = new Terminal(projectRoot: $this->root, colorsEnabled: false);
        $exitCode = $terminal->run(['atom.php', 'salt:save']);

        return [$exitCode, $terminal->getOutputBuffer()];
    }
}
