<?php

declare(strict_types=1);

namespace Tests\Atom\Filter;

use Atom\Filter\TypeCaster;
use Atom\Types\Point;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lists and objects given where a text, a number or a date is expected.
 */
final class TypeCasterWrongValuesTest extends TestCase
{
    #[DataProvider('refused')]
    public function testDoesNotStoreAValueThatHasNoText(string $type, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        TypeCaster::castToDatabase($value, $type);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function refused(): iterable
    {
        yield 'list as a text' => ['string', ['a']];
        yield 'object as a text' => ['trimmed', (object) ['a' => 1]];
        yield 'list as base64' => ['base64', ['a']];
        yield 'list as a date' => ['datetime', ['a']];
        yield 'no as a date' => ['datetime', false];
        yield 'yes as a date' => ['date', true];
    }

    public function testAListIsNotTheNumberOne(): void
    {
        self::assertSame(0, TypeCaster::castToDatabase(['a'], 'int'));
        self::assertSame(0, TypeCaster::castToDatabase(['a'], 'money'));
        self::assertSame(0.0, TypeCaster::castFromDatabase(['a'], 'float'));
    }

    public function testAFormWithAListInAFieldDoesNotFail(): void
    {
        self::assertSame('', TypeCaster::castFromForm(['a'], 'hex'));

        $point = TypeCaster::castFromForm(['lat' => ['a'], 'lng' => '7.5'], 'point');
        self::assertInstanceOf(Point::class, $point);
        self::assertSame(0.0, $point->latitude);
        self::assertSame(7.5, $point->longitude);
    }
}
