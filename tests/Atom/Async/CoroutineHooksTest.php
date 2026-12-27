<?php

declare(strict_types=1);

namespace Tests\Atom\Async;

use Atom\Async\Async;
use Atom\Async\OpenSwooleServer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CoroutineHooksTest extends TestCase
{
    /**
     * Reading a file must not pause a coroutine: a class being loaded would look missing to the other ones.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFilesAreNotHooked(): void
    {
        if (\class_exists('OpenSwoole\Runtime') || \class_exists('Swoole\Runtime')) {
            self::markTestSkipped('The real extension is loaded.');
        }

        $double = new class () {
            public const int HOOK_TCP = 2;
            public const int HOOK_FILE = 256;
            public const int HOOK_STDIO = 32768;
            public const int HOOK_ALL = 2147457023;
            public static int $flags = 0;

            public static function enableCoroutine(bool $isOn, int $flags): void
            {
                self::$flags = $isOn ? $flags : 0;
            }
        };
        \class_alias($double::class, 'OpenSwoole\Runtime');

        self::assertTrue(OpenSwooleServer::enableCoroutineRuntimeHooks());
        self::assertSame(0, $double::$flags & ($double::HOOK_FILE | $double::HOOK_STDIO));
        self::assertSame($double::HOOK_TCP, $double::$flags & $double::HOOK_TCP);
    }

    public function testPauseUsesWholeMicrosecondsInOpenSwooleAndSecondsInSwoole(): void
    {
        $openSwoole = new class () {
            /** @var list<int> */
            public static array $calls = [];

            public static function sleep(int $seconds): void
            {
                throw new \LogicException('It cannot sleep for a fraction of a second.');
            }

            public static function usleep(int $microseconds): void
            {
                self::$calls[] = $microseconds;
            }
        };
        $swoole = new class () {
            /** @var list<float> */
            public static array $calls = [];

            public static function sleep(float $seconds): void
            {
                self::$calls[] = $seconds;
            }
        };

        foreach ([0.0, 0.02, 1.5] as $seconds) {
            Async::pauseCoroutine($openSwoole::class, $seconds);
            Async::pauseCoroutine($swoole::class, $seconds);
        }

        self::assertSame([1_000, 20_000, 1_500_000], $openSwoole::$calls);
        self::assertSame([0.001, 0.02, 1.5], $swoole::$calls);
    }
}
