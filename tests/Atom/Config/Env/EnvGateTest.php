<?php

declare(strict_types=1);

namespace Tests\Atom\Config\Env;

use Atom\Config\Env\EnvFile;
use Atom\Config\Env\EnvGate;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EnvGateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function files(): iterable
    {
        yield 'nothing set' => ["A=1\n", false, true];
        yield 'switched on, still read-only' => ["MCP_ENV_ON=true\n", true, true];
        yield 'switched on for changes' => ["MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=false\n", true, false];
        yield 'switched off' => ["MCP_ENV_ON=false\nMCP_ENV_READ_ONLY=false\n", false, false];
        yield 'words other than true do not open it' => ["MCP_ENV_ON=yes\n", false, true];
        yield 'unclear read-only switch stays read-only' => ["MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=no\n", true, true];
        yield 'repeated switch closes it' => ["MCP_ENV_ON=true\nMCP_ENV_ON=true\n", false, true];
        yield 'repeated read-only switch stays read-only' => ["MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=true\nMCP_ENV_READ_ONLY=false\n", true, true];
        yield 'value taken from another variable closes it' => ["X=true\nMCP_ENV_ON=\"\${X}\"\n", false, true];
        yield 'commented line does nothing' => ["#MCP_ENV_ON=true\n", false, true];
        yield 'unreadable file closes it' => ["MCP_ENV_ON=true\nA=two words\n", false, true];
    }

    #[DataProvider('files')]
    public function testOnlyClearSwitchesInTheFileOpenAccess(string $content, bool $on, bool $readOnly): void
    {
        $gate = $this->gate($content);

        self::assertSame([$on, $readOnly], [$gate->on, $gate->readOnly]);
    }

    public function testConfigurationCanCloseTheGateButNeverOpenIt(): void
    {
        $open = ['on' => true, 'readOnly' => false, 'writable' => '', 'deny' => ''];

        $closed = $this->gate("A=1\n")->tightenedBy($open);
        self::assertFalse($closed->on);
        self::assertTrue($closed->readOnly);

        $gate = $this->gate("MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=false\n");
        self::assertTrue($gate->tightenedBy($open)->on);
        self::assertFalse($gate->tightenedBy(['on' => false])->on);
        self::assertTrue($gate->tightenedBy(['readOnly' => true])->readOnly);
    }

    public function testListsNarrowAccessFromBothPlaces(): void
    {
        $gate = $this->gate("MCP_ENV_ON=true\nMCP_ENV_WRITABLE=APP_LOCALE,cache_*\nMCP_ENV_DENY=\"APP_NAME, LOG_*\"\n");

        self::assertTrue($gate->allowsChange('APP_LOCALE'));
        self::assertTrue($gate->allowsChange('CACHE_DRIVER'));
        self::assertFalse($gate->allowsChange('APP_SHRINK'));
        self::assertTrue($gate->denies('LOG_LEVEL'));
        self::assertFalse($gate->denies('APP_LOCALE'));

        $narrower = $gate->tightenedBy(['writable' => 'APP_*', 'deny' => 'CACHE_DRIVER']);
        self::assertTrue($narrower->allowsChange('APP_LOCALE'));
        self::assertFalse($narrower->allowsChange('CACHE_PREFIX'), 'Both lists must allow the variable.');
        self::assertTrue($narrower->denies('CACHE_DRIVER'));
        self::assertTrue($narrower->denies('LOG_LEVEL'));
    }

    #[TestWith(['writable'])]
    #[TestWith(['deny'])]
    public function testListOfAWrongTypeIsRefusedInsteadOfBeingIgnored(string $name): void
    {
        $gate = $this->gate("MCP_ENV_ON=true\nMCP_ENV_READ_ONLY=false\n");

        $this->expectException(InvalidArgumentException::class);
        $gate->tightenedBy([$name => ['APP_NAME']]);
    }

    private function gate(string $content): EnvGate
    {
        $path = \dirname(__DIR__, 4) . '/runtime/temp/env_gate_test_' . \bin2hex(\random_bytes(6));
        \file_put_contents($path, $content);
        try {
            return EnvGate::fromFile(EnvFile::load($path));
        } finally {
            \unlink($path);
        }
    }
}
