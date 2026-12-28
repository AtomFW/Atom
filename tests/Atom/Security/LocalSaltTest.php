<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Atom;
use Atom\HttpFoundation\Request;
use Atom\Log\LogAnonymizer;
use Atom\Log\T4LOG;
use Atom\Modules\AccessGuard\AccessGuard;
use Atom\Modules\AccessGuard\ClientFingerprint;
use Atom\Security\LocalSalt;
use FilesystemIterator;
use Override;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Values drawn once by an installation, and those written in `.env`, which come first.
 */
final class LocalSaltTest extends TestCase
{
    private string $root;
    private string $file;
    private string $rootBefore;

    #[Override]
    protected function setUp(): void
    {
        $this->root = \strtr(\sys_get_temp_dir(), '\\', '/') . '/atom_salt_' . \bin2hex(\random_bytes(5));
        $this->file = $this->root . '/runtime/state/salts.json';
        \mkdir($this->root);
        $this->rootBefore = Atom::$ROOT_DIR;
        Atom::$ROOT_DIR = $this->root . '/';
    }

    #[Override]
    protected function tearDown(): void
    {
        Atom::$ROOT_DIR = $this->rootBefore;
        $found = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($found as $path => $file) {
            $file->isDir() ? \rmdir($path) : \unlink($path);
        }
        \rmdir($this->root);
    }

    public function testIsDrawnOnceAndKept(): void
    {
        $log = LocalSalt::saved(LocalSalt::AGENT_LOG);
        $fingerprint = LocalSalt::saved(LocalSalt::FINGERPRINT);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', (string) $log);
        self::assertNotSame($log, $fingerprint);
        self::assertSame([LocalSalt::AGENT_LOG => $log, LocalSalt::FINGERPRINT => $fingerprint], \json_decode((string) \file_get_contents($this->file), true));
        self::assertSame($log, LocalSalt::of(LocalSalt::AGENT_LOG));
    }

    public function testManyProcessesGetTheSameValue(): void
    {
        $script = \sprintf(
            'require %s; echo Atom\Security\LocalSalt::saved("agent-log", %s);',
            \var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            \var_export($this->root, true),
        );
        $processes = [];
        for ($i = 0; $i < 6; $i++) {
            $process = \proc_open([\PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $processes[] = [$process, $pipes[1]];
        }
        $salts = [];
        foreach ($processes as [$process, $output]) {
            $salts[] = (string) \stream_get_contents($output);
            \fclose($output);
            \proc_close($process);
        }

        self::assertCount(1, \array_unique($salts));
        self::assertSame(64, \strlen($salts[0]));
    }

    public function testDamagedFileIsNotReplaced(): void
    {
        \mkdir(\dirname($this->file), recursive: true);
        \file_put_contents($this->file, '{"agent-log": "abc');

        self::assertNull(LocalSalt::saved(LocalSalt::AGENT_LOG));
        self::assertSame('{"agent-log": "abc', \file_get_contents($this->file));
        self::assertSame(LocalSalt::of(LocalSalt::AGENT_LOG), LocalSalt::of(LocalSalt::AGENT_LOG), 'The same until the process ends.');
        self::assertNotContains(LocalSalt::of(LocalSalt::AGENT_LOG), LocalSalt::KNOWN);
    }

    public function testMissingProjectIsNotCreated(): void
    {
        self::assertNull(LocalSalt::saved(LocalSalt::AGENT_LOG, $this->root . '/nothing'));
        self::assertDirectoryDoesNotExist($this->root . '/nothing');
    }

    public function testLogUsesTheDrawnValueOnlyWithoutAnOwnOne(): void
    {
        $ip = '203.0.113.77';
        $own = new LogAnonymizer($this->root, 'own-value')->anonymizeIp($ip);
        self::assertSame('ip#' . \substr(\hash_hmac('sha256', "ip|{$ip}", \hash_hkdf('sha256', 'own-value', 32, 'atom-log-anonymizer-v1')), 0, 10), $own);
        new T4LOG(['logRootDir' => $this->root . '/']);
        self::assertFileDoesNotExist($this->file, 'Nothing is drawn before it is needed.');

        $drawn = new LogAnonymizer($this->root)->anonymizeIp($ip);
        self::assertFileExists($this->file);
        self::assertSame($drawn, new LogAnonymizer('')->anonymizeIp($ip));
        foreach (LocalSalt::KNOWN as $known) {
            self::assertNotSame(new LogAnonymizer($this->root, $known)->anonymizeIp($ip), $drawn);
        }
    }

    public function testFingerprintUsesTheDrawnValueOnlyWithoutAnOwnOne(): void
    {
        $request = Request::fromRequest('GET', '/', headers: ['User-Agent' => 'Browser']);
        $fingerprint = static fn(array $settings): string => new AccessGuard($settings)->fingerprintForRequest($request);

        self::assertSame(ClientFingerprint::computeFromRequest($request, 'own-value'), $fingerprint(['fingerprintSalt' => 'own-value']));
        self::assertFileDoesNotExist($this->file);
        $drawn = $fingerprint(['fingerprintSalt' => '']);
        self::assertSame(ClientFingerprint::computeFromRequest($request, (string) LocalSalt::saved(LocalSalt::FINGERPRINT)), $drawn);
        self::assertNotSame(ClientFingerprint::computeFromRequest($request), $drawn);
        self::assertSame($drawn, $fingerprint([]));
    }
}
