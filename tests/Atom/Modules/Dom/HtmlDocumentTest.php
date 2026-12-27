<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Dom;

use Atom\Modules\Dom\HtmlDocument;
use PHPUnit\Framework\TestCase;
use Tdom\TElement;

final class HtmlDocumentTest extends TestCase
{
    private const string PAGE = '<main data-page="shop"><section class="box big" id="b"><p>Żółty <b>but</b> <a href="/a">x</a></p></section></main>';

    public function testFindsReadsAndChangesElements(): void
    {
        $dom = new HtmlDocument()->loadHtml(self::PAGE);

        self::assertInstanceOf(HtmlDocument::class, $dom);
        self::assertSame('Żółty but x', $dom->find('.box > p', 0)?->text());
        self::assertNull($dom->find('.missing', 0));

        $dom->find('a')->attr('rel', 'nofollow')->addClass('link');
        self::assertStringContainsString('<a href="/a" rel="nofollow" class="link">x</a>', $dom->toHtml());
    }

    public function testThirdPartyHtmlCanBeMadeSafe(): void
    {
        $dom = new HtmlDocument()->loadHtml('<p onclick="x()">Hi<script>alert(1)</script><a href="javascript:x()">y</a></p>')->sanitize();

        self::assertSame('<p>Hi<a>y</a></p>', $dom->find('body', 0)?->html());
    }

    public function testLooksForAnElementAbove(): void
    {
        $dom = new HtmlDocument()->loadHtml(self::PAGE);
        $b = $dom->find('b', 0);
        self::assertInstanceOf(TElement::class, $b);

        self::assertSame('p', $dom->parentMatch('b')?->tag);
        self::assertSame('b', $dom->parentMatch($b, '.box.big')?->attr('id'));
        self::assertSame('main', $dom->parentMatch('b', ['data-page' => 'shop'])?->tag);
        self::assertSame('section', $dom->parentMatch('b', ['id' => null])?->tag);
        self::assertSame('section', $dom->parentMatch('b', static fn(TElement $one): bool => $one->hasClass('big'))?->tag);

        self::assertNull($dom->parentMatch('b', 'b'), 'The start itself does not count.');
        self::assertNull($dom->parentMatch('b', 'main', maxLevels: 2));
        self::assertSame('main', $dom->parentMatch('b', 'main', maxLevels: 3)?->tag);
        self::assertNull($dom->parentMatch('b', ['data-page' => 'blog']));
        self::assertNull($dom->parentMatch('.missing', 'main'));
        self::assertNull($dom->parentMatch('b', 'main', startIndex: 5));
    }

    public function testRepairsHtml(): void
    {
        $options = ['clean' => false, 'indent' => false, 'show-body-only' => true];
        $dom = new HtmlDocument()->loadHtml(self::PAGE);

        self::assertSame('<p>Test</p>', \trim($dom->tidyCleanHtml('<!DOCTYPE html><html><body><p>Test</p></body></html>', $options)));
        self::assertSame('<p>Zażółć</p>', \trim($dom->tidyCleanHtml('<p>Zażółć', $options)));
        self::assertNotNull($dom->find('main', 0), 'The loaded document stays.');
    }
}
