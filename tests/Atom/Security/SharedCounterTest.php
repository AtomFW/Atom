<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Security\SharedCounter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SharedCounterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \dirname(__DIR__, 3) . '/runtime/temp/shared_counter_' . \bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        \array_map(\unlink(...), \glob($this->directory . '/*') ?: []);
        if (\is_dir($this->directory)) {
            \rmdir($this->directory);
        }
    }

    public function testValueIsKeptOutsideTheObjectUntilItExpires(): void
    {
        self::assertSame(1, new SharedCounter($this->directory)->increment('a', 60, now: 1000));
        self::assertSame(2, new SharedCounter($this->directory)->increment('a', 60, now: 1059));
        self::assertSame(1, new SharedCounter($this->directory)->increment('b', 60, now: 1059));
        self::assertSame(2, new SharedCounter($this->directory)->value('a', 1059));

        self::assertSame(0, new SharedCounter($this->directory)->value('a', 1060), 'The time counts from the first use');
        self::assertSame(1, new SharedCounter($this->directory)->increment('a', 60, now: 1060));
    }

    public function testValueCanBeLoweredAndForgotten(): void
    {
        $counter = new SharedCounter($this->directory);
        $counter->increment('a', 60, 3);
        self::assertSame(2, $counter->increment('a', 60, -1));
        self::assertSame(0, $counter->increment('a', 60, -5));

        $counter->increment('a', 60);
        $counter->forget('a');
        self::assertSame(0, $counter->value('a'));
    }

    public function testKeyIsNewOnlyOnce(): void
    {
        self::assertTrue(new SharedCounter($this->directory)->addOnce('nonce', 60, 1000));
        self::assertFalse(new SharedCounter($this->directory)->addOnce('nonce', 60, 1001));
        self::assertTrue(new SharedCounter($this->directory)->addOnce('nonce', 60, 1060));
    }

    public function testKeysAreNotStoredAsPlainText(): void
    {
        new SharedCounter($this->directory)->increment('person@example.com', 60);

        foreach (\glob($this->directory . '/*') ?: [] as $file) {
            self::assertStringNotContainsString('person', (string) \file_get_contents($file));
        }
    }

    public function testDamagedFileDoesNotStopTheApplication(): void
    {
        $counter = new SharedCounter($this->directory);
        $counter->increment('a', 60, 5);
        foreach (\glob($this->directory . '/*') ?: [] as $file) {
            \file_put_contents($file, '{"broken');
        }

        self::assertSame(1, $counter->increment('a', 60));
    }

    public function testUnusableDirectoryIsReportedInsteadOfAllowingEverything(): void
    {
        \mkdir($this->directory, 0777, true);
        \file_put_contents($this->directory . '/file', '');

        $this->expectException(RuntimeException::class);
        new SharedCounter($this->directory . '/file/state')->increment('a', 60);
    }

    public function testParallelProcessesNeverLoseAnUpdate(): void
    {
        $code = \sprintf(
            'require %s; $c = new Atom\Security\SharedCounter(%s); for ($i = 0; $i < 50; $i++) { $c->increment("a", 600); }',
            \var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            \var_export($this->directory, true),
        );
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $process = \proc_open([\PHP_BINARY, '-r', $code], [], $pipes);
            self::assertIsResource($process);
            $processes[] = $process;
        }
        foreach ($processes as $process) {
            self::assertSame(0, \proc_close($process));
        }

        self::assertSame(200, new SharedCounter($this->directory)->value('a'));
    }
}
