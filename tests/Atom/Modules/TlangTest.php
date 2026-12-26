<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Modules\Translation\Tlang;
use Atom\Modules\Translation\TranslationCatalog;
use Atom\Modules\Translation\TranslationExchange;
use Atom\Modules\Translation\TranslationException;
use Atom\Modules\Translation\TranslationSettings;
use Atom\Modules\Translation\Translator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Texts written as `key = text`, one under another or in one line.
 */
final class TlangTest extends TestCase
{
    private string $directory = '';

    #[Override]
    protected function setUp(): void
    {
        $this->directory = \str_replace('\\', '/', \dirname(__DIR__, 3)) . '/runtime/temp/tlang_' . \bin2hex(\random_bytes(5));
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach (\glob($this->directory . '/*/*') ?: [] as $file) {
            \unlink($file);
        }
        foreach ([...(\glob($this->directory . '/*') ?: []), $this->directory] as $directory) {
            if (\is_dir($directory)) {
                \rmdir($directory);
            }
        }
    }

    /**
     * @param array<string, string> $files
     */
    private function translator(array $files, string $locales = 'pl,en'): Translator
    {
        foreach ($files as $name => $content) {
            $file = "{$this->directory}/{$name}";
            if (!\is_dir(\dirname($file))) {
                \mkdir(\dirname($file), recursive: true);
            }
            \file_put_contents($file, $content);
        }

        return new Translator(
            TranslationSettings::fromConfig(
                ['locales' => $locales, 'directory' => $this->directory, 'missing' => 'fallback'],
                ['locale' => 'pl', 'fallbackLocale' => 'en'],
                $this->directory,
            ),
            new TranslationCatalog([$this->directory]),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysOfWriting(): iterable
    {
        yield 'lines' => ["# Koszyk || to nie jest wpis = nic\n\ntitle = Koszyk\nitems.one = {count} rzecz\nitems.other = {count} rzeczy\nitems.=0 = Pusty\nbutton.pay = Zapłać\n"];
        yield 'one line' => ['title=Koszyk||items.one={count} rzecz||items.other={count} rzeczy||items.=0=Pusty||button.pay=Zapłać'];
        yield 'mixed, from Windows' => ["\u{FEFF}title =Koszyk || items.one= {count} rzecz ||\r\n\t# uwaga\r\n  items.other = {count} rzeczy || items.=0 = Pusty  \r\nbutton.pay = Zapłać"];
    }

    #[DataProvider('waysOfWriting')]
    public function testEveryWayOfWritingGivesTheSameTexts(string $content): void
    {
        self::assertTrue(Tlang::matches($content));
        self::assertSame([
            'title' => 'Koszyk',
            'items' => ['one' => '{count} rzecz', 'other' => '{count} rzeczy', '=0' => 'Pusty'],
            'button' => ['pay' => 'Zapłać'],
        ], Tlang::read($content, 'x'));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function difficultTexts(): iterable
    {
        foreach (['', 'a = b = c', 'a || b', '|||', '|', 'a|b', ' both ends ', ' ', "line\r\nline\ttab", 'C:\new\table', '\\', '\\||', 'a\\', '# not a comment', '100% <b>"x"</b> \'y\'', "\u{A0}x", 'Zażółć 🎉'] as $text) {
            yield [$text];
        }
        yield 'long' => [\str_repeat('ab | \\ ż ', 100_000)];
    }

    #[DataProvider('difficultTexts')]
    public function testEveryTextIsReadBackTheSame(string $text): void
    {
        $lines = Tlang::change('', ['a' => $text, 'b' => 'x'], 'x');
        self::assertSame(['a' => $text, 'b' => 'x'], Tlang::read($lines, 'x'));
        self::assertSame(2, \substr_count($lines, "\n"));
        $line = Tlang::change('b = y || c = z', ['a' => $text, 'b' => $text], 'x');
        self::assertSame(['b' => $text, 'c' => 'z', 'a' => $text], Tlang::read($line, 'x'));
        self::assertSame(1, \substr_count($line, "\n"));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'no text' => ["a = 1\n\ntitle", 'Wrong entry in cart.tlang, line 3: "title"'];
        yield 'wrong key' => ['ti tle = x', 'Wrong entry'];
        yield 'comment in the middle' => ['a = 1 || # b = 2', 'Wrong entry'];
        yield 'one | only' => ['a = 1 | b = 2 || c', 'Wrong entry'];
        yield 'twice' => ["a = 1\na = 2", 'The key "a" is written again in cart.tlang, line 2'];
        yield 'text and level' => ['a = 1 || a.b = 2', 'the key "a" is a text'];
        yield 'level and text' => ['a.b.c = 1 || a = 2', 'the key "a" is a text'];
        yield 'unknown escape' => ['a = C:\dir', 'Unknown "\d" in cart.tlang, line 1'];
        yield 'one \ at the end' => ['a = x\\', 'Unknown "\"'];
        yield 'not UTF-8' => ["a = \xff", 'must be in UTF-8'];
    }

    #[DataProvider('mistakes')]
    public function testMistakeIsNamedWithItsLine(string $content, string $expected): void
    {
        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage($expected);
        Tlang::read($content, 'cart.tlang');
    }

    public function testChangeKeepsCommentsAndTheWayOfWriting(): void
    {
        $old = "# Koszyk\r\n\r\ntitle=Koszyk\r\n  items.one = a || items.few = b || other = c\r\n# koniec\r\n";
        self::assertSame(
            "# Koszyk\r\n\r\ntitle=Basket\r\n  items.one = 1 || other = c || items.other = 2\r\n# koniec\r\nnew.key = x\r\n",
            Tlang::change($old, ['title' => 'Basket', 'items' => ['one' => '1', 'other' => '2'], 'new.key' => 'x'], 'x'),
        );
        self::assertSame("title = Basket\n", Tlang::change("title =\n\n", ['title' => 'Basket'], 'x'));
        self::assertSame("a.one = 1\na.other = 2\nb = 3\n", Tlang::change("a.one = 1\nb = 3", ['a' => ['one' => '1', 'other' => '2']], 'x'));
        $this->expectException(TranslationException::class);
        Tlang::change('a = 1', ['a.b' => '2'], 'x');
    }

    public function testApplicationReadsFilesInThisFormat(): void
    {
        $translator = $this->translator([
            'pl/cart.tlang' => 'title = Koszyk || items.one = {count} rzecz || items.few = {count} rzeczy || items.many = {count} rzeczy || items.other = {count} rzeczy || items.=0 = Pusty',
            'en/cart.tlang' => "title = Cart\nitems.one = {count} thing\nitems.other = {count} things",
            'en/cart.json' => '{"title": "Basket"}',
        ]);
        self::assertSame(['Koszyk', 'Pusty', '3 rzeczy'], [
            $translator->text('cart.title'),
            $translator->text('cart.items', ['count' => 0]),
            $translator->text('cart.items', ['count' => 3]),
        ]);
        self::assertSame(['Basket', '3 things'], [$translator->text('cart.title', locale: 'en'), $translator->text('cart.items', ['count' => 3], 'en')]);
        self::assertSame(['cart'], $translator->catalog->groups('pl'));
    }

    public function testWrongKeyInAFileIsNamed(): void
    {
        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('cart.tlang, line 1');
        $this->translator(['pl/cart.tlang' => 'zażółć = x'])->text('cart.title');
    }

    public function testTranslatorGetsAndGivesBackThisFormat(): void
    {
        $files = ['pl/shop.tlang' => "# Sklep\nsum = Razem: {sum}\nkind.other = Inne || kind.big = Duże\nitems.one = {count} rzecz\nitems.few = {count} rzeczy\nitems.many = {count} rzeczy\nitems.other = {count} rzeczy\nnote = Linia\\ndruga"];
        $exchange = new TranslationExchange($this->translator($files));
        $file = $exchange->export('en', 'tlang');
        self::assertStringContainsString("# Razem: {sum}\nshop.sum = \n", $file);
        self::assertSame(['texts' => [], 'problems' => []], $exchange->read('en', $file), 'Nothing filled in yet.');

        $file = \str_replace(
            ['shop.sum = ', 'shop.kind.big = ', 'shop.kind.other = ', 'shop.items.one = ', 'shop.items.other = ', 'shop.note = '],
            ['shop.sum = Total: {sum}', 'shop.kind.big = Big', 'shop.kind.other = Other', 'shop.items.one = {count} thing', 'shop.items.other = {count} things', 'shop.note = Line\ntwo'],
            $file,
        );
        ['texts' => $texts, 'problems' => $problems] = $exchange->read('en', $file);
        self::assertSame([], $problems);
        self::assertSame(["{$this->directory}/en/shop.tlang"], $exchange->write('en', $texts), 'The same format as in the main language.');
        $translator = $this->translator([]);
        self::assertSame(['Other', '2 things', "Line\ntwo", 'Big'], [
            $translator->text('shop.kind.other', locale: 'en'),
            $translator->text('shop.items', ['count' => 2], 'en'),
            $translator->text('shop.note', locale: 'en'),
            $translator->text('shop.kind.big', locale: 'en'),
        ]);

        // One line from a translator is enough, also for the main language with its comments.
        ['texts' => $texts] = $exchange->read('pl', 'shop.sum = Suma: {sum} || shop.note = Uwaga');
        $exchange->write('pl', $texts);
        self::assertStringStartsWith("# Sklep\nsum = Suma: {sum}\nkind.other = Inne || kind.big = Duże\n", (string) \file_get_contents("{$this->directory}/pl/shop.tlang"));

        self::assertCount(1, $exchange->read('en', 'shop.sum = {oops}')['problems']);
        self::assertCount(1, $exchange->read('en', 'shop.items.one = x')['problems']);
        $this->expectException(TranslationException::class);
        $exchange->read('pl', $file);
    }
}
