<?php

declare(strict_types=1);

namespace Tests\Atom\Quick;

use Atom\Quick\Quick;
use Atom\Quick\QuickCompiler;
use Atom\Quick\QuickException;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Escaping for HTML does not help in every place, so Quick checks where a placeholder stands.
 */
final class QuickContextTest extends TestCase
{
    private const array VALUES = [
        'name' => '"Jan" & \'Ola\'</script>',
        'link' => 'https://sklep.example/?a=1&b=2',
        'path' => '/produkt/7',
        'id' => 7,
        'open' => true,
        'nothing' => null,
        'products' => [['name' => 'Ż</b>', 'price' => 1.5]],
        'bad' => 'javascript:alert(1)',
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function safePlaces(): iterable
    {
        $script = '"\u0022Jan\u0022 \u0026 \u0027Ola\u0027\u003C\/script\u003E"';
        $inAttribute = \str_replace('"', '&quot;', $script);

        yield 'text' => ['<p>{{name}}</p>', '<p>&quot;Jan&quot; &amp; &#039;Ola&#039;&lt;/script&gt;</p>'];
        yield 'text with a sign' => ['a < {{id}} > b', 'a < 7 > b'];
        yield 'attribute' => ['<p title="{{id}}" class=\'a {{id}}\'>', '<p title="7" class=\'a 7\'>'];
        yield 'comment' => ['<!-- <script> {{id}} --><p>{{id}}</p>', '<!-- <script> 7 --><p>7</p>'];
        yield 'title and textarea' => ['<title>{{id}}</title><textarea><script>{{id}}</textarea>', '<title>7</title><textarea><script>7</textarea>'];
        yield 'text after a script' => ['<script>if (a < b) { x = "<p>"; }</script><p>{{id}}</p>', '<script>if (a < b) { x = "<p>"; }</script><p>7</p>'];
        yield 'script' => ['<script>const a = {{js:name}}, b = {{ js:id }};</script>', "<script>const a = {$script}, b = 7;</script>"];
        yield 'script with true and null' => ['<script>f({{js:open}}, {{js:nothing}})</script>', '<script>f(true, null)</script>'];
        yield 'script with a list' => ['<script>x={{js:products}}</script>', '<script>x=[{"name":"Ż\u003C\/b\u003E","price":1.5}]</script>'];
        yield 'script with a default' => ['<script>x={{js:other ?? "brak"}}</script>', '<script>x="brak"</script>'];
        yield 'script after closed texts' => ['<script>a = "x\\"" + /["\']/.source + `${"b"}` + \'\'; // it\'s
            b = {{js:id}}</script>', '<script>a = "x\\"" + /["\']/.source + `${"b"}` + \'\'; // it\'s
            b = 7</script>'];
        yield 'expression in a template text' => ['<script>`a ${ {{js:id}} } b`</script>', '<script>`a ${ 7 } b`</script>'];
        yield 'event' => ['<a onclick="buy({{js:name}}, \'x\', {{js:id}})">', "<a onclick=\"buy({$inAttribute}, 'x', 7)\">"];
        yield 'data for a script' => ['<div data-name="{{js:name}}">', "<div data-name=\"{$inAttribute}\">"];
        yield 'address' => ['<a href="{{url:link}}">', '<a href="https://sklep.example/?a=1&amp;b=2">'];
        yield 'path' => ['<img src="{{url:path}}">', '<img src="/produkt/7">'];
        yield 'part of an address' => ['<a href="/p/{{id}}?q={{name}}">', '<a href="/p/7?q=&quot;Jan&quot; &amp; &#039;Ola&#039;&lt;/script&gt;">'];
        yield 'address of the application' => ['<a href="{{config:app.uri ?? "/"}}/x">', '<a href="//x">'];
        yield 'raw everywhere' => ['<script>{!! id !!}</script><p {!! id !!} style="{!! id !!}">', '<script>7</script><p 7 style="7">'];
        yield 'JavaScript template' => ['<script>"<a href={{{x}}}>@{{name}}"; y = {{js:id}}; `@{{z}}`</script>', '<script>"<a href={{{x}}}>{{name}}"; y = 7; `{{z}}`</script>'];
    }

    #[DataProvider('safePlaces')]
    public function testValueIsWrittenForItsPlace(string $html, string $expected): void
    {
        self::assertSame($expected, new Quick()->render($html, self::VALUES));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wrongPlaces(): iterable
    {
        yield 'script' => ['<script>x = {{name}}</script>', 'inside <script> write {{js:name}}. For a JavaScript template write @{{name}}.'];
        yield 'script with attributes' => ['<SCRIPT type="module" src="/a.js">{{name}}', 'inside <script> write {{js:name}}'];
        yield 'text in a script' => ['<script>x = "{{js:name}}"</script>', 'adds quotes itself'];
        yield 'middle of a text' => ["<script>x = 'a {{js:name}}'</script>", 'adds quotes itself'];
        yield 'text with an escaped quote' => ['<script>x = "a\\"{{js:id}} {{js:name}}"</script>', 'adds quotes itself'];
        yield 'template text' => ['<script>x = `${a} {{js:name}}`</script>', 'adds quotes itself'];
        yield 'template text after an expression' => ['<script>x = `${ {a: 1} } {{js:name}}`</script>', 'adds quotes itself'];
        yield 'text after a comment' => ["<script>/* it's */ // it's */ \"\n x = 'a {{js:name}}'</script>", 'adds quotes itself'];
        yield 'text after a regular expression' => ['<script>a = /"/; x = "b {{js:name}}"</script>', 'adds quotes itself'];
        yield 'text after a division' => ['<script>a = b / 2; c = "/ {{js:name}}"</script>', 'adds quotes itself'];
        yield 'event' => ['<a onclick="buy({{id}})">', 'in onclick write {{js:id}}'];
        yield 'text in an event' => ['<a onclick="buy(\'{{js:name}}\')">', 'adds quotes itself'];
        yield 'encoded text in an event' => ['<a onclick="buy(&quot;a {{js:name}}&quot;)">', 'adds quotes itself'];
        yield 'address' => ['<a class="x" HREF="{{bad}}">', 'in href write {{url:bad}}'];
        yield 'address after a space' => ['<a href=" {{bad}}">', 'in href write {{url:bad}}'];
        yield 'address after another value' => ['<a href="{{url:nothing}}{{bad}}">', 'in href write {{url:bad}}'];
        yield 'address with js' => ['<a href="{{js:path}}">', 'in href write {{url:path}}'];
        yield 'address with code' => ['<a href="java&#10;script:f({{id}})">', 'a value in an address with code is not safe'];
        yield 'style' => ['<p style="color: {{name}}">', 'a value in style is not safe'];
        yield 'style element' => ['<style>p { color: {{name}} }</style>', 'inside <style> is not safe'];
        yield 'no quotes' => ['<p title={{name}}>', 'must be in quotes, for example title="{{name}}"'];
        yield 'no quotes, later part' => ['<p title=a{{name}}>', 'must be in quotes'];
        yield 'attribute' => ['<input {{name}}>', 'must be in quotes'];
        yield 'part of a name' => ['<p data-{{name}}="x">', 'must be in quotes'];
        yield 'tag' => ['<{{name}}>', 'must be in quotes'];
        yield 'js in a text' => ['<p>{{js:name}}</p>', 'js: works only inside <script> and in attributes'];
        yield 'raw js' => ['<script>{!! js:name !!}</script>', 'js: works only in {{ }}.'];
        yield 'missing value' => ['<script>{{js:other}}</script>', 'write {{js:other ?? "text"}}'];
    }

    #[DataProvider('wrongPlaces')]
    public function testUnsafePlaceThrowsAndTellsWhatToWrite(string $html, string $message): void
    {
        $this->expectException(QuickException::class);
        $this->expectExceptionMessage($message);
        new Quick()->render($html, self::VALUES);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function addresses(): iterable
    {
        foreach (['', '/', '/a/b?x=1#y', 'produkt/7', '?page=2', '#top', '/a:b', 'http://a.example', 'HTTPS://a.example', 'mailto:a@example.com', 'tel:+48123'] as $url) {
            yield "good {$url}" => [$url, null];
        }
        yield 'script' => ['javascript:alert(1)', 'starts with "javascript:"'];
        yield 'script in capitals after spaces' => ["  JavaScript:alert(1)", 'starts with "JavaScript:"'];
        yield 'script with a line break' => ["java\nscript:alert(1)", 'hidden character'];
        yield 'script with a hidden first character' => ["\x01javascript:alert(1)", 'hidden character'];
        yield 'script with a space' => ['javascript :alert(1)', 'starts with'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>', 'starts with "data:"'];
        yield 'another site' => ['//evil.example', 'leads to another site'];
        yield 'another site with a backslash' => ['/\\evil.example', 'leads to another site'];
    }

    #[DataProvider('addresses')]
    public function testOnlySafeAddressesAreAccepted(string $url, ?string $problem): void
    {
        if ($problem !== null) {
            $this->expectException(QuickException::class);
            $this->expectExceptionMessage($problem);
        }

        self::assertSame('<a href="' . \htmlspecialchars($url) . '">', new Quick()->render('<a href="{{url:u}}">', ['u' => $url]));
    }

    public function testPlainTextIsNotChecked(): void
    {
        $quick = new Quick();

        self::assertSame('Jan <a&b> "x"', $quick->render('{{a}} <{{b}}> {{js:c}}', ['a' => 'Jan', 'b' => 'a&b', 'c' => 'x'], escapeHtml: false));
        self::assertSame('"2026-12-26 10:30"', $quick->render('{{js:day}}', ['day' => new DateTimeImmutable('2026-12-26 10:30')], escapeHtml: false));
    }

    public function testViewIsCheckedAcrossPhpCodeAndNamesTheLine(): void
    {
        $directory = \dirname(__DIR__, 3) . '/runtime/temp/quick_' . \bin2hex(\random_bytes(6));
        \mkdir($directory, 0777, true);
        $view = "{$directory}/view.php";

        try {
            \file_put_contents($view, "<p>{{id}}</p>\n<script>\nlet a = <?= 1 ?>;\n<?php if (true): ?>\nb = {{id}};\n<?php endif ?></script>");
            try {
                QuickCompiler::compile($view, "{$directory}/cache");
                self::fail('A value for JavaScript was not checked.');
            } catch (QuickException $e) {
                self::assertStringContainsString("{{id}} in {$view} on line 5 cannot be filled in: inside <script> write {{js:id}}.", $e->getMessage());
            }
            self::assertDirectoryDoesNotExist("{$directory}/cache");

            \file_put_contents($view, '<a class="<?= 1 ?>" title=<?= 1 ?>{{id}}>');
            $this->expectExceptionMessage('must be in quotes');
            QuickCompiler::compile($view, "{$directory}/cache");
        } finally {
            \unlink($view);
            \rmdir($directory);
        }
    }
}
