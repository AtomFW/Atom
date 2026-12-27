<?php

declare(strict_types=1);

namespace Tests\Atom\Server;

use Atom\Server\ServerIdentity;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The constant UUID of a server, kept in `runtime/state/server.json`.
 */
final class ServerIdentityTest extends TestCase
{
    private const string UUID = '01a0b0c0-d0e0-7f00-8a10-203040506070';

    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/atom_server_' . \bin2hex(\random_bytes(5));
        \mkdir($this->root);
    }

    protected function tearDown(): void
    {
        if (\is_file($this->file())) {
            \unlink($this->file());
        }
        foreach (['/runtime/state', '/runtime', ''] as $directory) {
            $path = $this->root . $directory;
            if (\is_dir($path)) {
                \rmdir($path);
            } elseif (\is_file($path)) {
                \unlink($path);
            }
        }
    }

    public function testUuidIsDrawnOnceAndThenReadFromTheFile(): void
    {
        $server = ServerIdentity::ofProject($this->root);

        self::assertTrue($server->isStored);
        self::assertSame($server->uuid, ServerIdentity::ofProject($this->root . '/')->uuid);
        self::assertSame($server->uuid, \json_decode((string) \file_get_contents($this->file()), true)['uuid']);
        self::assertSame(\hex2bin(\str_replace('-', '', $server->uuid)), $server->toBinary());
    }

    public function testUuidFromTheSettingsIsStrongerAndMakesNoFile(): void
    {
        self::assertSame(self::UUID, ServerIdentity::ofProject($this->root, ' ' . \strtoupper(self::UUID) . ' ')->uuid);
        self::assertFileDoesNotExist($this->file());

        $this->expectException(InvalidArgumentException::class);
        ServerIdentity::ofProject($this->root, 'server-1');
    }

    public function testRenewedUuidIsKept(): void
    {
        $old = ServerIdentity::ofProject($this->root)->uuid;
        $new = ServerIdentity::renew($this->root)->uuid;

        self::assertNotSame($old, $new);
        self::assertSame($new, ServerIdentity::ofProject($this->root)->uuid);
    }

    public function testCopyOnAnotherMachineIsNoticedOnce(): void
    {
        self::assertNull(ServerIdentity::ofProject($this->root)->noticeNewHost());
        $this->write(\json_encode(['uuid' => self::UUID, 'hosts' => ['other-machine']]));

        self::assertSame('other-machine', ServerIdentity::ofProject($this->root)->noticeNewHost());
        self::assertNull(ServerIdentity::ofProject($this->root)->noticeNewHost());
        self::assertSame(self::UUID, ServerIdentity::ofProject($this->root)->uuid);
    }

    public function testDamagedFileIsLeftForTheAdministrator(): void
    {
        ServerIdentity::ofProject($this->root);
        $this->write('{"uuid": "01a0');

        $server = ServerIdentity::ofProject($this->root);
        self::assertFalse($server->isStored);
        self::assertSame($server->uuid, ServerIdentity::ofProject($this->root)->uuid);
        self::assertSame('{"uuid": "01a0', \file_get_contents($this->file()));
    }

    public function testServerThatCannotWriteStillHasAConstantUuid(): void
    {
        // A file in the place of the directory, because a test may run as an administrator who can write everywhere.
        \file_put_contents($this->root . '/runtime', '');

        $server = ServerIdentity::ofProject($this->root);
        self::assertFalse($server->isStored);
        self::assertSame($server->uuid, ServerIdentity::ofProject($this->root)->uuid);
    }

    private function file(): string
    {
        return $this->root . '/runtime/state/server.json';
    }

    private function write(string $contents): void
    {
        if (!\is_dir(\dirname($this->file()))) {
            \mkdir(\dirname($this->file()), recursive: true);
        }
        \file_put_contents($this->file(), $contents);
    }
}
