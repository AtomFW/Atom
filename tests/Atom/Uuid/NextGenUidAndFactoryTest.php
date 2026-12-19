<?php

declare(strict_types=1);

namespace Tests\Atom\Uuid;

use Atom\Uuid\Enum\UuidNamespace;
use Atom\Uuid\Enum\UuidVersion;
use Atom\Uuid\Exception\ClockDriftException;
use Atom\Uuid\Exception\InvalidUidException;
use Atom\Uuid\Generator\MonotonicUuidV7Generator;
use Atom\Uuid\Generator\SnowflakeGenerator;
use Atom\Uuid\Ksuid;
use Atom\Uuid\NanoId;
use Atom\Uuid\SnowflakeId;
use Atom\Uuid\TypeId;
use Atom\Uuid\UidFactory;
use Atom\Uuid\Ulid;
use Atom\Uuid\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class NextGenUidAndFactoryTest extends TestCase
{
    public function testNanoIdGenerationEntropyAndValidation(): void
    {
        $id = NanoId::generate();
        self::assertSame(NanoId::DEFAULT_SIZE, \strlen($id->toString()));
        self::assertTrue(NanoId::isValid($id->toString()));
        self::assertGreaterThan(125.0, NanoId::entropyBits());

        $custom = NanoId::generate(12, NanoId::ALPHABET_NO_LOOKALIKES);
        self::assertSame(12, \strlen($custom->toString()));
        self::assertTrue(NanoId::isValid($custom->toString(), 12, 12, NanoId::ALPHABET_NO_LOOKALIKES));
    }

    public function testKsuidCanonicalVectorNextAndRangeBounds(): void
    {
        $ksuid = Ksuid::fromHex('0669F7EFB5A1CD34B5F99D1154FB6853345C9735');
        self::assertSame('0ujtsYcgvSTl8PAuAdqWYSMnLOv', $ksuid->toString());
        self::assertTrue(Ksuid::isValid($ksuid->toString()));
        self::assertSame(1_507_608_047, $ksuid->getTimestamp());

        $next = $ksuid->next();
        self::assertSame(1, $next->compare($ksuid));

        $t1 = new DateTimeImmutable('2026-02-01T00:00:00Z');
        $min = Ksuid::minForTime($t1);
        $max = Ksuid::maxForTime($t1);
        $actual = Ksuid::generate($t1);

        self::assertSame(-1, $min->compare($actual));
        self::assertSame(1, $max->compare($actual));
    }

    public function testSnowflakeGeneratorMonotonicityBorrowingAndClockDrift(): void
    {
        $tick = SnowflakeId::DEFAULT_EPOCH_MS + 5_000;
        $gen = SnowflakeGenerator::forDatacenter(3, 17, clock: static function () use (&$tick): int {
            return $tick;
        });

        $ids = \iterator_to_array($gen->stream(4100));
        self::assertCount(4100, $ids);
        self::assertSame(3, $ids[0]->getDatacenterId());
        self::assertSame(17, $ids[0]->getWorkerId());

        for ($i = 1; $i < \count($ids); $i++) {
            self::assertGreaterThan($ids[$i - 1]->toInt(), $ids[$i]->toInt());
        }

        // Base62 & binary roundtrip
        $sample = $ids[0];
        self::assertTrue($sample->equals(SnowflakeId::fromBase62($sample->toBase62())));
        self::assertTrue($sample->equals(SnowflakeId::fromBinary($sample->toBinary())));

        // Backwards clock drift beyond tolerance throws ClockDriftException
        $tick -= 500;
        $this->expectException(ClockDriftException::class);
        $gen->next();
    }

    public function testMonotonicUuidV7GeneratorStrictlyIncreasesWithinSameMillisecond(): void
    {
        $gen = new MonotonicUuidV7Generator(clock: static fn(): int => 1_760_000_000_000);
        $prev = $gen->next();

        for ($i = 0; $i < 50; $i++) {
            $curr = $gen->next();
            self::assertSame(UuidVersion::V7, $curr->getVersion());
            self::assertSame(1, $curr->compare($prev));
            $prev = $curr;
        }
    }

    public function testUidFactoryFromConfigAndAutoDetect(): void
    {
        $config = require \dirname(__DIR__, 3) . '/config/uid.php';
        $config['typeId']['defaultPrefix'] = 'invoice';
        $config['v8']['hmacSecret'] = 'unit-test-hmac-secret';

        $factory = UidFactory::fromConfig($config);

        $uuid = $factory->uuid();
        $ulid = $factory->ulid();
        $typeId = $factory->typeId();
        $nanoId = $factory->nanoId();
        $ksuid = $factory->ksuid();
        $snowflake = $factory->snowflake();
        $hmacUuid = $factory->v8Hmac('customer:99');

        self::assertInstanceOf(Uuid::class, $factory->detect($uuid->toRfc9562()));
        self::assertInstanceOf(Ulid::class, $factory->detect($ulid->toBase32()));
        self::assertInstanceOf(TypeId::class, $factory->detect($typeId->toString()));
        self::assertInstanceOf(Ksuid::class, $factory->detect($ksuid->toString()));
        self::assertInstanceOf(SnowflakeId::class, $factory->detect($snowflake->toString()));
        self::assertSame(UuidVersion::V8, $hmacUuid->getVersion());
        self::assertSame(UuidNamespace::Url->toUuid()->toRfc9562(), $factory->defaultNamespace instanceof UuidNamespace ? $factory->defaultNamespace->toUuid()->toRfc9562() : '');
        self::assertSame('invoice', \explode('_', $typeId->toString())[0]);

        $desc = $factory->describe();
        self::assertTrue($desc['v8']['hmacConfigured']);
        self::assertArrayNotHasKey('hmacSecret', $desc['v8']);

        $this->expectException(InvalidUidException::class);
        new UidFactory(defaultDriver: 'nonexistent');
    }
}
