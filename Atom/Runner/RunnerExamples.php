<?php

declare(strict_types=1);

namespace Atom\Runner;

use InvalidArgumentException;

/**
 * Ready templates for the command `view:make`. A project adds its own, or replaces these, with files
 * `resources/examples/<name>.runner.php`.
 *
 * In an example `%title%` is the title, `%name%` the last part of the name of the view, and a line with `%field%` is
 * repeated for every field (`%label%` is its name for people).
 */
final readonly class RunnerExamples
{
    /** @var array<string, array{about: string, folder?: string, fields?: string, hasHead?: bool, title?: string}> */
    private const array BUILT_IN = [
        'blank' => ['about' => 'Empty file'],
        'page' => ['about' => 'Page with a title and a text'],
        'layout' => ['about' => 'Frame of the site: <head>, header, content, footer', 'folder' => 'Layouts/'],
        'component' => ['about' => 'Part used as <x-name>, with own values and slots', 'folder' => 'Components/', 'hasHead' => false],
        'form' => ['about' => 'Form of a model with messages', 'fields' => 'name,email'],
        'list' => ['about' => 'List of $items, also when it is empty', 'fields' => 'name'],
        'table' => ['about' => 'Table of $items', 'fields' => 'id,name'],
        'details' => ['about' => 'One $item with its values', 'fields' => 'name'],
        'error' => ['about' => 'Page shown after an error; name it _error', 'title' => 'Error'],
        'email' => ['about' => 'E-mail with its own <html> and styles', 'hasHead' => false],
    ];

    public function __construct(private string $projectRoot)
    {
    }

    /**
     * @return array<string, string> Name => description
     */
    public function all(): array
    {
        $all = \array_map(static fn(array $one): string => $one['about'], self::BUILT_IN);
        foreach (\glob($this->directory() . '*.runner.php') ?: [] as $file) {
            $all[\basename($file, '.runner.php')] = 'Example of this project: resources/examples/' . \basename($file);
        }

        return $all;
    }

    /**
     * Directory in which views of this kind are kept, for example `Components/`.
     */
    public static function folder(string $example): string
    {
        return self::BUILT_IN[$example]['folder'] ?? '';
    }

    /**
     * Tells whether a title and a description may be given to `@head` in such a view.
     */
    public static function hasHead(string $example): bool
    {
        return self::BUILT_IN[$example]['hasHead'] ?? true;
    }

    /**
     * Text of the example before it is filled in.
     */
    public function source(string $example): string
    {
        if (!isset($this->all()[$example])) {
            throw new InvalidArgumentException("There is no example \"{$example}\". There are: " . \implode(', ', \array_keys($this->all())) . '.');
        }
        $own = $this->directory() . $example . '.runner.php';

        return \is_file($own) ? (string) \file_get_contents($own) : self::builtIn($example);
    }

    /**
     * @param string $title Title as in `RunnerSource::html()`, or an empty text for one made from the name
     * @param list<string> $fields
     */
    public function make(string $example, string $name, string $title = '', array $fields = []): string
    {
        $source = $this->source($example);
        $fields = $fields ?: \explode(',', self::BUILT_IN[$example]['fields'] ?? 'name');
        foreach ($fields as $field) {
            if (\preg_match('/^[A-Za-z_]\w*$/', $field) !== 1) {
                throw new InvalidArgumentException("\"{$field}\" is not a correct name of a field. Write --fields=name,unitPrice.");
            }
        }

        $text = (string) \preg_replace_callback('/^.*%(?:field|label)%.*\R?/m', static fn(array $line): string => \implode('', \array_map(
            static fn(string $field): string => \strtr($line[0], ['%field%' => $field, '%label%' => self::words($field)]),
            $fields,
        )), $source);

        $short = \basename($name);

        return \strtr($text, [
            '%title%' => $title !== '' ? $title : self::BUILT_IN[$example]['title'] ?? self::words($short),
            '%name%' => $short,
        ]);
    }

    /**
     * `unitPrice` and `unit-price` become `Unit price`.
     */
    public static function words(string $name): string
    {
        $words = \strtolower(\trim((string) \preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/[_\-]+/'], ' ', $name)));

        return \ucfirst($words);
    }

    private function directory(): string
    {
        return $this->projectRoot . '/resources/examples/';
    }

    private static function builtIn(string $example): string
    {
        return match ($example) {
            'page' => <<<'VIEW'
                <h1>%title%</h1>
                <p></p>

                VIEW,
            'layout' => <<<'VIEW'
                <!doctype html>
                <html lang="{{atom.language}}">
                <head>
                    @head
                    @stack('css')
                </head>
                <body>
                    @section('header')
                    <header><a href="/">{{atom.name}}</a></header>
                    @show

                    <main>
                        {{content}}
                    </main>

                    @section('footer')
                    <footer>{{atom.year}} {{atom.name}}</footer>
                    @show
                    @stack('js')
                </body>
                </html>

                VIEW,
            'component' => <<<'VIEW'
                @props(['title' => ''])
                <section @attributes(['class' => '%name%'])>
                    @if ($title !== '')
                    <h2>{{ $title }}</h2>
                    @endif
                    {{ $slot }}
                    @isset($footer)
                    <footer>{{ $footer }}</footer>
                    @endisset
                </section>

                VIEW,
            'form' => <<<'VIEW'
                <h1>%title%</h1>

                @flash('success')
                <p role="status">{{ $message }}</p>
                @endflash

                <form method="post">
                    @csrf
                    @field($model, '%field%')
                    <button type="submit">Save</button>
                </form>

                VIEW,
            'list' => <<<'VIEW'
                <h1>%title%</h1>

                @forelse ($items as $item)
                <article>
                    <p>{{item.%field%}}</p>
                </article>
                @empty
                <p>There is nothing here yet.</p>
                @endforelse

                VIEW,
            'table' => <<<'VIEW'
                <h1>%title%</h1>

                <table>
                    <thead>
                        <tr>
                            <th scope="col">%label%</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                        <tr @class(['even' => $loop->even])>
                            <td>{{item.%field%}}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>

                VIEW,
            'details' => <<<'VIEW'
                <h1>%title%</h1>

                <dl>
                    <dt>%label%</dt><dd>{{item.%field%}}</dd>
                </dl>

                VIEW,
            'error' => <<<'VIEW'
                <h1>{{ $exception->getCode() }}</h1>
                <p>{{ Atom\Modules\Translation\FrameworkText::ofException($exception) }}</p>
                <p><a href="/">Home</a></p>

                VIEW,
            'email' => <<<'VIEW'
                <!doctype html>
                <html lang="{{atom.language}}">
                <head>
                    <meta charset="utf-8">
                    <title>%title%</title>
                </head>
                <body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,sans-serif;color:#18181b">
                    <div style="max-width:560px;margin:0 auto;padding:32px;background:#ffffff">
                        <h1 style="margin:0 0 16px;font-size:22px">%title%</h1>
                        <p>{{ $text }}</p>
                        @isset($link)
                        <p><a href="{{url: $link}}" style="display:inline-block;padding:12px 20px;background:#18181b;color:#ffffff">{{ $linkText ?? $link }}</a></p>
                        @endisset
                    </div>
                </body>
                </html>

                VIEW,
            default => '',
        };
    }
}
