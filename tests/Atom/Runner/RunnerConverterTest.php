<?php

declare(strict_types=1);

namespace Tests\Atom\Runner;

use Atom\Atom;
use Atom\Runner\RunnerConverter;
use Atom\Runner\RunnerException;
use Atom\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Kernel\TestApplication;

/**
 * A template made of a PHP view shows the same page.
 */
final class RunnerConverterTest extends TestCase
{
    use TestApplication;

    private string $rootBefore = '';

    protected function setUp(): void
    {
        $this->rootBefore = Atom::$ROOT_DIR;
        $this->startApplication(null);
        Atom::$ROOT_DIR = $this->appDirectory;
        \mkdir($this->appDirectory . '/resources/Views', recursive: true);
    }

    protected function tearDown(): void
    {
        Atom::$ROOT_DIR = $this->rootBefore;
    }

    /**
     * @return iterable<string, array{string, string}> PHP view and its template
     */
    public static function views(): iterable
    {
        yield 'condition with colons' => [
            "<?php if (\$a > 1): ?>\n<b>x</b>\n<?php elseif (\$a === 1): ?>\ny\n<?php else : ?>\nz\n<?php endif; ?>\n",
            "@if(\$a > 1)\n<b>x</b>\n@elseif(\$a === 1)\ny\n@else\nz\n@endif\n",
        ];
        yield 'condition with brackets' => [
            "<?php if (\$a) { ?>x<?php } else if (!\$b) { ?>y<?php } elseif (\$c) { ?>q<?php } else { ?>z<?php } ?>",
            "@if(\$a)x@elseif(!\$b)y@elseif(\$c)q@else{!! '' !!}z@endif",
        ];
        yield 'loops' => [
            "<?php foreach (\$list as \$key => \$item): ?><?php if (\$key === 1) continue; ?><?= htmlspecialchars(\$item) ?>,<?php endforeach ?>\n"
                . "<?php for (\$i = 0; \$i < 3; \$i++) { ?><i></i><?php } ?><?php while (\$a-- > 0): ?>w<?php endwhile; ?>",
            "@foreach(\$list as \$key => \$item)@php\n    if (\$key === 1) continue;\n@endphp{{ \$item }},@endforeach\n"
                . "@for(\$i = 0; \$i < 3; \$i++)<i></i>@endfor@while(\$a-- > 0)w@endwhile",
        ];
        yield 'jumps' => [
            "<?php foreach (\$list as \$item): ?><?php if (\$item === 'b'): ?><?php continue; ?><?php endif ?><?= strtolower(\$item) ?><?php if (\$item === 'c') { ?>!<?php break; } ?><?php endforeach ?>",
            "@foreach(\$list as \$item)@if(\$item === 'b')@continue@endif{!! strtolower(\$item) !!}@if(\$item === 'c')!@break@endif@endforeach",
        ];
        yield 'choice' => [
            "<?php switch (\$a): case 1: ?>one<?php break; case 2: ?>two<?php break; default: ?>more<?php endswitch ?>",
            "@switch(\$a)@case(1)one@break@case(2)two@break@default{!! '' !!}more@endswitch",
        ];
        yield 'choice in a loop' => [
            "<?php foreach (\$list as \$x) { switch (\$x) { case 'a': ?>A<?php continue; case 'b': ?>B<?php continue 2; default: ?>-<?php } ?>;<?php } ?>",
            "@foreach(\$list as \$x)@switch(\$x)@case('a')A@break@case('b')B@continue(2)@default-@endswitch;@endforeach",
        ];
        yield 'values' => [
            "<p title=\"<?= htmlspecialchars(\$text, ENT_QUOTES, 'UTF-8') ?>\"><?php echo \\Atom\\Filter\\InputFilter::escapeHtml(\$text), ' - ', \$a; ?></p>",
            "<p title=\"{{ \$text }}\">{{ \$text }}{!! ' - ' !!}{!! \$a !!}</p>",
        ];
        yield 'address' => [
            "<a href=\"<?= htmlspecialchars(\$link) ?>\">a</a><a href=\"/x/<?= htmlspecialchars(\$text) ?>\">b</a>",
            "<a href=\"{{url: \$link}}\">a</a><a href=\"/x/{{ \$text }}\">b</a>",
        ];
        yield 'script' => [
            "<script>const a = <?= json_encode(\$list) ?>, b = '<?= htmlspecialchars(\$text) ?>';</script><i onclick=\"f(<?= json_encode(\$a) ?>)\"></i>",
            "<script>const a = {{js: \$list}}, b = '<?php echo htmlspecialchars(\$text); ?>';</script><i onclick=\"f({{js: \$a}})\"></i>",
        ];
        yield 'tag without quotes' => [
            "<option value=<?= htmlspecialchars(\$a) ?> <?= \$a ? 'selected' : '' ?>>",
            "<option value=<?php echo htmlspecialchars(\$a); ?> {!! \$a ? 'selected' : '' !!}>",
        ];
        yield 'answer' => ["<?= \$a === 1 ?>|<?= !\$a ?>|<?= isset(\$a) ?>", "<?php echo \$a === 1; ?>|<?php echo !\$a; ?>|<?php echo isset(\$a); ?>"];
        yield 'code' => [
            "<?php\n\$n = 1;\nforeach (\$list as \$x) {\n    \$n++;\n}\nif (\$n > 2) {\n    echo 'many';\n}\n?>\n<b><?= \$n ?></b><?php \$n = 5 ?><?= \$n; ?>",
            "@php\n    \$n = 1;\n    foreach (\$list as \$x) {\n        \$n++;\n    }\n    if (\$n > 2) {\n        echo 'many';\n    }\n@endphp\n<b>{!! \$n !!}</b>@php(\$n = 5){!! \$n !!}",
        ];
        yield 'code before a condition' => ["<?php \$n = 2; if (\$n) { \$m = 3; ?>x<?= \$m ?><?php \$m++; } echo \$m; ?>", "@php(\$n = 2)@if(\$n)@php(\$m = 3)x{!! \$m !!}@php(\$m++)@endif{!! \$m !!}"];
        yield 'function with HTML' => [
            "<?php \$row = function (string \$x) { ?><li><?= \$x ?></li><?php if (\$x === 'b') { ?>!<?php } ?><?php }; foreach (\$list as \$x) { \$row(\$x); } ?>end<?php \$row('z') ?>",
            "<?php \$row = function (string \$x) { ?><li><?= \$x ?></li><?php if (\$x === 'b') { ?>!<?php } ?><?php }; ?>@php\n    foreach (\$list as \$x) { \$row(\$x); }\n@endphp{!! '' !!}end@php(\$row('z'))",
        ];
        yield 'names' => [
            "<?php\n\ndeclare(strict_types=1);\n\nuse Atom\\Filter\\InputFilter;\nuse Atom\\DateTime\\DateTime as Time;\nuse function strlen;\n\n?>\n<i><?= InputFilter::escapeHtml(\$text) ?><?= Time::class ?></i>",
            "@use('Atom\\DateTime\\DateTime', 'Time')\n<?php use function strlen; ?>\n<i>{{ \$text }}{!! Time::class !!}</i>",
        ];
        yield 'comments' => ["<?php /* a */ ?>x<?php // b ?>y<?php # c\n ?>z<?php \$n = 1; // d\n ?>", "{{-- a --}}x{{-- b --}}y{{-- c --}}z@php(\$n = 1){{-- d --}}"];
        yield 'words that look like directives' => [
            "me@if.pl a@if(1) @if (x) @media print @default @endif {{-- a\n --}} <x-card a=\"1\">t</x-card> @{{name}} {{{b}}} <i @click=\"x\" @error=\"y\"></i>",
            "me@if.pl a{!! '@' !!}if(1) @@if (x) @media print @@default @@endif {!! '{' . '{--' !!} a\n --}} {!! '<' !!}x-card a=\"1\">t{!! '</' !!}x-card> @{{name}} {{{b}}} <i @click=\"x\" @@error=\"y\"></i>",
        ];
        yield 'Quick' => ["{{text}} {{list.0}} {!! text !!} {{none ?? \"-\"}}<?php if (\$a): ?>{{a}}<?php endif ?>", "{{text}} {{list.0}} {!! text !!} {{none ?? \"-\"}}@if(\$a){{a}}@endif"];
        yield 'words next to directives' => [
            "<b class=\"x<?php if (\$a): ?> on<?php endif ?>y <?php if (\$a): ?>a<?php endif ?>-b\">n<?php if (\$a): ?>1<?php else: ?>2<?php endif ?>(3)</b>",
            "<b class=\"x@if(\$a) on@endif{!! '' !!}y @if(\$a)a@endif{!! '' !!}-b\">n@if(\$a)1@else{!! '' !!}2@endif{!! '' !!}(3)</b>",
        ];
        yield 'own $loop' => ["<?php foreach (\$list as \$loop): ?><?= \$loop ?><?php if (\$loop === 'b') { ?>.<?php break; } ?><?php endforeach ?>", "<?php foreach (\$list as \$loop): ?>{!! \$loop !!}@if(\$loop === 'b').<?php break ; ?>@endif<?php endforeach; ?>"];
        yield 'reference' => ["<?php foreach (\$list as &\$x) { ?><?php \$x .= '1'; ?><?php } unset(\$x); echo implode(',', \$list) ?>", "<?php foreach (\$list as &\$x){ ?>@php(\$x .= '1')<?php } ?>@php(unset(\$x)){!! implode(',', \$list) !!}"];
        yield 'place of the file' => ["<?= basename(__DIR__) ?><?php \$f = __FILE__; ?><?= basename(\$f, '.php') === 'view' ? 'v' : 'v' ?>", "<?php echo basename(__DIR__); ?><?php \$f = __FILE__; ?>{!! basename(\$f, '.php') === 'view' ? 'v' : 'v' !!}"];
        yield 'text in many lines' => ["<?php \$x = <<<A\n  a\n    b\n  A; echo \"<pre>\$x\n c</pre>\"; ?>", "@php\n\$x = <<<A\n  a\n    b\n  A;\n@endphp{!! \"<pre>\$x\n c</pre>\" !!}"];
    }

    #[DataProvider('views')]
    public function testTemplateShowsTheSamePage(string $php, string $template): void
    {
        self::assertSame($template, RunnerConverter::convert($php, 'view.php')->text);

        foreach ([0, 1, 2, 5] as $a) {
            $values = ['a' => $a, 'b' => $a === 5, 'c' => true, 'list' => ['a', 'b', '<c>', 'c', 'd'], 'text' => "<i>\"' {{a}} @if(1)", 'link' => '/a?b=1&c=2'];
            // {{js: }} writes < as \u003C, which is the same text for JavaScript.
            $shown = \str_replace(['\u003C', '\u003E'], ['<', '>'], $this->render('view.runner.php', $template, $values));
            self::assertSame($this->render('view.php', $php, $values), $shown, "For {$a}");
        }
    }

    public function testLineBreaksOfWindows(): void
    {
        $php = "<?php if (\$a): ?>\r\nx\r\n<?php endif; ?>\r\n<?php \$b = 1; ?>\r\ny";

        self::assertSame("@if(\$a)\r\nx\r\n@endif\r\n@php(\$b = 1)\r\ny", RunnerConverter::convert($php, 'a.php')->text);
    }

    public function testTellsWhatIsNotEscaped(): void
    {
        $php = "<h1><?= \$name ?></h1>\n<?= \$form->field(\$model, 'a') ?><?= count(\$list) ?><?= \$a ? 'x' : 'y' ?>\n<a href=\"<?= \$link ?>\"><?= htmlspecialchars(\$name) ?></a>";
        $kept = RunnerConverter::convert($php, 'a.php');
        $escaped = RunnerConverter::convert($php, 'a.php', isEscaping: true);

        self::assertSame([['line' => 1, 'note' => 'is printed without escaping: $name'], ['line' => 3, 'note' => 'is printed without escaping: $link']], $kept->notes);
        self::assertStringContainsString('<h1>{{ $name }}</h1>', $escaped->text);
        self::assertStringContainsString('<a href="{{url: $link}}">{{ $name }}</a>', $escaped->text);
        self::assertStringContainsString("{!! \$form->field(\$model, 'a') !!}{!! count(\$list) !!}", $escaped->text);
        self::assertSame([['line' => 3, 'note' => 'now lets only safe addresses through: $link']], $escaped->notes);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'mistake in PHP' => ['<?php if ( ?>', 'on line 1'];
        yield 'namespace' => ['<?php namespace A; ?>', 'namespace'];
        yield 'comment of a template in a text' => ["<?php \$a = '{{--'; ?>", 'by hand'];
    }

    #[DataProvider('refused')]
    public function testRefusesWhatItCannotChange(string $php, string $message): void
    {
        $this->expectException(RunnerException::class);
        $this->expectExceptionMessage($message);
        RunnerConverter::convert($php, 'a.php');
    }

    public function testLayoutShowsTheTitleOfThePage(): void
    {
        \mkdir($this->appDirectory . '/resources/Views/Layouts');
        $layout = "<title><?= htmlspecialchars(\$this->title) ?></title>{{content}}";
        \file_put_contents($this->appDirectory . '/resources/Views/Layouts/a.runner.php', RunnerConverter::convert($layout, 'a.php')->text);

        self::assertSame('<title>A &amp; B</title>x', $this->render('p.runner.php', "@extends('Layouts.a')\n@head(['title' => 'A & B'])\nx", []));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function render(string $file, string $text, array $values): string
    {
        $path = $this->appDirectory . '/resources/Views/' . $file;
        \file_put_contents($path, $text);
        try {
            return new View()->renderViewOnly(\explode('.', $file)[0], $values);
        } finally {
            \unlink($path);
        }
    }
}
