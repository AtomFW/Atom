<?php

declare(strict_types=1);

namespace Tests\Atom\Terminal;

use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerExamples;
use Atom\Terminal\Terminal;
use Atom\Terminal\ViewFiles;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;

final class ViewCommandsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \dirname(__DIR__, 3) . '/runtime/temp/view_commands_' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/resources/Views', 0777, true);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($this->root);
    }

    // ---- view:make ----

    /**
     * @return iterable<string, array{string}>
     */
    public static function examples(): iterable
    {
        foreach (\array_keys(new RunnerExamples('')->all()) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('examples')]
    public function testEveryExampleIsACorrectTemplate(string $type): void
    {
        $output = $this->runCommand('view:make', 'shop.my-cart', "--type={$type}");
        $created = new ViewFiles($this->root)->all();

        self::assertCount(1, $created);
        self::assertSame(RunnerExamples::folder($type) . 'shop/my-cart', $created[0]);
        self::assertStringContainsString("Created resources/Views/{$created[0]}.runner.php.", $output);
        self::assertStringNotContainsString('%', (string) \preg_replace('/\d+%/', '', $this->read($created[0])), 'No mark is left.');
        self::assertStringContainsString('Templates without mistakes: 1.', $this->runCommand('view:check'));
        self::assertNotSame('', $type === 'blank' ? 'x' : $this->runCommand('view:examples', $type));
    }

    public function testMakesAPageInALayout(): void
    {
        $this->runCommand('view:make', 'shop', '--type=layout');
        $output = $this->runCommand('view:make', 'cart', '--type=table', '--extends=shop', '--title=Koszyk & {{x}}', '--description=t:cart.about', '--fields=id,unitPrice');

        $text = $this->read('cart');
        self::assertStringStartsWith("@extends('Layouts.shop')\n@head([\n    'title' => 'Koszyk & {{x}}',\n    'description' => t('cart.about'),\n])\n<h1>{{ 'Koszyk & {{x}}' }}</h1>\n", $text);
        self::assertStringContainsString("<th scope=\"col\">Unit price</th>\n", $text);
        self::assertStringContainsString("            <td>{{item.id}}</td>\n            <td>{{item.unitPrice}}</td>\n", $text);
        self::assertStringContainsString("renderView('cart', ['items' => \$items])", $output);
    }

    public function testLayoutWithoutContentGetsASection(): void
    {
        $this->file('Layouts/old', '<title>@yield("title")</title>@yield("side")@yield("body")');
        $this->runCommand('view:make', 'a', '--extends=old');

        self::assertSame("@extends('Layouts.old')\n@head([\n    'title' => 'A',\n])\n\n@section('body')\n<h1>A</h1>\n<p></p>\n@endsection\n", $this->read('a'));
    }

    public function testNeverReplacesAViewByAccident(): void
    {
        \file_put_contents($this->root . '/resources/Views/home.php', 'old');
        $this->assertRefuses('would be shown instead of it', 'view:make', 'home');
        $this->runCommand('view:make', 'home', '--force');
        self::assertSame('old', \file_get_contents($this->root . '/resources/Views/home.php'));

        $this->file('cart', 'mine');
        $this->assertRefuses('already exists', 'view:make', 'cart');
        self::assertSame('mine', $this->read('cart'));
        $this->runCommand('view:make', 'cart', '--type=blank', '--force');
        self::assertSame('', $this->read('cart'));
    }

    public function testWrongRequests(): void
    {
        foreach (['../a', 'a/../b', '/etc/a', 'a b', 'C:\a', 'a//b', ''] as $name) {
            $this->assertRefuses('not a correct name', 'view:make', $name);
        }
        $this->assertRefuses('There is no example "x". There are: blank, page', 'view:make', 'a', '--type=x');
        $this->assertRefuses('There is no layout resources/Views/Layouts/x.runner.php', 'view:make', 'a', '--extends=x');
        $this->assertRefuses('not a correct name of a field', 'view:make', 'a', '--type=form', '--fields=a b');
        $this->assertRefuses('cannot have --extends', 'view:make', 'a', '--type=email', '--extends=x');
        $this->assertRefuses('has no --description', 'view:make', 'a', '--type=component', '--description=x');
        $this->assertRefuses('Usage: view:make <view>', 'view:make');
        self::assertSame([], new ViewFiles($this->root)->all());
    }

    public function testExamplesOfTheProject(): void
    {
        \mkdir($this->root . '/resources/examples');
        \file_put_contents($this->root . '/resources/examples/promo.runner.php', "<b>%title%</b>\n<i>%field%</i>\n");
        \file_put_contents($this->root . '/resources/examples/page.runner.php', 'our page');

        self::assertStringContainsString('resources/examples/promo.runner.php', $this->runCommand('view:examples'));
        $this->runCommand('view:make', 'a', '--type=promo', '--fields=x,y');
        self::assertStringEndsWith("<b>A</b>\n<i>x</i>\n<i>y</i>\n", $this->read('a'));
        $this->runCommand('view:make', 'b');
        self::assertStringEndsWith('our page', $this->read('b'));
    }

    // ---- view:convert ----

    public function testMakesATemplateOfAPhpView(): void
    {
        $old = $this->root . '/resources/Views/shop/cart.php';
        \mkdir(\dirname($old));
        \file_put_contents($old, "<?php if (\$a): ?>\n<b><?= \$name ?></b>\n<?php endif ?>\n");

        $shown = $this->runCommand('view:convert', 'shop/cart', '--show');
        self::assertStringContainsString("@if(\$a)\n<b>{!! \$name !!}</b>\n@endif\n", $shown);
        self::assertStringContainsString('is printed without escaping: $name', $shown);
        self::assertSame(['shop/cart'], new ViewFiles($this->root)->all());
        self::assertFalse(new ViewFiles($this->root)->isTemplate('shop/cart'), '--show writes nothing.');

        $this->runCommand('view:convert', 'resources\\Views\\shop\\cart.php', '--escape');
        self::assertSame("@if(\$a)\n<b>{{ \$name }}</b>\n@endif\n", $this->read('shop/cart'));
        self::assertFileExists($old);
        $this->assertRefuses('already exists', 'view:convert', 'shop.cart');
        $this->runCommand('view:convert', 'shop.cart', '--force', '--remove');
        self::assertFileDoesNotExist($old);
        self::assertSame("@if(\$a)\n<b>{!! \$name !!}</b>\n@endif\n", $this->read('shop/cart'));
        $this->assertRefuses('There is no PHP view', 'view:convert', 'shop.cart');
        $this->assertRefuses('--show changes no file', 'view:convert', 'shop.cart', '--show', '--remove');
        $this->assertRefuses('Usage: view:convert <view>', 'view:convert');
    }

    public function testConvertsAllViewsAndKeepsThoseItCannot(): void
    {
        \file_put_contents($this->root . '/resources/Views/a.php', '<?= htmlspecialchars($a) ?>');
        \file_put_contents($this->root . '/resources/Views/b.php', '<?php namespace B; ?>');
        \file_put_contents($this->root . '/resources/Views/c.php', 'old');
        $this->file('c', 'mine');

        self::assertStringContainsString('resources/Views/b.php stays as it is', $this->runCommand('view:convert', '--all', code: '1'));
        self::assertSame('{{ $a }}', $this->read('a'));
        self::assertSame('mine', $this->read('c'));
        self::assertFileDoesNotExist($this->root . '/resources/Views/b.runner.php');
        \unlink($this->root . '/resources/Views/b.php');
        self::assertStringContainsString('There are no plain PHP views', $this->runCommand('view:convert', '--all'));
    }

    // ---- view:head ----

    public function testShowsAndChangesHead(): void
    {
        $this->file('Layouts/x', '<head></head>{{content}}');
        $this->file('cart', "@extends('Layouts.x')\n<h1>Cart</h1>\n");

        $output = $this->runCommand('view:head', 'cart');
        self::assertStringContainsString('Missing: add --title', $output);
        self::assertStringContainsString('The layout Layouts.x does not print these values', $output);
        self::assertSame("@extends('Layouts.x')\n<h1>Cart</h1>\n", $this->read('cart'), 'Showing changes nothing.');

        $this->file('Layouts/x', '<head>@head</head>{{content}}');
        $output = $this->runCommand('view:head', 'cart', '--auto', '--robots=noindex', '--description=' . \str_repeat('ż', 170));
        self::assertStringContainsString('170 characters', $output);
        self::assertStringNotContainsString('does not print', $output);
        $output = $this->runCommand('view:head', 'cart', '--remove=description', '--title=$name');
        self::assertStringContainsString('Changed resources/Views/cart.runner.php', $output);
        self::assertSame("@extends('Layouts.x')\n@head([\n    'title' => \$name,\n    'robots' => 'noindex',\n])\n<h1>Cart</h1>\n", $this->read('cart'));

        $this->runCommand('view:head', 'cart', '--auto');
        self::assertStringContainsString("'title' => \$name", $this->read('cart'), '--auto keeps what is there.');
    }

    public function testHeadRefusals(): void
    {
        \file_put_contents($this->root . '/resources/Views/old.php', '');
        $this->file('a', '@head($all)');
        $this->file('b', '');
        $this->assertRefuses('is a plain PHP file', 'view:head', 'old', '--title=A');
        $this->assertRefuses('There is no template', 'view:head', 'none');
        $this->assertRefuses('change it by hand', 'view:head', 'a', '--title=A');
        $this->assertRefuses('There is no "x"', 'view:head', 'b', '--remove=x');
        self::assertSame('@head($all)', $this->read('a'));
    }

    // ---- view:list, view:show, view:directives, view:check ----

    public function testListsAndShows(): void
    {
        $this->file('Components/card', "@props(['title', 'size' => 1]){{ \$title }}{{ \$size }}");
        $this->file('cart', "@extends('Layouts.none')\n@head(['title' => 'Mój koszyk'])<x-card title=\"a\"/>{{ \$items }}{{ \$note ?? '' }}");
        \file_put_contents($this->root . '/resources/Views/cart.php', '');
        \file_put_contents($this->root . '/resources/Views/old.php', '');

        $list = $this->runCommand('view:list');
        self::assertMatchesRegularExpression("/ cart +│ view +│ Runner \\(the PHP file is not used\\) │ Layouts.none │ 'Mój koszyk' │/u", $list);
        self::assertMatchesRegularExpression('/ old +│ view +│ PHP +│/u', $list);
        self::assertStringNotContainsString(' old ', $this->runCommand('view:list', '--templates'));

        $show = $this->runCommand('view:show', 'cart');
        self::assertMatchesRegularExpression('/Uses @extends +│ Layouts.none \(line 1\) DOES NOT EXIST/u', $show);
        self::assertMatchesRegularExpression('/Uses <x-card> +│ Components\/card \(line 2\) +│/u', $show);
        self::assertMatchesRegularExpression('/ Value +│ \$items /u', $show);
        self::assertMatchesRegularExpression('/ Value, not required +│ \$note /u', $show);
        self::assertMatchesRegularExpression('/ Value +│ \$title .* Value, not required +│ \$size /us', $this->runCommand('view:show', 'Components.card'));

        self::assertStringContainsString('@extends needs the view "Layouts.none", which does not exist', $this->runCommand('view:check', code: '1'));
        $this->file('cart', "\n@if (1)");
        self::assertStringContainsString('@if has no @endif', $this->runCommand('view:show', 'cart', code: '1'));
    }

    public function testDirectivesAreAllDescribed(): void
    {
        $output = $this->runCommand('view:directives');
        $all = new ReflectionClassConstant(RunnerCompiler::class, 'DIRECTIVES')->getValue();
        foreach (\array_keys($all) as $name) {
            if (!\str_starts_with($name, 'end') || $name === 'endPushOnce') {
                self::assertMatchesRegularExpression("/@{$name}\\b/", $output);
            }
        }
        self::assertStringNotContainsString('@foreach', $this->runCommand('view:directives', 'money'));
        $this->assertRefuses('Nothing about "xyz"', 'view:directives', 'xyz');
    }

    public function testInteractiveTerminalKeepsTextsInQuotes(): void
    {
        $input = \fopen('php://memory', 'r+');
        self::assertIsResource($input);
        \fwrite($input, "view:make a --title=\"My \\\"big\\\" cart\"\nview:make b --title='x y'\nview:make \"c\" --type=blank\nexit\n");
        \rewind($input);
        $terminal = new Terminal(projectRoot: $this->root, colorsEnabled: false);
        $terminal->interactive($input);

        self::assertStringContainsString("'title' => 'My \"big\" cart'", $this->read('a'), $terminal->getOutputBuffer());
        self::assertStringContainsString("'title' => 'x y'", $this->read('b'));
        self::assertSame('', $this->read('c'));
        self::assertSame(['a', 'b', 'c'], $terminal->complete('view:show '));
        self::assertSame(['b'], $terminal->complete('view:head b'));
        self::assertContains('form', $terminal->complete('view:examples f'));
    }

    private function runCommand(string ...$words): string
    {
        $code = (int) ($words['code'] ?? 0);
        unset($words['code']);
        $terminal = new Terminal(projectRoot: $this->root, colorsEnabled: false);
        $result = $terminal->run(['atom.php', ...\array_values($words)]);
        self::assertSame($code, $result, $terminal->getOutputBuffer());

        return $terminal->getOutputBuffer();
    }

    private function assertRefuses(string $message, string $command, string ...$arguments): void
    {
        try {
            new Terminal(projectRoot: $this->root, colorsEnabled: false)->run(['atom.php', $command, ...$arguments]);
            self::fail("{$command} did not refuse: " . \implode(' ', $arguments));
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    private function read(string $name): string
    {
        return (string) \file_get_contents("{$this->root}/resources/Views/{$name}.runner.php");
    }

    private function file(string $name, string $text): void
    {
        $file = "{$this->root}/resources/Views/{$name}.runner.php";
        if (!\is_dir(\dirname($file))) {
            \mkdir(\dirname($file), recursive: true);
        }
        \file_put_contents($file, $text);
    }
}
