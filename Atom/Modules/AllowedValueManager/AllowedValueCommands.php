<?php

declare(strict_types=1);

namespace Atom\Modules\AllowedValueManager;

use Atom\Terminal\CommandInput;
use Atom\Terminal\Terminal;
use Closure;

/**
 * Commands `allowed:*`. The terminal is trusted, so it may also switch off values of the framework.
 */
final readonly class AllowedValueCommands
{
    public function __construct(private AllowedValueManager $manager)
    {
    }

    public function register(Terminal $terminal): Terminal
    {
        $commands = [
            'allowed:lists' => ['', [], $this->showLists(...), 'Lists from the table allowed_values'],
            'allowed:show' => ['<list>', [], $this->showValues(...), 'Values of a list, such as users.status_id'],
            'allowed:add' => ['<list> <key>', ['label', 'description', 'order'], static function (AllowedValueAdmin $admin, CommandInput $input, Terminal $terminal): int {
                $id = $admin->add(
                    $input->argument('list'),
                    $input->argument('key'),
                    $input->option('label') ?? '',
                    $input->option('description') ?? '',
                    $input->number('order') ?? 100,
                );
                $terminal->success("Added with the number {$id}.");

                return 0;
            }, 'Add a value'],
            'allowed:change' => ['<list> <key>', ['label', 'description', 'order'], self::changing(static fn(AllowedValueAdmin $admin, CommandInput $input) => $admin->change(
                $input->argument('list'),
                $input->argument('key'),
                $input->option('label'),
                $input->option('description'),
                $input->number('order'),
            )), 'Change the label, description or order of a value'],
            'allowed:off' => ['<list> <key>', [], self::changing(
                static fn(AllowedValueAdmin $admin, CommandInput $input) => $admin->switchOff($input->argument('list'), $input->argument('key')),
            ), 'Stop offering a value; rows that have it keep it'],
            'allowed:on' => ['<list> <key>', [], self::changing(
                static fn(AllowedValueAdmin $admin, CommandInput $input) => $admin->switchOn($input->argument('list'), $input->argument('key')),
            ), 'Offer a value again'],
            'allowed:delete' => ['<list> <key>', [], self::changing(
                static fn(AllowedValueAdmin $admin, CommandInput $input) => $admin->delete($input->argument('list'), $input->argument('key')),
            ), 'Delete a value that no row has'],
            'allowed:history' => ['', ['list', 'limit'], $this->showHistory(...), 'Latest changes of allowed values'],
        ];

        foreach ($commands as $name => [$arguments, $options, $run, $description]) {
            $terminal = $terminal->withCommand($name, fn(array $written, Terminal $terminal): int => $run(
                $this->manager->forTerminal($terminal->database()),
                CommandInput::read($name, $written, $arguments, $options),
                $terminal,
            ), $description);
        }

        return $terminal;
    }

    private function showLists(AllowedValueAdmin $admin, CommandInput $input, Terminal $terminal): int
    {
        $rows = [];
        foreach ($admin->lists() as $list => $count) {
            $rows[] = [$list, (string) $count];
        }
        $terminal->table(['List', 'Values'], $rows);

        return 0;
    }

    private function showValues(AllowedValueAdmin $admin, CommandInput $input, Terminal $terminal): int
    {
        $terminal->table(['Id', 'Key', 'Label', 'Order', 'State'], \array_map(static fn(array $value): array => [
            (string) $value['id'],
            $value['key'],
            CommandInput::clean($value['label']),
            (string) $value['sort_order'],
            ($value['is_active'] ? 'on' : 'off') . ($value['is_system'] ? ', framework' : ''),
        ], $admin->values($input->argument('list'))));

        return 0;
    }

    private function showHistory(AllowedValueAdmin $admin, CommandInput $input, Terminal $terminal): int
    {
        $terminal->table(['When', 'Who', 'What', 'Value'], \array_map(static fn(array $row): array => [
            \date('Y-m-d H:i:s', $row['happened_at']),
            CommandInput::clean($row['actor_name']),
            $row['action'],
            "{$row['list']}.{$row['key']}",
        ], $admin->history($input->option('list') ?? '', $input->number('limit', 1, 200) ?? 50)));

        return 0;
    }

    /**
     * @param Closure(AllowedValueAdmin, CommandInput): mixed $change
     * @return Closure(AllowedValueAdmin, CommandInput, Terminal): int
     */
    private static function changing(Closure $change): Closure
    {
        return static function (AllowedValueAdmin $admin, CommandInput $input, Terminal $terminal) use ($change): int {
            $change($admin, $input);
            $terminal->success('Done. Other processes will see it after the time set in cacheSeconds.');

            return 0;
        };
    }
}
