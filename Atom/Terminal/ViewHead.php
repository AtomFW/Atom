<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Head\PageHead;
use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerExamples;
use Atom\Runner\RunnerSource;
use InvalidArgumentException;

/**
 * Command `view:head`: shows or changes the title, description and other tags of a page, kept in `@head([...])`.
 */
final readonly class ViewHead
{
    private ViewFiles $files;

    public function __construct(string $projectRoot)
    {
        $this->files = new ViewFiles($projectRoot);
    }

    /**
     * @param list<string> $written
     */
    public function run(Terminal $terminal, array $written): int
    {
        $keys = \array_keys(PageHead::KEYS);
        $input = CommandInput::read('view:head', $written, '<view>', [...$keys, 'auto?', 'remove']);
        $name = ViewFiles::name($input->argument('view'));
        $source = $this->files->read($name);
        $before = $source->head();

        $remove = $input->names('remove');
        $unknown = \array_diff($remove, $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException('There is no "' . \implode('", "', $unknown) . '" in the head of a page. It has: ' . \implode(', ', $keys) . '.');
        }
        $after = \array_diff_key($before, \array_flip($remove));
        foreach ($keys as $key) {
            if ($input->has($key)) {
                $after[$key] = RunnerSource::code((string) $input->option($key));
            }
        }
        if ($input->has('auto')) {
            $guessed = $source->guessHead();
            // A name such as "Order details" is better than no title.
            $guessed['title'] ??= RunnerSource::code(RunnerExamples::words(\basename($name)));
            $after += $guessed;
        }

        // Always in the same order.
        $after = \array_replace(\array_intersect_key(PageHead::KEYS, $after), $after);
        if (\array_diff_assoc($after, $before) !== [] || \array_diff_key($before, $after) !== []) {
            $text = $source->withHead($after);
            if ($after !== []) {
                // Checks only the new list, because the rest may need conditions added by the application.
                RunnerCompiler::compile(new RunnerSource('')->withHead($after), $this->files->path($name));
            }
            $this->files->write($name, $text);
            $terminal->success('Changed ' . ViewFiles::label($name) . '.');
            $source = new RunnerSource($text);
        }
        $this->show($terminal, $source, $after);

        return 0;
    }

    /**
     * @param array<string, string> $head
     */
    private function show(Terminal $terminal, RunnerSource $source, array $head): void
    {
        $rows = [];
        foreach (PageHead::KEYS as $key => $about) {
            $rows[] = [$key, CommandInput::clean($head[$key] ?? '-'), self::note($key, $head[$key] ?? null) ?? $about];
        }
        $terminal->table(['Tag', 'Value', 'Note'], $rows);

        $layout = $source->layout();
        if ($layout !== null && !$this->isShownBy(\str_replace('.', '/', $layout))) {
            $terminal->warn("The layout {$layout} does not print these values. Write @head in its <head>.");
        }
    }

    private static function note(string $key, ?string $code): ?string
    {
        if ($code === null) {
            return match ($key) {
                'title' => 'Missing: add --title="..." or --auto',
                'description' => 'Missing: add --description="..." or --auto',
                default => null,
            };
        }
        // Only a text written in the template has a known length.
        $length = \preg_match('/^\'(.*)\'$/s', $code, $found) === 1 ? \mb_strlen(\stripslashes($found[1])) : 0;

        return match (true) {
            $key === 'title' && $length > 60 => "{$length} characters; search engines show about 60",
            $key === 'description' && $length > 160 => "{$length} characters; search engines show about 160",
            default => null,
        };
    }

    /**
     * Looks also at the layout of the layout. A layout written in PHP is not checked.
     */
    private function isShownBy(string $layout): bool
    {
        for ($i = 0; $i < 10 && $this->files->isTemplate($layout); $i++) {
            $source = $this->files->read($layout);
            if ($source->printsHead()) {
                return true;
            }
            $next = $source->layout();
            if ($next === null) {
                return false;
            }
            $layout = \str_replace('.', '/', $next);
        }

        return true;
    }
}
