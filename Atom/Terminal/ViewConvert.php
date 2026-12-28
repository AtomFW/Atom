<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Runner\RunnerConversion;
use Atom\Runner\RunnerConverter;
use Atom\Runner\RunnerException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Command `view:convert`: makes a Runner template of a plain PHP view.
 *
 * The PHP file stays until `--remove`, but the template is shown instead of it. Deleting the template brings the old view back.
 */
final readonly class ViewConvert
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
        $isAll = \in_array('--all', $written, true);
        $input = CommandInput::read('view:convert', $written, $isAll ? '' : '<view>', ['all?', 'show?', 'escape?', 'force?', 'remove?']);
        if ($input->has('show') && ($input->has('remove') || $input->has('force'))) {
            throw new InvalidArgumentException('--show changes no file, so it cannot be used with --remove or --force.');
        }
        if (!$isAll) {
            return $this->one($terminal, $input, self::nameOf($input->argument('view')));
        }

        $names = \array_filter($this->files->all(), fn(string $name): bool => !$this->files->isTemplate($name));
        if ($names === []) {
            $terminal->info('There are no plain PHP views without a template.');

            return 0;
        }
        $failed = 0;
        foreach ($names as $name) {
            try {
                $this->one($terminal, $input, $name);
            } catch (InvalidArgumentException | RuntimeException $e) {
                $failed++;
                $terminal->error(ViewFiles::label($name, false) . ' stays as it is: ' . $e->getMessage());
            }
        }

        return $failed === 0 ? 0 : 1;
    }

    /**
     * @throws InvalidArgumentException|RunnerException When there is no such view or it cannot become a template
     */
    public function convert(string $name, bool $isEscaping = false): RunnerConversion
    {
        $file = $this->files->path($name, false);
        if (!\is_file($file)) {
            throw new InvalidArgumentException('There is no PHP view ' . ViewFiles::label($name, false) . '.');
        }

        return RunnerConverter::convert((string) \file_get_contents($file), ViewFiles::label($name, false), $isEscaping);
    }

    private function one(Terminal $terminal, CommandInput $input, string $name): int
    {
        $conversion = $this->convert($name, $input->has('escape'));
        if ($input->has('show')) {
            $terminal->write(\rtrim($conversion->text) . "\n");
            $this->notes($terminal, $conversion);

            return 0;
        }
        if ($this->files->isTemplate($name) && !$input->has('force')) {
            throw new InvalidArgumentException(ViewFiles::label($name) . ' already exists. Add --force to replace all its text.');
        }

        $this->files->write($name, $conversion->text);
        $terminal->success('Created ' . ViewFiles::label($name) . ' from ' . ViewFiles::label($name, false) . '.');
        $this->notes($terminal, $conversion);
        if ($input->has('remove')) {
            $old = $this->files->path($name, false);
            if (!@\unlink($old)) {
                throw new RuntimeException("The file {$old} cannot be deleted.");
            }
            $terminal->info('Deleted ' . ViewFiles::label($name, false) . '.');
        } else {
            $terminal->writeln('The PHP file stays, but is not used any more. Compare the page, then delete one of the two files.');
        }

        return 0;
    }

    private function notes(Terminal $terminal, RunnerConversion $conversion): void
    {
        if ($conversion->notes === []) {
            return;
        }
        $terminal->table(['Line', 'Look at'], \array_map(
            static fn(array $note): array => [(string) $note['line'], CommandInput::clean($note['note'])],
            $conversion->notes,
        ));
        if (\array_any($conversion->notes, static fn(array $note): bool => \str_contains($note['note'], 'without escaping'))) {
            $terminal->warn('Values printed as {!! !!} are not escaped, the same as in the PHP file. Change those that are not HTML to {{ }}, or use --escape.');
        }
    }

    /**
     * Accepts also the path of the file: `resources/Views/shop/cart.php`.
     */
    private static function nameOf(string $written): string
    {
        return ViewFiles::name((string) \preg_replace('~^(?:\./)?resources/Views/~i', '', \strtr($written, '\\', '/')));
    }
}
