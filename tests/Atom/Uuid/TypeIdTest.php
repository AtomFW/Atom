<?php

declare(strict_types=1);

namespace Tests\Atom\Uuid;

use Atom\Uuid\Exception\InvalidUidException;
use Atom\Uuid\TypeId;
use Atom\Uuid\Uuid;
use PHPUnit\Framework\TestCase;

final class TypeIdTest extends TestCase
{
    public function testTypeIdSpecVectorAndRoundtrips(): void
    {
        $uuid = new Uuid('01890a5d-ac96-774b-bcce-b302099a8057');
        $typeId = TypeId::fromUuid('prefix', $uuid);

        self::assertSame('prefix_01h455vb4pex5vsknk084sn02q', $typeId->toString());
        self::assertSame('prefix', $typeId->getPrefix());
        self::assertSame('01h455vb4pex5vsknk084sn02q', $typeId->getSuffix());
        self::assertTrue($typeId->hasPrefix('prefix'));
        self::assertTrue($typeId->toUuid()->equals($uuid));

        $parsed = TypeId::fromString('prefix_01h455vb4pex5vsknk084sn02q', 'prefix');
        self::assertTrue($typeId->equals($parsed));

        $retagged = $parsed->withPrefix('user_account');
        self::assertSame('user_account_01h455vb4pex5vsknk084sn02q', $retagged->toString());
        self::assertTrue($retagged->toUuid()->equals($uuid));
    }

    public function testPrefixValidationAndEmptyPrefixSupport(): void
    {
        $noPrefix = TypeId::generate('');
        self::assertSame('', $noPrefix->getPrefix());
        self::assertSame(26, \strlen($noPrefix->toString()));
        self::assertTrue(TypeId::isValid($noPrefix->toString(), ''));

        self::assertTrue(TypeId::isValidPrefix('user'));
        self::assertTrue(TypeId::isValidPrefix('org_member'));
        self::assertFalse(TypeId::isValidPrefix('User'));
        self::assertFalse(TypeId::isValidPrefix('_user'));
        self::assertFalse(TypeId::isValidPrefix('user_'));
        self::assertFalse(TypeId::isValidPrefix('user__id'));
        self::assertFalse(TypeId::isValidPrefix('user1'));

        self::assertNull(TypeId::tryFrom('user_01h455vb4pex5vsknk084sn02q', 'order'));

        $this->expectException(InvalidUidException::class);
        TypeId::fromString('_01h455vb4pex5vsknk084sn02q');
    }
}
