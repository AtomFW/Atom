<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Generate\CodeMaker;
use Atom\Generate\GeneratedFile;

/**
 * Commands `controller:make`, `model:make`, `migration:make` and `module:make`.
 */
final readonly class CodeMake
{
    private CodeMaker $maker;

    public function __construct(string $projectRoot)
    {
        $this->maker = new CodeMaker($projectRoot);
    }

    /**
     * @param list<string> $written
     */
    public function controller(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('controller:make', $written, '<Name>', ['actions']);

        return $this->create($terminal, $this->maker->controller($input->argument('Name'), $input->names('actions') ?: ['index']));
    }

    /**
     * @param list<string> $written
     */
    public function model(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('model:make', $written, '<Name> <table>', ['fields']);

        return $this->create($terminal, $this->maker->model($input->argument('Name'), $input->argument('table'), $input->names('fields') ?: ['name']));
    }

    /**
     * @param list<string> $written
     */
    public function migration(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('migration:make', $written, '<table>', ['fields']);

        return $this->create($terminal, $this->maker->migration($input->argument('table'), $input->names('fields') ?: ['name']));
    }

    /**
     * @param list<string> $written
     */
    public function module(Terminal $terminal, array $written): int
    {
        return $this->create($terminal, $this->maker->module(CommandInput::read('module:make', $written, '<Name>')->argument('Name')));
    }

    private function create(Terminal $terminal, GeneratedFile $file): int
    {
        $this->maker->write($file);
        $terminal->success("Created {$file->path}.");
        foreach ($file->next as $step) {
            $terminal->writeln($step);
        }

        return 0;
    }
}
