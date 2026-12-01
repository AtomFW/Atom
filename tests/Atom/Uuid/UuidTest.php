<?php

declare(strict_types=1);

namespace Tests\Atom\Uuid;

use Atom\Uuid\Enum\UuidNamespace;
use Atom\Uuid\Enum\UuidVariant;
use Atom\Uuid\Enum\UuidVersion;
use Atom\Uuid\Exception\InvalidUidException;
use Atom\Uuid\TypeId;
use Atom\Uuid\Ulid;
use Atom\Uuid\Uuid;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SortDirection;
use Time\Duration;

final class UuidTest extends TestCase
{
    public function testGeneratesAllStandardAndNextGenVersions(): void
    {
        $v1 = Uuid::v1();
        self::assertSame(UuidVersion::V1, $v1->getVersion());
        self::assertSame(UuidVariant::Rfc9562, $v1->getVariant());
        self::assertTrue($v1->isTimeBased());
        self::assertNotNull($v1->getNodeHex());
        self::assertNotNull($v1->getClockSequence());

        $v3 = Uuid::v3(UuidNamespace::Dns, 'www.example.com');
        self::assertSame('5df41881-3aed-3515-88a7-2f4a814cf09e', $v3->toRfc9562());
        self::assertSame(UuidVersion::V3, $v3->getVersion());

        $v4 = Uuid::v4();
        self::assertSame(UuidVersion::V4, $v4->getVersion());
        self::assertTrue($v4->getVersion()?->isRandomBased() ?? false);

        $v5 = Uuid::v5(UuidNamespace::Dns, 'www.example.com');
        self::assertSame('2ed6657d-e927-568b-95e1-2665a8aea6a2', $v5->toRfc9562());
        self::assertSame(UuidVersion::V5, $v5->getVersion());

        $v6 = Uuid::v6();
        self::assertSame(UuidVersion::V6, $v6->getVersion());
        self::assertTrue($v6->getVersion()?->isKOrdered() ?? false);

        $v7 = Uuid::v7();
        self::assertSame(UuidVersion::V7, $v7->getVersion());
        self::assertTrue($v7->isRfc9562());
        self::assertNotNull($v7->getDateTime());

        $v8Sha = Uuid::v8Sha256(UuidNamespace::Url, 'https://atom.dev/users/1');
        self::assertSame(UuidVersion::V8, $v8Sha->getVersion());
        self::assertTrue($v8Sha->equals(Uuid::v8Sha256(UuidNamespace::Url, 'https://atom.dev/users/1')));

        $v8Blake = Uuid::v8Blake2b(UuidNamespace::Url, 'https://atom.dev/users/1');
        self::assertSame(UuidVersion::V8, $v8Blake->getVersion());
        self::assertFalse($v8Blake->equals($v8Sha));

        $v8Hmac1 = Uuid::v8Hmac('super-secret-key', 'user:42');
        $v8Hmac2 = Uuid::v8Hmac('super-secret-key', 'user:42');
        $v8HmacOther = Uuid::v8Hmac('other-secret-key', 'user:42');
        self::assertSame(UuidVersion::V8, $v8Hmac1->getVersion());
        self::assertTrue($v8Hmac1->equals($v8Hmac2));
        self::assertFalse($v8Hmac1->equals($v8HmacOther));

        $now = new DateTimeImmutable('2026-11-28T12:00:00.123Z');
        $v8Sharded = Uuid::v8Sharded(42_123, $now);
        self::assertSame(UuidVersion::V8, $v8Sharded->getVersion());
        self::assertSame(42_123, $v8Sharded->extractV8ShardId());
        self::assertSame((int) $now->format('U') * 1000 + 123, $v8Sharded->extractV8TimestampMs());
        self::assertNotNull($v8Sharded->extractV8DateTime());
    }

    public function testV1ToV6AndV6ToV1LosslessRoundtrip(): void
    {
        $v1 = new Uuid('c232ab00-9414-11ec-b3c8-9f6bdeced846');
        $v6 = Uuid::v1ToV6($v1);

        self::assertSame('1ec9414c-232a-6b00-b3c8-9f6bdeced846', $v6->toRfc9562());
        self::assertSame($v1->getNodeHex(), $v6->getNodeHex());
        self::assertSame($v1->getClockSequence(), $v6->getClockSequence());
        self::assertTrue($v1->equals(Uuid::v6ToV1($v6)));
    }

    public function testEncodingsAndMysqlSwappedBinaryRoundtrip(): void
    {
        $uuid = Uuid::v7();

        self::assertTrue($uuid->equals(Uuid::fromBinary($uuid->toBinary())));
        self::assertTrue($uuid->equals(Uuid::fromMysqlBinary($uuid->toMysqlBinary(true), true)));
        self::assertTrue($uuid->equals(Uuid::fromHex($uuid->toHex(true))));
        self::assertTrue($uuid->equals(Uuid::fromBase32($uuid->toBase32())));
        self::assertTrue($uuid->equals(Uuid::fromBase32($uuid->toBase32Lower())));
        self::assertTrue($uuid->equals(Uuid::fromBase58($uuid->toBase58())));
        self::assertTrue($uuid->equals(Uuid::fromBase62($uuid->toBase62())));
        self::assertTrue($uuid->equals(Uuid::fromBase64Url($uuid->toBase64Url())));
        self::assertTrue($uuid->equals(Uuid::fromUrn($uuid->toUrn())));
        self::assertTrue($uuid->equals(Uuid::parse($uuid->toBraced())));
        self::assertTrue($uuid->equals(Uuid::fromUlid($uuid->toUlid())));
        self::assertTrue($uuid->equals(Uuid::fromTypeId($uuid->toTypeId('order'))));

        self::assertInstanceOf(Ulid::class, $uuid->toUlid());
        self::assertInstanceOf(TypeId::class, $uuid->toTypeId('order'));
        self::assertCount(16, $uuid->toBytesArray());
        self::assertArrayHasKey('time_low', $uuid->fields());
        self::assertSame($uuid->toRfc9562(), $uuid->jsonSerialize());
    }

    public function testNilMaxAndV7SqlRangeBoundaries(): void
    {
        $nil = Uuid::nil();
        $max = Uuid::max();

        self::assertTrue($nil->isNil());
        self::assertFalse($nil->isMax());
        self::assertTrue($max->isMax());
        self::assertFalse($max->isNil());
        self::assertNull($nil->getVersion());
        self::assertTrue(Uuid::isValid(Uuid::NIL, allowNilAndMax: true));
        self::assertFalse(Uuid::isValid(Uuid::NIL, checkVariant: true, allowNilAndMax: false));

        $from = new DateTimeImmutable('2026-01-01T00:00:00.000Z');
        $to = new DateTimeImmutable('2026-01-02T00:00:00.000Z');
        $range = Uuid::v7Range($from, $to);
        $mid = Uuid::v7(new DateTimeImmutable('2026-01-01T12:00:00.000Z'));

        self::assertSame(-1, $range['min']->compare($mid));
        self::assertSame(1, $range['max']->compare($mid));
    }

    public function testAgeDurationAndSortingWithPhp86NativeTypes(): void
    {
        $t1 = new DateTimeImmutable('2026-05-01T10:00:00.000Z', new DateTimeZone('UTC'));
        $t2 = new DateTimeImmutable('2026-05-01T10:00:05.000Z', new DateTimeZone('UTC'));

        $u1 = Uuid::v7($t1);
        $u2 = Uuid::v7($t2);

        $age = $u1->age($t2);
        self::assertInstanceOf(Duration::class, $age);
        self::assertSame(5, $age->seconds);

        $sortedDesc = Uuid::sort([$u1, $u2], SortDirection::Descending);
        self::assertTrue($sortedDesc[0]->equals($u2));
        self::assertTrue($sortedDesc[1]->equals($u1));
    }

    public function testValidationAndExceptionOnMalformedUuid(): void
    {
        self::assertTrue(Uuid::isValid('550e8400-e29b-41d4-a716-446655440000', checkVariant: true, version: UuidVersion::V4));
        self::assertFalse(Uuid::isValid('550e8400-e29b-41d4-a716-446655440000', checkVariant: true, version: UuidVersion::V7));
        self::assertNull(Uuid::tryFrom('not-a-uuid'));

        $this->expectException(InvalidUidException::class);
        new Uuid('invalid-uuid');
    }
}
