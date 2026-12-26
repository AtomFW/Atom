<?php

declare(strict_types=1);

namespace Tests\Atom\Runner;

use ArrayIterator;
use Atom\Atom;
use Atom\Config\Config;
use Atom\Exception\ForbiddenException;
use Atom\Model;
use Atom\Quick\QuickException;
use Atom\Runner\Runner;
use Atom\Runner\RunnerException;
use Atom\Support\DataRegistry;
use Atom\View;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

final class RunnerTest extends TestCase
{
    private string $root;
    private string $previousRoot;
    private ?Atom $previousApp = null;
    private mixed $previousConfig;

    protected function setUp(): void
    {
        $this->root = \dirname(__DIR__, 3) . '/runtime/temp/runner_test_' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/resources/Views', 0777, true);
        $this->previousRoot = Atom::$ROOT_DIR ?? '';
        $this->previousApp = isset(Atom::$app) ? Atom::$app : null;
        $this->previousConfig = self::configStore()->getValue();
        $this->configure();

        $app = new ReflectionClass(Atom::class)->newInstanceWithoutConstructor();
        $app->layout = 'main';
        $app->controller = null;
        $app->data = new DataRegistry();
        $app->runner = new Runner();
        $app->view = new View(runner: $app->runner);
        Atom::$ROOT_DIR = $this->root . '/';
        Atom::$app = $app;
        $this->file('Layouts/main.php', '<main>{{content}}</main>');
    }

    protected function tearDown(): void
    {
        self::configStore()->setValue(null, $this->previousConfig);
        Atom::$ROOT_DIR = $this->previousRoot;
        if ($this->previousApp !== null) {
            Atom::$app = $this->previousApp;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($this->root);
    }

    // ---- Values ----

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function values(): iterable
    {
        yield 'variable' => ['<p>{{ $name }}</p>', '<p>Ola &amp; &lt;b&gt;</p>'];
        yield 'Quick key' => ['<p>{{name}}</p>', '<p>Ola &amp; &lt;b&gt;</p>'];
        yield 'raw' => ['{!! $name !!}|{!! name !!}', 'Ola & <b>|Ola & <b>'];
        yield 'function' => ['{{ strtoupper($name) }} {{ count($items) }} {{ strlen("abc") }}', 'OLA &amp; &lt;B&gt; 3 3'];
        yield 'closing brackets in a text' => ['{{ "}}" . $n }}', '}}5'];
        yield 'braces in PHP' => ['{{ match (true) { $n > 3 => "big", default => "small" } }}', 'big'];
        yield 'missing with a text' => ['{{ $none ?? "brak" }} {{none ?? "brak"}}', 'brak brak'];
        yield 'Quick path' => ['{{items.0}} {{items.last}} {{items.count}} {{user.name}} {{user.(nick|name)}}', 'a c 3 Jan Jan'];
        yield 'name that is not a variable' => ['{{page.title}}', 'Sklep'];
        yield 'for JavaScript template' => ['@{{ name }} {{{ name }}} @{{ $x }}', '{{ name }} {{{ name }}} {{ $x }}'];
        yield 'verbatim' => ['@verbatim {{ name }} @if (x) @endverbatim', ' {{ name }} @if (x) '];
        yield 'comment' => ['a{{-- {{ $none }} <?php echo 1 ?> @if --}}b', 'ab'];
        yield 'address' => ['ola@if.pl a@{{user.name}}', 'ola@if.pl a@Jan'];
        yield 'unknown directive' => ['@media (max-width: 5px) @click @foo(1)', '@media (max-width: 5px) @click @foo(1)'];
        yield 'escaped directive' => ['@@if (1) @@foo', '@if (1) @@foo'];
        yield 'words of JavaScript comments' => ['<script>/** @default 5 @empty @break */</script>', '<script>/** @default 5 @empty @break */</script>'];
        yield 'Alpine attribute' => ['<i @error="x()" @class="y"></i>', '<i @error="x()" @class="y"></i>'];
        yield 'line breaks' => ["{{ \$n }}\n{{n}}\r\n\n{{ \$n }}", "5\n5\r\n\n5"];
        yield 'script' => ['<script>f({{js: $name}}, {{js:items}}, @json($n))</script>', '<script>f("Ola \u0026 \u003Cb\u003E", ["a","b","c"], 5)</script>'];
        yield 'event' => ['<a onclick="f({{js: $user}})">', '<a onclick="f({&quot;name&quot;:&quot;Jan&quot;})">'];
        yield 'address in href' => ['<a href="{{url: $link}}">', '<a href="/p?a=1&amp;b=2">'];
        yield 'PHP block' => ['@php $a = 2; @endphp{{ $a }}@php($b = $a * 2){{ $b }}<?php $c = 7 ?>{{ $c }}<?= $c ?>', '2477'];
        yield 'use' => ["@use('Atom\\Runner\\Runner', 'R')@use(Atom\\View){{ R::class }} {{ View::class }}", 'Atom\Runner\Runner Atom\View'];
        yield 'ready HTML' => ['{{ runner()->html("<b>x</b>") }}<i title="{{ runner()->html("\"x") }}">', '<b>x</b><i title="&quot;x">'];
    }

    #[DataProvider('values')]
    public function testWritesValues(string $template, string $expected): void
    {
        self::assertSame($expected, $this->show($template));
    }

    public function testValuesTypedByVisitorsAreNeverRead(): void
    {
        $typed = '{{user.name}} {{ $n }} @if (1) {{content}} {{headTitle}} <x-box> <?= 5 ?>';
        $this->file('Layouts/main.runner.php', '<title>@yield("title")</title>{{content}}@stack("s")');
        $this->file('p.runner.php', '@section("title", $typed){{ $typed }}{{typed}}<?= htmlspecialchars($typed) ?>@push("s"){{typed}}@endpush');

        $text = \htmlspecialchars($typed);
        self::assertSame("<title>{$text}</title>{$text}{$text}{$text}{$text}", Atom::$app->view->renderView('p', ['typed' => $typed, 'n' => 1]));
    }

    // ---- Conditions and loops ----

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function conditions(): iterable
    {
        yield 'if' => ['@if ($n > 9)a@elseif ($n === 5)b@else c@endif', 'b'];
        yield 'brackets in texts' => ['@if (in_array(")", [")", "("]) && $n)a@endif', 'a'];
        yield 'unless' => ['@unless ($n)a@else b@endunless', ' b'];
        yield 'isset and empty' => ['@isset($none)a@endisset@isset($n)b@endisset@empty($none)c@endempty', 'bc'];
        yield 'switch' => ["@switch(\$n)\n    {{-- x --}}\n  @case(1) a @break\n  @case(4) @case(5) b @break\n @default c\n@endswitch", ' b '];
        yield 'environment' => ['@env("test", "local")a@endenv@production b@endproduction', 'a'];
        yield 'guest' => ['@auth a@else b@endauth@guest c@endguest', ' b c'];
        yield 'foreach' => ['@foreach ($items as $i => $item){{ $i }}{{ $item }}{{item}}{{loop.iteration}}@if (!$loop->last),@endif@endforeach', '0aa1,1bb2,2cc3'];
        yield 'break and continue' => ['@foreach ($items as $x)@continue($x === "a"){{ $x }}@break@endforeach', 'b'];
        yield 'continue inside switch' => ['@foreach ($items as $x)@switch($x)@case("b")@continue@endswitch{{ $x }}@endforeach', 'ac'];
        yield 'forelse' => ['@forelse ($items as $x){{ $x }}@empty-@endforelse@forelse ([] as $x){{ $x }}@empty none@endforelse', 'abc none'];
        yield 'forelse without empty' => ['@forelse ($items as $x){{ $x }}@endforelse', 'abc'];
        yield 'nested loops' => [
            '@foreach ([[1, 2], [3]] as $row)@foreach ($row as $x){{ $loop->parent->iteration }}{{ $loop->depth }}{{ $x }} @endforeach{{ $loop->iteration }};@endforeach{{ $loop === null ? "end" : "" }}',
            '121 122 1;223 2;end',
        ];
        yield 'for and while' => ['@for ($i = 0; $i < 3; $i++){{ $i }}@endfor@while ($i-- > 1){{ $i }}@endwhile', '01221'];
        yield 'destructuring' => ['@foreach ([["id" => 1, "n" => "x"]] as ["id" => $id, "n" => $n]){{ $id }}{{ $n }}@endforeach', '1x'];
        yield 'once' => ['@foreach ($items as $x)@once a@endonce@endforeach', ' a'];
    }

    #[DataProvider('conditions')]
    public function testChoosesAndRepeats(string $template, string $expected): void
    {
        self::assertSame($expected, $this->show($template));
    }

    public function testLoopKnowsItsLastElementAlsoForGenerators(): void
    {
        $generator = (static function () {
            yield 'x' => 1;
            yield 'y' => 2;
        })();
        $template = '@foreach ($list as $k => $v){{ $k }}{{ $v }}{{ $loop->first ? "F" : "" }}{{ $loop->last ? "L" : "" }}{{ $loop->odd ? "o" : "e" }}{{ $loop->remaining ?? "?" }} @endforeach';

        self::assertSame('x1Fo? y2Le? ', $this->show($template, ['list' => $generator]));
        self::assertSame('01Fo1 12Le0 ', $this->show($template, ['list' => new ArrayIterator([1, 2])]));
    }

    // ---- Layouts ----

    public function testLayoutOfTheControllerCanBeAPhpFileOrATemplate(): void
    {
        $this->file('p.runner.php', '@section("title", $n)<p>{{ $n }}</p>');
        self::assertSame('<main><p>5</p></main>', Atom::$app->view->renderView('p', ['n' => 5]));

        $this->file('Layouts/main.runner.php', '<title>@yield("title", "Shop")</title><b>{{n}}</b>{{content}}');
        self::assertSame('<title>5</title><b>5</b><p>5</p>', Atom::$app->view->renderView('p', ['n' => 5]));

        $this->file('old.php', '<i>{{n}}</i>');
        self::assertSame('<title>Shop</title><b>5</b><i>5</i>', Atom::$app->view->renderView('old', ['n' => 5]));
    }

    public function testExtendsSectionsAndStacks(): void
    {
        $this->file('Layouts/base.runner.php', '<head>@stack("css")</head>@section("menu")<i>base</i>@show @yield("body")@include("foot")@stack("js")');
        $this->file('Layouts/shop.runner.php', "@extends('Layouts.base')\n@section('body')[@yield('inner', 'none') {{ \$kind }}]@endsection");
        $this->file('foot.runner.php', '@push("css")<style></style>@endpush foot');
        $this->file('p.runner.php', <<<'VIEW'
            @extends('Layouts.shop', ['kind' => 'big'])
            @section('menu')<b>own</b>@parent @endsection
            @section('inner')<p>{{ $n }}</p>@endsection
            @push('js')2@endpush @prepend('js')1@endprepend
            @pushOnce('js')3@endPushOnce
            VIEW);

        self::assertSame(
            '<head><style></style></head><b>own</b><i>base</i>  [<p>5</p> big] foot123',
            Atom::$app->view->renderViewOnly('p', ['n' => 5]),
        );
    }

    public function testExtendsWorksWithAPhpLayout(): void
    {
        $this->file('Layouts/plain.php', '<u><?= $n ?>{{n}}</u>{{content}}');
        $this->file('p.runner.php', "@extends('Layouts/plain')\n<p>x</p>");

        self::assertSame('<u>55</u><p>x</p>', Atom::$app->view->renderView('p', ['n' => 5]));
    }

    public function testTextOutsideSectionsIsNotLost(): void
    {
        $this->file('Layouts/x.runner.php', '@yield("a")');
        $this->file('p.runner.php', '@extends("Layouts.x")@section("a")1@endsection lost');

        $this->expectException(RunnerException::class);
        $this->expectExceptionMessage('has no {{content}}');
        Atom::$app->view->renderView('p');
    }

    public function testHasSection(): void
    {
        $this->file('Layouts/x.runner.php', '@hasSection("a")A@endif@sectionMissing("b")B@else C@endif{{content}}');
        $this->file('p.runner.php', '@extends("Layouts.x")@section("a", "1")');

        self::assertSame('AB', Atom::$app->view->renderView('p'));
    }

    // ---- Parts and components ----

    public function testIncludes(): void
    {
        $this->file('item.runner.php', '[{{ $n }}{{ $x ?? "-" }}]');
        $this->file('plain.php', '(<?= $n ?>{{x}})');
        $this->file('one.runner.php', '{{ $key }}{{ $one }}{{ $loop->last ? "!" : "" }}');

        self::assertSame('[5-][57][8-](51)', $this->show('@include("item")@include("item", ["x" => 7])@include("item", ["n" => 8], )@include("plain", ["x" => 1])'));
        self::assertSame('[5-][5-]', $this->show('@includeIf("missing")@includeIf("item")@includeWhen($n > 9, "item")@includeUnless($n > 9, "item")'));
        self::assertSame('[5-]', $this->show('@includeFirst(["missing", "item"])'));
        self::assertSame('0a1b2c![5-]', $this->show('@each("one", $items, "one")@include("item")'));
        $this->file('none.runner.php', 'none');
        self::assertSame('none', $this->show('@each("one", [], "one", "none")'));
        $this->file('shop/cart.runner.php', 'cart');
        self::assertSame('cartcart', $this->show('@include("shop.cart")@include("shop/cart")'));
    }

    public function testComponents(): void
    {
        $this->file('Components/alert.runner.php', <<<'VIEW'
            @props(['type' => 'info', 'userName'])
            <div @attributes(['class' => "alert-{$type}", 'role' => 'alert'])>@isset($title)<b>{{ $title }}</b>@endisset{{ $slot }}|{{userName}}</div>
            VIEW);
        $this->file('Components/form/input.runner.php', '<input {{ $attributes }}>');

        self::assertSame(
            '<div class="alert-error big" role="alert" id="a&amp;b"><b>T <i>5</i></b><p>Hi</p>|Ola &amp; &lt;b&gt;</div>',
            $this->show('<x-alert type="error" class="big" id="a&amp;b" :user-name="$name"><x-slot:title>T <i>{{ $n }}</i></x-slot><p>Hi</p></x-alert>'),
        );
        self::assertSame(
            '<div class="alert-info" role="alert">|Jan 5</div>',
            $this->show("<x-alert\n   user-name=\"{{user.name}} {{ \$n }}\"\n/>"),
        );
        self::assertSame(
            '<input name="q" value="&quot;&gt;" required data-x="5">',
            $this->show('<x-form.input name="q" :value="\'&quot;>\'" required :disabled="false" data-x="{{ $n }}"/>', ['n' => 5]) |> self::decodeOnce(...),
        );
        self::assertSame(
            '<div class="alert-x" role="alert">s|J</div>',
            $this->show('@component("Components.alert", ["type" => "x", "userName" => "J"])s@endcomponent'),
        );
    }

    /**
     * The value above is written with `&quot;` in the PHP code of the attribute, so it is escaped twice.
     */
    private static function decodeOnce(string $html): string
    {
        return \str_replace('&amp;quot;', '&quot;', $html);
    }

    public function testComponentPassesItsAttributesFurther(): void
    {
        $this->file('Components/inner.runner.php', '<a {{ $attributes->merge(["class" => "in"]) }}>{{ $slot }}</a>');
        $this->file('Components/outer.runner.php', '<x-inner {{ $attributes }} title="t">{{ $slot }}</x-inner>');

        self::assertSame('<a class="in x" href="/p" title="t"><b>s</b></a>', $this->show('<x-outer class="x" :href="$link"><b>s</b></x-outer>', ['link' => '/p']));
        $this->assertFails(QuickException::class, 'starts with "javascript:"', '<x-outer :href="$link">s</x-outer>', ['link' => 'javascript:x()']);
        $this->assertFails(RunnerException::class, 'onclick is not safe', '<x-outer onclick="f({{ $link }})">s</x-outer>', ['link' => '1']);
        self::assertSame('<a class="in" onclick="f()" title="t">s</a>', $this->show('<x-outer onclick="f()">s</x-outer>'));
    }

    public function testComponentTagsInsideScriptsStay(): void
    {
        self::assertSame('<script>"<x-alert>"</script><!-- <x-alert> -->', $this->show('<script>"<x-alert>"</script><!-- <x-alert> -->'));
    }

    // ---- Forms ----

    public function testForms(): void
    {
        $model = new class () extends Model {
            public string $email = 'x"y';

            public function rules(): array
            {
                return [];
            }
        };
        $model->addError('email', 'Wrong <address>');

        self::assertSame(
            '<option selected>|<input checked  required>|<p class="a c&quot;">',
            $this->show('<option @selected($n === 5)>|<input @checked(true) @disabled(false) @required($n)>|<p @class(["a", "b" => false, "c\"" => $n])>'),
        );
        self::assertSame('old|Wrong &lt;address&gt;|old', $this->show('{{ $message }}|@error($model, "email"){{ $message }}@else ok@enderror|{{ $message }}', ['model' => $model, 'message' => 'old']));
        self::assertStringContainsString('value="x&quot;y"', $this->show('@field($model, "email")', ['model' => $model]));
        self::assertSame('', $this->show('@csrf'));
    }

    // ---- Own directives ----

    public function testOwnDirectivesAndConditions(): void
    {
        Atom::$app->runner
            ->directive('price', static fn(float $price, string $currency = 'zł'): string => \number_format($price, 2, ',', ' ') . " {$currency}")
            ->directive('badge', static fn(string $text) => \runner()->html("<b>{$text}</b>"))
            ->directive('year', static fn(): int => 2026)
            ->if('big', static fn(int $number): bool => $number > 3);

        self::assertSame('5,00 zł 5,00 &lt;€&gt; <b>x</b> 2026', $this->show('@price($n) @price($n, "<€>") @badge("x") @year'));
        self::assertSame('yes no', $this->show('@big($n)yes@endbig @big(1)yes@else<!-- -->@endbig') |> (static fn(string $html): string => \str_replace('<!-- -->', 'no', $html)));

        foreach (['if', 'price', 'endbig', 'Wrong', 'a-b'] as $name) {
            try {
                Atom::$app->runner->directive($name, static fn(): string => '');
                self::fail("The name {$name} was accepted.");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($name, $e->getMessage());
            }
        }
    }

    // ---- Mistakes ----

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'open if' => ["a\n@if (1)\nb", 2, '@if has no @endif'];
        yield 'crossed' => ["@if (1)\n@foreach (\$items as \$x)\n@endif", 3, '@endif cannot stand here, because @foreach from line 2 needs @endforeach first'];
        yield 'closes nothing' => ["\n\n@endif", 3, '@endif closes nothing'];
        yield 'else' => ["@foreach (\$items as \$x)\n@else\n@endforeach", 2, '@else does not belong to any condition'];
        yield 'no value' => ["\n@if\n@endif", 2, '@if needs a value'];
        yield 'open bracket' => ["\n@if (1", 2, '@if has no closing bracket'];
        yield 'no as' => ["\n@foreach (\$items)", 2, 'needs a list and a variable'];
        yield 'PHP syntax' => ["\n\n@if (1 +)\n@endif", 3, 'syntax error'];
        yield 'PHP syntax after a long tag' => ["<x-a\n b='1'\n/>\n{{ \$a b }}", 4, 'syntax error'];
        yield 'comment' => ["\n{{-- a", 2, 'has no --}}'];
        yield 'verbatim' => ["\n@verbatim", 2, '@verbatim has no @endverbatim'];
        yield 'switch' => ["@switch(1)\n text\n@endswitch", 2, 'After @switch'];
        yield 'component tag' => ["\n<x-a>\n<x-b>\n</x-a>", 4, '</x-a> cannot stand here, because <x-b> from line 3 needs </x-b> first'];
        yield 'attribute' => ["\n<x-a b=c/>", 2, 'has an attribute that cannot be read'];
        yield 'yield in script' => ["\n<script>@yield('js')</script>", 2, '@yield cannot stand inside <script>'];
        yield 'include in script' => ["\n<script>@include('js')</script>", 2, '@include cannot stand inside <script>'];
        yield 'class outside a tag' => ["\n@class(['a'])", 2, '@class works only inside a tag'];
        yield 'slot' => ["\n@slot('a')x@endslot", 2, '@slot works only directly inside a component'];
        yield 'runtime' => ["\n\n{{ \$n->missing() }}", 3, 'Call to a member function missing() on int'];
        yield 'runtime after changes' => ["@if (\$n)\n{{-- a\n b --}}\n@switch(\$n)\n\n@case(5)\n{{ \$n }}\n@endswitch\n@endif\n{{ none() }}", 10, 'undefined function none()'];
        yield 'loop' => ["\n@foreach (\$n as \$x)@endforeach", 0, 'A loop needs a list, but got int'];
    }

    #[DataProvider('mistakes')]
    public function testMistakesShowTheLineOfTheTemplate(string $template, int $line, string $message): void
    {
        $level = \ob_get_level();
        try {
            $this->show($template);
            self::fail('The mistake was not noticed.');
        } catch (RunnerException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            if ($line > 0) {
                self::assertStringEndsWith('page.runner.php', $e->getFile());
                self::assertSame($line, $e->getLine(), $e->getMessage());
            }
        }
        self::assertSame($level, \ob_get_level());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsafePlaces(): iterable
    {
        yield 'script' => ['<script>var a = {{ $n }}</script>', '{{js:$n}}'];
        yield 'script, key' => ['<script>var a = {{n}}</script>', '{{js:n}}'];
        yield 'event' => ['<a onclick="f({{ $n }})">', '{{js:$n}}'];
        yield 'address' => ['<a href="{{ $n }}">', '{{url:$n}}'];
        yield 'style' => ['<a style="color:{{ $n }}">', 'is not safe'];
        yield 'no quotes' => ['<a title={{ $n }}>', 'must be in quotes'];
        yield 'after else' => ['<div @if ($n) title="a" @else title={{ $n }} @endif>', 'must be in quotes'];
        yield 'branch that closes the script' => ['<script>@if ($n) </script> @else {{ $n }} @endif', '{{js:$n}}'];
        yield 'js outside a script' => ['<p>{{js: $n}}</p>', 'works only inside <script>'];
        yield 'missing key' => ['<p>{{missing.name}}</p>', 'no value was given'];
        yield 'missing key in a loop' => ['@foreach ($items as $item){{item.name}}@endforeach', '"item" is a text'];
    }

    #[DataProvider('unsafePlaces')]
    public function testQuickGuardsUnsafePlacesAndMissingValues(string $template, string $message): void
    {
        $this->assertFails(QuickException::class, $message, $template);
    }

    public function testOtherExceptionsAreNotChanged(): void
    {
        $this->file('page.runner.php', '@section("a")@php throw new Atom\Exception\ForbiddenException(); @endphp @endsection');
        $level = \ob_get_level();
        try {
            Atom::$app->view->renderViewOnly('page');
            self::fail('Nothing was thrown.');
        } catch (ForbiddenException) {
            self::assertSame($level, \ob_get_level());
        }
    }

    public function testChangedTemplateIsPreparedAgain(): void
    {
        self::assertSame('1', $this->show('1{{-- --}}'));
        self::assertSame('22', $this->show('22{{-- --}}'));
        self::assertSame('5', $this->show('{{ $n }}'));
        self::assertSame('5', $this->show('{{ $n }}'));
    }

    public function testQuickCanBeOff(): void
    {
        $this->configure(['quick' => ['on' => false]]);
        Atom::$app->view = new View();

        self::assertSame('5 {{n}}', $this->show('{{ $n }} {{n}}'));
        self::assertSame('<main>5</main>', Atom::$app->view->renderView('page', ['n' => 5]) |> (static fn(string $html): string => \str_replace(' {{n}}', '', $html)));
    }

    public function testDumpWorksOnlyWhileDebugging(): void
    {
        self::assertSame('', $this->show('@dump($n)'));
        $this->configure(['app' => ['debug' => true]]);
        self::assertSame('<pre>&lt;b&gt;</pre>', $this->show('@dump("<b>")'));
    }

    // ---- Tools ----

    /**
     * @param array<string, mixed> $values
     */
    private function show(string $template, array $values = []): string
    {
        $this->file('page.runner.php', $template);

        return Atom::$app->view->renderViewOnly('page', [
            'name' => 'Ola & <b>', 'n' => 5, 'items' => ['a', 'b', 'c'], 'user' => ['name' => 'Jan'], 'page.title' => 'Sklep', 'link' => '/p?a=1&b=2',
            ...$values,
        ]);
    }

    /**
     * @param class-string<Throwable> $class
     * @param array<string, mixed> $values
     */
    private function assertFails(string $class, string $message, string $template, array $values = []): void
    {
        try {
            $this->show($template, $values);
        } catch (Throwable $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());
            self::assertStringContainsString($message, $e->getMessage());
            return;
        }
        self::fail('Nothing was thrown.');
    }

    private function file(string $name, string $text): void
    {
        $file = $this->root . '/resources/Views/' . $name;
        if (!\is_dir(\dirname($file))) {
            \mkdir(\dirname($file), 0777, true);
        }
        \file_put_contents($file, $text);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function configure(array $changes = []): void
    {
        self::configStore()->setValue(null, [...['app' => ['name' => 'Sklep', 'env' => 'test'], 'quick' => []], ...$changes]);
    }

    private static function configStore(): ReflectionProperty
    {
        return new ReflectionProperty(Config::class, 'from');
    }
}
