<?php

declare(strict_types=1);

namespace Tests\Atom\Uuid;

use Atom\Uuid\Exception\InvalidUidException;
use Atom\Uuid\Generator\MonotonicUlidGenerator;
use Atom\Uuid\Ulid;
use Atom\Uuid\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SortDirection;

final class UlidTest extends TestCase
{
    public function testGeneratesValidUlidAndConvertsBetweenFormats(): void
    {
        $ulid = new Ulid();

        self::assertTrue(Ulid::isValid($ulid->toBase32()));
        self::assertSame(26, \strlen($ulid->toBase32()));
        self::assertSame(\strtolower($ulid->toBase32()), $ulid->toBase32Lower());
        self::assertSame(16, \strlen($ulid->toBinary()));
        self::assertSame(10, \strlen($ulid->getRandomnessBytes()));
        self::assertSame(16, \strlen($ulid->getRandomnessBase32()));

        self::assertTrue($ulid->equals(Ulid::fromBinary($ulid->toBinary())));
        self::assertTrue($ulid->equals(Ulid::fromUuid($ulid->toUuid())));
        self::assertTrue($ulid->equals(Uuid::fromBinary($ulid->toBinary())));
        self::assertSame($ulid->toBase32(), $ulid->toDatabase());
    }

    public function testLenientCrockfordDecodingAndOverflowGuard(): void
    {
        // Lenient mode maps I/L -> 1 and O -> 0 and ignores hyphens
        $decoded = Ulid::fromString('01ARZ3-NDEM00-000000-0000000o', lenientCrockford: true);
        self::assertSame('01ARZ3NDEM0000000000000000', $decoded->toBase32());

        $this->expectException(InvalidUidException::class);
        new Ulid('80000000000000000000000000');
    }

    public function testIncrementAndMonotonicGeneratorWithinSameMillisecond(): void
    {
        $fixedClock = static fn(): int => 1_750_000_000_123;
        $gen = new MonotonicUlidGenerator(clock: $fixedClock);

        $prev = $gen->next();
        for ($i = 0; $i < 25; $i++) {
            $curr = $gen->next();
            self::assertSame(1, $curr->compare($prev));
            self::assertGreaterThan(0, \strcmp($curr->toBase32(), $prev->toBase32()));
            $prev = $curr;
        }
    }

    public function testTimeRangeBoundsAndSorting(): void
    {
        $t1 = new DateTimeImmutable('2026-03-01T00:00:00.000Z');
        $t2 = new DateTimeImmutable('2026-03-02T00:00:00.000Z');

        $range = Ulid::range($t1, $t2);
        $mid = Ulid::generate(new DateTimeImmutable('2026-03-01T12:00:00.000Z'));

        self::assertSame(-1, $range['min']->compare($mid));
        self::assertSame(1, $range['max']->compare($mid));

        $sorted = Ulid::sort([$range['max'], $range['min'], $mid], SortDirection::Ascending);
        self::assertTrue($sorted[0]->equals($range['min']));
        self::assertTrue($sorted[1]->equals($mid));
        self::assertTrue($sorted[2]->equals($range['max']));
    }
}
