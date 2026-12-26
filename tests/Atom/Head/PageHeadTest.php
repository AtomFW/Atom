<?php

declare(strict_types=1);

namespace Tests\Atom\Head;

use Atom\Head\PageHead;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PageHeadTest extends TestCase
{
    private const string TAGS = '<title >{{headTitle}} | Shop</title>'
        . '<link rel="canonical"  href="https://shop.test/v"><meta property="og:title"  content="{{headTitle}} | Shop">'
        . '<meta property="og:url"  content="https://shop.test/v"><meta property="og:image"  content="https://shop.test/i.svg">'
        . '<meta property="og:image:width"  content="480"><meta property="og:image:height"  content="480">'
        . '<meta name="description"  content="{{headDescription}} | About"><meta name="robots"  content="index, follow">';

    public function testValuesOfThePageReplaceThoseOfTheSite(): void
    {
        $tags = PageHead::apply(self::TAGS, [
            'title' => 'A & {{headDescription}} $1',
            'robots' => 'noindex',
            'canonical' => 'https://shop.test/cart?a=1&b=2',
            'image' => 'https://shop.test/a.png',
            'keywords' => 'shoes, hats',
        ]);

        self::assertStringContainsString('<title >A &amp; {{headDescription}} $1 | Shop</title>', $tags, 'A value is never read again.');
        self::assertStringContainsString('<meta property="og:title"  content="A &amp; {{headDescription}} $1 | Shop">', $tags);
        self::assertStringContainsString('<meta name="description"  content="About">', $tags);
        self::assertStringContainsString('<meta name="robots" content="noindex">', $tags);
        self::assertStringContainsString('<link rel="canonical" href="https://shop.test/cart?a=1&amp;b=2">', $tags);
        self::assertStringContainsString('<meta property="og:url" content="https://shop.test/cart?a=1&amp;b=2">', $tags);
        self::assertStringContainsString('<meta property="og:image" content="https://shop.test/a.png">', $tags);
        self::assertStringEndsWith("\n<meta name=\"keywords\" content=\"shoes, hats\">", $tags);
        self::assertStringNotContainsString('og:image:', $tags);
        self::assertSame(1, \substr_count($tags, 'name="robots"'));
    }

    public function testWithoutTagsOfTheSite(): void
    {
        self::assertSame(
            "\n<title>A</title>\n<meta name=\"description\" content=\"B\">",
            PageHead::apply('', ['title' => 'A', 'description' => 'B']),
        );
    }

    public function testUnknownTag(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no "titel" in its head. It has: title, description');
        PageHead::apply('', ['titel' => 'A']);
    }
}
