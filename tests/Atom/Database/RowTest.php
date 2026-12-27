<?php

declare(strict_types=1);

namespace Tests\Atom\DataBase;

use Atom\DataBase\Row;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class RowTest extends TestCase
{
    public function testReadsValuesTheSameFromEveryDatabase(): void
    {
        $row = new Row(['id' => '12', 'name' => 7, 'expires_at' => null, 'note' => null, 'text' => '1', 'number' => 1, 'bool' => true, 'no' => false]);

        self::assertSame(12, $row->int('id'));
        self::assertSame(12, $row->intOrNull('id'));
        self::assertSame('7', $row->string('name'));
        self::assertSame('', $row->string('note'));
        self::assertSame(0, $row->int('expires_at'));
        self::assertNull($row->intOrNull('expires_at'));
        foreach (['text', 'number', 'bool'] as $column) {
            self::assertTrue($row->isYes($column));
        }
        self::assertFalse($row->isYes('no'));
        self::assertFalse($row->isYes('note'));
    }

    #[DataProvider('readers')]
    public function testRefusesAValueThatIsNotANumberOrAText(string $reader): void
    {
        $this->expectException(UnexpectedValueException::class);

        new Row(['column' => ['a']])->{$reader}('column');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readers(): iterable
    {
        foreach (['string', 'int', 'intOrNull', 'isYes'] as $reader) {
            yield $reader => [$reader];
        }
    }
}
