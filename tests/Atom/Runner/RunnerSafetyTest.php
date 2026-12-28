<?php

declare(strict_types=1);

namespace Tests\Atom\Runner;

use Atom\Runner\RunnerException;
use Atom\Runner\RunnerExamples;
use Atom\Runner\RunnerSafety;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunnerSafetyTest extends TestCase
{
    #[DataProvider('dangerous')]
    public function testRefusesEverythingThatCouldRunCode(string $template): void
    {
        $this->expectException(RunnerException::class);
        RunnerSafety::check($template, 'view');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerous(): iterable
    {
        $templates = [
            '<?php system("id"); ?>', '<?= 1 ?>', '<? echo 1 ?>', '<{{-- --}}?php system("id") ?>', '<{{----}}?= 1 ?>',
            '@php system("id"); @endphp', '@php(system("id"))', '@{{-- --}}php(1)', "@use('App\\Models\\User')", '@dump($a)',
            '{{ system("id") }}', '{{ \system("id") }}', '{{ SYSTEM("id") }}', '{!! shell_exec("id") !!}', '{{ $a . `id` }}',
            '{{ $f("id") }}', '{{ "system"("id") }}', "{{ 'system'('id') }}", '{{ ($f)("id") }}', '{{ [$user, "delete"]() }}', '{{ $a["f"]("id") }}',
            '{{ "{$f}"("id") }}', '{{ (fn() => 1)() }}', '{{ $user->delete() }}', '{{ $user?->delete() }}', '{{ $user->{"delete"}() }}',
            '{{ $user->$name }}', '{{ $user->$name() }}', '{{ "{$user->delete()}" }}', '{{ "${name}" }}', '{{ $$name }}', '{{ ${"name"} }}',
            '{{ App\Models\User::all() }}', '{{ \App\Models\User::all() }}', '{{ \Atom\Atom::$app->config }}', '{{ \Atom\Form\Form::other() }}',
            '{{ $a . (new \PDO("x"))->b }}', '{{ clone $a }}', '{{ $this->title }}', '{{ $__runner->render }}', '{{ $_{{-- --}}_runner->a }}',
            '{{ $_ENV["DB_PASSWORD"] }}', '{{ $_SERVER["x"] }}', '{{ $GLOBALS["x"] }}', '{{ json_encode(get_defined_vars()) }}', '{{ DB_PASSWORD }}{{ $a . DB_PASSWORD }}',
            '{{ array_map("system", ["id"]) }}', '{{ strlen(...) }}{{ "id" |> system(...) }}', '{{ $a . (include "x.php") }}', '{{ eval("1") . $a }}',
            '{{ exit(1) . $a }}', '{{ $a = $user->role = "admin" }}', '{{ $user->role = "admin" }}', '{{ $user["role"] = 1 }}', '{{ $user->visits++ }}', '{{ ++$user->visits }}',
            '@foreach ($roles as $user->role) a @endforeach', '@foreach ($roles as $k => $user["role"]) a @endforeach', '@foreach (system("id") as $a) a @endforeach',
            '@if (system("id")) a @endif', '@include(system("id"))', "@include('a', ['b' => system('id')])", '<x-card :a="system(1)"/>', '<x-card a="{{ system(1) }}"/>',
            '<x-card {{ $attributes->get(system(1)) }}/>', '<div @class([system(1)])></div>', '@can(system(1)) a @endcan', "@t(system(1))", '<script>@json(system(1))</script>', '@head([\'title\' => system(1)])',
            '@own(system("id"))', 'a@own(system("id"))', '@own($user->delete())', '@switch(system(1)) @case(1) a @endswitch', '@while(system(1)) a @endwhile',
            '{{config:database.driver.password}}', '{{ js:config:app.key }}', '{!!config:app.key!!}', '<x-card a="{{config:app.key}}"/>', '<x-card a="{{ config:app.key }}"/>',
            '{{ fn() => system(1) }}{{ $a . (fn() => system(1)) }}', '{{ static fn() => $a }}', '{{ function () { return $a; } }}', '{{ $a /* ' . "\n" . ' */ }}',
            '{{-- a --}} {{{{-- --}}-- system --}}', '{{ __DIR__ . $a }}', '{{ $a & 1 }}', '{{ print $a }}', '{{ throw $a }}', '{{ @$a }}', '{{ (object) $a }}',
        ];
        foreach ($templates as $template) {
            yield $template => [$template];
        }
    }

    public function testHiddenPlaceAfterACommentKeepsItsLine(): void
    {
        $this->expectException(RunnerException::class);
        $this->expectExceptionMessage('cannot use the function system()');
        $this->expectExceptionMessageMatches('/line 4/');
        RunnerSafety::check("{{-- a\nb --}}\n<p>\n{{ system(\$a) }}", 'view');
    }

    public function testAcceptsOrdinaryTemplates(): void
    {
        $template = <<<'VIEW'
            @extends('Layouts.main')
            @head(['title' => $product->name, 'description' => t('shop.about')])
            @section('content')
            {{-- shown to everybody --}}
            <h1 @class(['big', 'new' => $product->isNew])>{{ $product->name ?? "none" }} {{product.name}} {{t:shop.title}} {{url: $product->link}}</h1>
            @csrf
            @forelse (array_slice($rows, 0, 3) as $key => ['name' => $name, 'price' => $price])
                @continue($price === null)
                {{ $loop->index + 1 }}. {{ mb_strtoupper("a {$name} b") }} @money($price, 'PLN') {{ $loop->parent?->index }}
                @if ($price > 10 && in_array($name, ['a', 'b'], true)) dear @elseif (!$price) free @else cheap @endif
            @empty
                nothing
            @endforelse
            @for ($i = 0; $i < 3; $i++) {{ $i }} @endfor
            @switch($a) @case(1) one @break @default two @endswitch
            <x-card title="Hi {{ $name }}" :item="$rows[0]" class="a"><x-slot:footer>b</x-slot></x-card>
            @include('shop.row', ['a' => match (true) { $a > 1 => 'x', default => 'y' }])
            @can('shop.edit') <a href="/edit">Edit</a> @endcan
            <script>const a = @json($rows); const b = `${a.length}`; $(b).on('click', () => fetch('/x'));</script>
            <style>@media (max-width: 600px) { a { color: red } }</style>
            <button @click="open = !open" onclick="go({{js: $product->id}})">a</button> shop@example.com
            {!! $html !!} @t('a.b', ['n' => count($rows)]) @date($product->createdAt)
            @flash('success') {{ $message }} @endflash
            @endsection
            VIEW;
        RunnerSafety::check($template, 'view');
        RunnerSafety::check("@props(['title', 'size' => 'm'])\n<div @attributes(['class' => 'card'])>@if (!\$slot->isEmpty()) {{ \$slot }} @endif</div>", 'view');
        $this->addToAssertionCount(2);
    }

    public function testAcceptsBuiltInExamples(): void
    {
        $examples = new RunnerExamples(__DIR__);
        foreach (\array_keys($examples->all()) as $name) {
            RunnerSafety::check($examples->make($name, 'sample'), $name);
        }
        $this->addToAssertionCount(1);
    }
}
