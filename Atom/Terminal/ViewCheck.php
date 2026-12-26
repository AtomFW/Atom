<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Atom;
use Atom\Quick\QuickException;
use Atom\Runner\Runner;
use Atom\Runner\RunnerCompiler;
use Atom\Runner\RunnerException;
use Atom\Runner\RunnerSource;

/**
 * Command `view:check`: reads all Runner templates and shows their mistakes: an `@if` without its end, wrong PHP code,
 * a value in an unsafe place, a layout or a component that does not exist. It ends with the code 1 when it finds any,
 * so it can stop a deployment.
 *
 * With `--app` the application starts first. It is needed when the application adds its own conditions.
 */
final readonly class ViewCheck
{
    private ViewFiles $files;

    public function __construct(private string $projectRoot)
    {
        $this->files = new ViewFiles($projectRoot);
    }

    /**
     * @param list<string> $written
     */
    public function run(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('view:check', $written, options: ['app?']);
        $runner = $input->has('app')
            ? RouteReview::startApplication($this->projectRoot, static fn(Atom $app): Runner => $app->runner)
            : new Runner();
        $names = $this->files->all(onlyTemplates: true);
        $wrong = 0;
        foreach ($names as $name) {
            $mistakes = $this->mistakes($name, $runner);
            $wrong += $mistakes === [] ? 0 : 1;
            \array_walk($mistakes, $terminal->error(...));
        }

        if ($wrong > 0) {
            $terminal->warn("{$wrong} of " . \count($names) . ' templates have a mistake.');

            return 1;
        }
        $terminal->success('Templates without mistakes: ' . \count($names) . '.');

        return 0;
    }

    /**
     * @return list<string>
     */
    private function mistakes(string $name, Runner $runner): array
    {
        $file = $this->files->path($name);
        $source = new RunnerSource((string) \file_get_contents($file));
        $mistakes = [];
        try {
            RunnerCompiler::compile($source->text, $file, $runner);
        } catch (RunnerException | QuickException $e) {
            $mistakes[] = $e->getMessage();
        }
        foreach ($source->parts() as $part) {
            if (!$this->files->exists(\str_replace('.', '/', $part['name']))) {
                $mistakes[] = "{$part['kind']} needs the view \"{$part['name']}\", which does not exist ({$file} on line {$part['line']}).";
            }
        }

        return $mistakes;
    }
}
