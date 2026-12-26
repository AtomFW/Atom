<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Quick\QuickException;
use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerException;
use Atom\Runner\RunnerSource;
use InvalidArgumentException;

/**
 * Commands that help while a template is being written: `view:list`, `view:show` and `view:directives`.
 */
final readonly class ViewShow
{
    /** @var array<string, array<string, string>> What can be written in a template. */
    private const array DIRECTIVES = [
        'Values' => [
            '{{ $user->name }}' => 'value of PHP code, escaped for HTML',
            '{{user.name}}' => 'the same as a Quick key; also {{products.0.name}}, {{t:cart.title}}, {{config:app.name}}',
            '{{ $note ?? "none" }}' => 'text for a value that may be missing',
            '{{js: $value}}' => 'value in <script> or onclick',
            '{{url: $link}}' => 'address in href or src',
            '{!! $html !!}' => 'raw HTML, only for content you trust',
        ],
        'Conditions' => [
            '@if ($a) ... @elseif ($b) ... @else ... @endif' => 'condition',
            '@unless ($a) ... @endunless' => 'when it is not true',
            '@isset($a) ... @endisset' => 'when the value exists',
            '@empty($a) ... @endempty' => 'when the value is empty',
            '@switch ($a) @case (1) ... @break @default ... @endswitch' => 'choice of one part',
            '@auth ... @endauth' => 'for somebody signed in',
            '@guest ... @endguest' => 'for somebody not signed in',
            "@can('orders.edit') ... @endcan" => 'for somebody with the permission; also @cannot, @canany([...])',
            "@env('local') ... @endenv" => 'only in this environment; also @production',
            '@once ... @endonce' => 'only the first time on a page',
        ],
        'Loops' => [
            '@foreach ($items as $item) ... @endforeach' => 'every element; $loop has index, iteration, first, last, even, odd, count, remaining, depth, parent',
            '@forelse ($items as $item) ... @empty ... @endforelse' => 'the same, with a text for an empty list',
            '@for ($i = 0; $i < 3; $i++) ... @endfor' => 'also @while ($a) ... @endwhile',
            '@break($a)' => 'ends the loop; @continue($a) goes to the next element',
        ],
        'Layouts' => [
            "@extends('Layouts.main')" => 'puts the page in a layout',
            '{{content}}' => 'in a layout: the page without its sections',
            "@section('a') ... @endsection" => "part for the layout; short: @section('a', \$text); @show instead of @endsection also prints it",
            '@parent' => 'in a section: what the layout has there',
            "@yield('a', 'default')" => 'in a layout: place for a section',
            "@hasSection('a') ... @endif" => 'also @sectionMissing',
            "@push('js') ... @endpush" => "adds to @stack('js'); also @prepend and @pushOnce ... @endPushOnce",
            "@head(['title' => 'Cart'])" => 'title, description and other tags of the page; @head alone prints them in <head>',
        ],
        'Parts' => [
            "@include('shop.row', ['a' => 1])" => 'another view; also @includeIf, @includeWhen($a, ...), @includeUnless($a, ...), @includeFirst([...])',
            "@each('row', \$rows, 'row', 'empty')" => 'a view for every element',
            '<x-card title="Hi" :item="$item"> ... </x-card>' => "component from Components/; also @component('Components.card') ... @endcomponent",
            '<x-slot:footer> ... </x-slot>' => "part of a component; also @slot('footer') ... @endslot",
            "@props(['title', 'size' => 'm'])" => 'values of a component',
            "@attributes(['class' => 'card'])" => 'other attributes of a component',
        ],
        'Forms' => [
            '@csrf' => 'hidden field that every form method="post" needs',
            "@field(\$model, 'email')" => 'field of a model with its label and mistake',
            "@error(\$model, 'email') {{ \$message }} @enderror" => 'mistake of a field',
            "@flash('success') {{ \$message }} @endflash" => 'message kept for the next page',
            "@allowed('users.status_id', \$current)" => 'options of <select> from the table allowed_values',
            "@class(['card', 'active' => \$isActive])" => 'attribute class',
            '@checked($a)' => 'attribute when it is true; also @selected, @disabled, @readonly, @required',
        ],
        'Texts' => [
            "@t('cart.title')" => 'translated text',
            "@money(\$price, 'PLN')" => 'also @number, @percent',
            '@date($time)' => 'also @time, @dateTime, @ago',
            '@json($data)' => 'value in <script>',
        ],
        'Other' => [
            '{{-- comment --}}' => 'never sent to the browser',
            '@php ... @endphp' => 'PHP code; also @php($a = 1)',
            "@use('App\\Models\\User')" => 'short name of a class',
            '@verbatim ... @endverbatim' => 'text that is not read; also @@if and @{{name}}',
            '@dump($a)' => 'shows a value when APP_DEBUG=true',
        ],
    ];

    private ViewFiles $files;

    public function __construct(string $projectRoot)
    {
        $this->files = new ViewFiles($projectRoot);
    }

    /**
     * @param list<string> $written
     */
    public function list(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('view:list', $written, options: ['templates?']);
        $rows = [];
        foreach ($this->files->all($input->has('templates')) as $name) {
            $isTemplate = $this->files->isTemplate($name);
            $source = $isTemplate ? $this->files->read($name) : null;
            $rows[] = [
                $name,
                match (true) {
                    \str_starts_with($name, 'Layouts/') => 'layout',
                    \str_starts_with($name, 'Components/') => 'component',
                    default => 'view',
                },
                match (true) {
                    !$isTemplate => 'PHP',
                    \is_file($this->files->path($name, false)) => 'Runner (the PHP file is not used)',
                    default => 'Runner',
                },
                $source?->layout() ?? '-',
                CommandInput::clean($source === null ? '-' : self::titleOf($source)),
            ];
        }
        if ($rows === []) {
            $terminal->info('There are no views yet. Create one: view:make home --title="Home"');

            return 0;
        }
        $terminal->table(['View', 'Kind', 'File', 'Layout', 'Title'], $rows);

        return 0;
    }

    /**
     * @param list<string> $written
     */
    public function show(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('view:show', $written, '<view>');
        $name = ViewFiles::name($input->argument('view'));
        $source = $this->files->read($name);

        $rows = [['File', ViewFiles::label($name)], ['Title', CommandInput::clean(self::titleOf($source))]];
        foreach (['section' => 'Section', 'yield' => 'Place for a section', 'stack' => 'Stack', 'push' => 'Adds to the stack'] as $directive => $label) {
            foreach (\array_unique(\array_column($source->names($directive), 'name')) as $one) {
                $rows[] = [$label, $one];
            }
        }
        foreach ($source->parts() as $part) {
            $isMissing = !$this->files->exists(\str_replace('.', '/', $part['name']));
            $rows[] = ["Uses {$part['kind']}", "{$part['name']} (line {$part['line']})" . ($isMissing ? ' DOES NOT EXIST' : '')];
        }

        $mistake = null;
        try {
            $props = $source->props();
            $values = RunnerSource::values(RunnerCompiler::compile($source->text, $this->files->path($name)));
            foreach ($props + $values as $value => $isOptional) {
                $rows[] = [$isOptional ? 'Value, not required' : 'Value', '$' . $value];
            }
        } catch (RunnerException | QuickException $e) {
            $mistake = $e->getMessage();
        }
        $terminal->table(['What', 'Name'], $rows);
        if ($mistake !== null) {
            $terminal->error($mistake);

            return 1;
        }

        return 0;
    }

    /**
     * @param list<string> $written
     */
    public function directives(Terminal $terminal, array $written): int
    {
        $word = $written === [] ? '' : CommandInput::read('view:directives', $written, '<word>')->argument('word');
        $isFound = false;
        foreach (self::DIRECTIVES as $group => $directives) {
            $shown = \array_filter(
                $directives,
                static fn(string $about, string $code): bool => $word === '' || \stripos("{$group} {$code} {$about}", $word) !== false,
                \ARRAY_FILTER_USE_BOTH,
            );
            if ($shown === []) {
                continue;
            }
            $isFound = true;
            $terminal->writeln($terminal->style($group, 'bold', 'cyan'));
            foreach ($shown as $code => $about) {
                $terminal->writeln('  ' . $terminal->style($code, 'green'));
                $terminal->writeln('      ' . $about);
            }
        }
        if (!$isFound) {
            throw new InvalidArgumentException("Nothing about \"{$word}\". Run view:directives to see everything.");
        }

        return 0;
    }

    private static function titleOf(RunnerSource $source): string
    {
        try {
            return $source->head()['title'] ?? '-';
        } catch (InvalidArgumentException) {
            return '(set by PHP code)';
        }
    }
}
