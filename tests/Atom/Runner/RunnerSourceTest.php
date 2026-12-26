<?php

declare(strict_types=1);

namespace Tests\Atom\Runner;

use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerSource;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunnerSourceTest extends TestCase
{
    public function testPartsOfATemplate(): void
    {
        $source = new RunnerSource(<<<'VIEW'
            {{-- @include('comment') <x-comment/> --}}
            @extends('Layouts.shop')
            @section('body') @include('shop.row', ['a' => 1]) @includeIf('maybe') @@include('text')
            <x-form.input name="a"/> <script>"<x-script>"</script> <!-- <x-old/> -->
            @verbatim @include('raw') @endverbatim <?php $a = "@include('php')" ?> @include($chosen)
            @endsection
            VIEW);

        self::assertSame('Layouts.shop', $source->layout());
        self::assertSame(
            [['@extends', 'Layouts.shop', 2], ['@include', 'shop.row', 3], ['<x-form.input>', 'Components/form/input', 4]],
            \array_map(\array_values(...), $source->parts()),
        );
        self::assertSame(['body'], \array_column($source->names('section'), 'name'));
    }

    public function testValuesNeededFromOutside(): void
    {
        $template = <<<'VIEW'
            {{ $title }} {{user.name}} {{t:a.b}} {{atom.year}} {{config:app.name}} {{note ?? "x"}} {{ $more ?? '' }}
            @foreach ($items as $key => ['id' => $id]){{ $key }}{{ $id }}{{ $loop->index }}{{id}}@endforeach
            @php($sum = 1){{ $sum }} {{ implode(',', array_map(fn($one) => $one . $end, $list)) }}
            @error($model, 'a'){{ $message }}@enderror @isset($last) {{ $slot }} @endisset
            VIEW;

        $values = RunnerSource::values(RunnerCompiler::compile($template, 'a'));
        \ksort($values);
        self::assertSame(
            ['end' => false, 'items' => false, 'last' => true, 'list' => false, 'model' => false, 'more' => true, 'note' => true, 'title' => false, 'user' => false],
            $values,
        );
        self::assertSame(['size' => true, 'userName' => false], new RunnerSource("@props(['size' => 'm', 'user-name'])")->props());
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function heads(): iterable
    {
        yield 'new' => ['<p>a</p>', ['title' => "'A'"], "@head([\n    'title' => 'A',\n])\n<p>a</p>"];
        yield 'empty file' => ['', ['title' => "'A'"], "@head([\n    'title' => 'A',\n])\n"];
        yield 'behind the layout' => ["@extends('a', ['b' => ')'])\n<p>a</p>", ['title' => "'A'"], "@extends('a', ['b' => ')'])\n@head([\n    'title' => 'A',\n])\n<p>a</p>"];
        yield 'behind a comment' => ["{{-- @head(['x' => 1]) --}}\na", ['title' => '$a'], "{{-- @head(['x' => 1]) --}}\n@head([\n    'title' => \$a,\n])\na"];
        yield 'changed' => ["a\n@head(['title' => t('a, b)'), \"robots\" => 'x'])\nb", ['title' => "'A'"], "a\n@head([\n    'title' => 'A',\n])\nb"];
        yield 'removed' => ["a\n@head(['title' => 'A'])\nb", [], "a\nb"];
        yield 'Windows line ends' => ["@extends('a')\r\nb", ['title' => "'A'"], "@extends('a')\r\n@head([\r\n    'title' => 'A',\r\n])\r\nb"];
        yield 'nothing' => ['@head', [], '@head'];
    }

    /**
     * @param array<string, string> $entries
     */
    #[DataProvider('heads')]
    public function testChangesHead(string $before, array $entries, string $after): void
    {
        $changed = new RunnerSource($before)->withHead($entries);

        self::assertSame($after, $changed);
        self::assertSame($entries, new RunnerSource($changed)->head());
    }

    public function testReadsHead(): void
    {
        self::assertSame(
            ['title' => "t('a, b)')", 'robots' => "\$a ? 'x' : 'y'"],
            new RunnerSource("@head([ 'title' => t('a, b)'), \"robots\" => \$a ? 'x' : 'y', ])")->head(),
        );
        self::assertTrue(new RunnerSource("@head(['title' => 'A'])<head>@head</head>")->printsHead());
        self::assertTrue(new RunnerSource('@head()')->printsHead());
        self::assertFalse(new RunnerSource("@head(['title' => 'A']) @header {{-- @head --}} @@head")->printsHead());
    }

    #[DataProvider('unreadableHeads')]
    public function testHeadThatCannotBeChangedSafely(string $template): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('by hand');
        new RunnerSource($template)->head();
    }

    /**
     * @return iterable<array{string}>
     */
    public static function unreadableHeads(): iterable
    {
        yield ['@head($values)'];
        yield ["@head(['title' => 'A'] + \$more)"];
        yield ["@head([...\$more, 'title' => 'A'])"];
        yield ["@if (\$a)@head(['title' => 'A'])@else @head(['title' => 'B'])@endif"];
    }

    public function testValuesWrittenInTerminal(): void
    {
        self::assertSame("t('cart.title')", RunnerSource::code('t:cart.title'));
        self::assertSame("\$product->name", RunnerSource::code('$product->name'));
        self::assertSame("\$a['b']", RunnerSource::code("\$a['b']"));
        self::assertSame("'\$a; exit()'", RunnerSource::code('$a; exit()'));
        self::assertSame("'It\\'s \\\\ 5 \$'", RunnerSource::code("It's \\ 5 \$"));
        self::assertSame('{{t:cart.title}}', RunnerSource::html('t:cart.title'));
        self::assertSame('{{ $a }}', RunnerSource::html('$a'));
        self::assertSame('Bread &amp; &lt;b&gt;', RunnerSource::html('Bread & <b>'));
        self::assertSame("{{ 'a@b {{c}}' }}", RunnerSource::html('a@b {{c}}'));
    }

    public function testGuessesTitleAndDescription(): void
    {
        $guess = static fn(string $template): array => new RunnerSource($template)->guessHead();

        self::assertSame(['title' => "'Buty zimowe'", 'description' => "'Tanie & ciepłe'"], $guess("<h1>Buty\n <b>zimowe</b></h1>@foreach (\$a as \$b)<p>x</p>@endforeach<p></p><p>{{ \$b }}</p><p>Tanie &amp; ciepłe</p>"));
        self::assertSame(['title' => "t('a.b')"], $guess('<h1>{{t:a.b}}</h1><p>@include("x")</p>'));
        self::assertSame(['title' => '$a->name'], $guess('<h1>{{ $a->name }}</h1><p>Hello {{ $a }}</p>'));
        self::assertSame([], $guess('{{-- <h1>a</h1> --}}<h1>{{ strtoupper($a) }}</h1>'));
        self::assertSame(162, \strlen($guess('<p>' . \str_repeat('word ', 60) . '</p>')['description'] ?? '') - \strlen('…') + 1);
    }
}
