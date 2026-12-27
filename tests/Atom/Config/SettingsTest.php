<?php

declare(strict_types=1);

namespace Tests\Atom\Config;

use Atom\Config\Settings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    public function testConvertsValuesLikePhp(): void
    {
        $settings = Settings::of(['port' => '6380', 'time' => '1.5', 'on' => '0', 'name' => 7, 'off' => false]);

        self::assertSame(6380, $settings->int('port', 1));
        self::assertSame(1.5, $settings->float('time'));
        self::assertFalse($settings->bool('on', true));
        self::assertSame('7', $settings->string('name'));
        self::assertSame('', $settings->string('off', 'default'));
    }

    public function testMissingNullAndWrongValuesGiveTheDefault(): void
    {
        $settings = Settings::of(['empty' => null, 'list' => ['a']]);

        foreach (['missing', 'empty', 'list'] as $name) {
            self::assertSame('default', $settings->string($name, 'default'));
            self::assertSame(5, $settings->int($name, 5));
            self::assertSame(0.5, $settings->float($name, 0.5));
        }
        self::assertTrue($settings->bool('empty', true));
    }

    public function testReadsNestedPartsAndTreatsOtherValuesAsEmpty(): void
    {
        $settings = Settings::of(['driver' => ['driver' => 'redis'], 'text' => 'x']);

        self::assertSame('redis', $settings->section('driver')->string('driver'));
        self::assertSame([], $settings->section('text')->all());
        self::assertSame([], $settings->section('missing')->section('deeper')->all());
        self::assertSame([], Settings::of('text')->all());
        self::assertSame(['a' => 1, 5 => 'b'], Settings::of(['a' => 1, 5 => 'b'])->all());
    }

    public function testConvertsAListOfTextsAndRefusesAWrongEntry(): void
    {
        self::assertSame(['a', '5', ''], Settings::texts(['x' => 'a', 'y' => 5, 'z' => null]));

        $this->expectException(InvalidArgumentException::class);

        Settings::texts(['a', ['b']]);
    }

    public function testConvertsOneTextAndRefusesAList(): void
    {
        self::assertSame(['a', '5', '', '1'], \array_map(Settings::text(...), ['a', 5, null, true]));

        $this->expectException(InvalidArgumentException::class);

        Settings::text(['a']);
    }
}
