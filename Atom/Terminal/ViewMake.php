<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerExamples;
use Atom\Runner\RunnerSource;
use InvalidArgumentException;

/**
 * Commands `view:make`, which creates a Runner template from an example, and `view:examples`, which shows the examples.
 */
final readonly class ViewMake
{
    private ViewFiles $files;
    private RunnerExamples $examples;

    public function __construct(string $projectRoot)
    {
        $this->files = new ViewFiles($projectRoot);
        $this->examples = new RunnerExamples($projectRoot);
    }

    /**
     * @param list<string> $written
     */
    public function run(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('view:make', $written, '<view>', ['type', 'title', 'description', 'extends', 'fields', 'force?']);
        $type = $input->option('type') ?? 'page';
        $this->examples->source($type);
        $name = self::inFolder(ViewFiles::name($input->argument('view')), RunnerExamples::folder($type));
        $this->assertFree($name, $input->has('force'));

        $title = $input->option('title');
        $text = $this->examples->make($type, $name, $title === null ? '' : RunnerSource::html($title), $input->names('fields'));
        $layout = $input->option('extends');
        if ($layout !== null) {
            if (!RunnerExamples::hasHead($type)) {
                throw new InvalidArgumentException("The example \"{$type}\" is never put in a layout, so it cannot have --extends.");
            }
            $text = $this->inLayout($text, self::inFolder(ViewFiles::name($layout), 'Layouts/'));
        }
        $text = self::withHead($type, $text, $name, $title, $input->option('description'));

        RunnerCompiler::compile($text, $this->files->path($name));
        $this->files->write($name, $text);
        $terminal->success('Created ' . ViewFiles::label($name) . '.');
        $terminal->writeln(self::howToShow($name, $type, $text));

        return 0;
    }

    /**
     * @param list<string> $written
     */
    public function examples(Terminal $terminal, array $written): int
    {
        if ($written !== []) {
            $input = CommandInput::read('view:examples', $written, '<example>');
            $terminal->write($this->examples->make($input->argument('example'), $input->argument('example')));

            return 0;
        }

        $rows = [];
        foreach ($this->examples->all() as $name => $about) {
            $rows[] = [$name, $about];
        }
        $terminal->table(['Example', 'What it makes'], $rows);
        $terminal->writeln('See one: view:examples form. Use it: view:make shop/order --type=form --title="Your order" --fields=name,email');

        return 0;
    }

    private function assertFree(string $name, bool $isForced): void
    {
        if ($isForced) {
            return;
        }
        if ($this->files->isTemplate($name)) {
            throw new InvalidArgumentException(ViewFiles::label($name) . ' already exists. Add --force to replace all its text.');
        }
        if ($this->files->exists($name)) {
            throw new InvalidArgumentException(
                'There is already ' . ViewFiles::label($name, false) . ', and a template with the same name would be shown instead of it. Add --force if you want that.',
            );
        }
    }

    /**
     * Puts the text in the layout: outside sections when the layout has `{{content}}`, otherwise in its main section.
     */
    private function inLayout(string $text, string $layout): string
    {
        if (!$this->files->exists($layout)) {
            throw new InvalidArgumentException('There is no layout ' . ViewFiles::label($layout) . ". Create it: view:make {$layout} --type=layout");
        }
        $extends = "@extends('" . \str_replace('/', '.', $layout) . "')\n";
        if (!$this->files->isTemplate($layout)) {
            return $extends . $text;
        }

        $source = $this->files->read($layout);
        $sections = \array_diff(\array_column($source->names('yield'), 'name'), ['title', 'description']);
        if (\preg_match('/\{\{\s*content\s*\}\}/', $source->text) === 1 || $sections === []) {
            return $extends . $text;
        }
        $section = \array_first(\array_intersect(['content', 'body', 'main'], $sections)) ?? \array_first($sections);

        return $extends . "\n@section('{$section}')\n" . \rtrim($text) . "\n@endsection\n";
    }

    private static function withHead(string $type, string $text, string $name, ?string $title, ?string $description): string
    {
        if (!RunnerExamples::hasHead($type)) {
            if ($description !== null) {
                throw new InvalidArgumentException("The example \"{$type}\" has no --description.");
            }

            return $text;
        }

        $source = new RunnerSource($text);
        $head = $source->head();
        if ($title !== null) {
            $head['title'] = RunnerSource::code($title);
        } elseif (!\in_array($type, ['blank', 'layout'], true)) {
            $head['title'] ??= RunnerSource::code(RunnerExamples::words(\basename($name)));
        }
        if ($description !== null) {
            $head['description'] = RunnerSource::code($description);
        }

        return $source->withHead($head);
    }

    private static function inFolder(string $name, string $folder): string
    {
        return $folder === '' || \str_starts_with($name, $folder) ? $name : $folder . $name;
    }

    private static function howToShow(string $name, string $type, string $text): string
    {
        $short = \str_replace('/', '.', (string) \preg_replace('~^(?:Components|Layouts)/~', '', $name));
        if (\str_starts_with($name, 'Components/')) {
            return "Use it: <x-{$short}>...</x-{$short}>";
        }
        if (\str_starts_with($name, 'Layouts/')) {
            return "Use it: @extends('Layouts.{$short}') in a template, or \$this->setLayout('{$short}') in a controller.";
        }
        $values = \array_keys(\array_filter(RunnerSource::values(RunnerCompiler::compile($text, $name)), static fn(bool $isOptional): bool => !$isOptional));
        $given = $values === [] ? '' : ', [' . \implode(', ', \array_map(static fn(string $one): string => "'{$one}' => \${$one}", $values)) . ']';

        return 'Show it: $app->view->' . ($type === 'email' ? 'renderViewOnly' : 'renderView') . "('{$name}'{$given})";
    }
}
