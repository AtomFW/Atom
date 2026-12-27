<?php

declare(strict_types=1);

namespace Tests\Atom\Support;

use Atom\Support\ShortText;
use PHPUnit\Framework\TestCase;

final class ShortTextTest extends TestCase
{
    public function testOnlyLongTextIsShortened(): void
    {
        self::assertSame('żółw', ShortText::of('żółw', 4));
        self::assertSame('ż...', ShortText::of('żółwie', 4));
        self::assertSame('żół…', ShortText::of('żółwie', 4, '…'));
    }
}
