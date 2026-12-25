<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use Atom\Terminal\Terminal;
use Closure;
use InvalidArgumentException;

/**
 * Terminal commands `env:list`, `env:get`, `env:set` and `env:validate`, guarded by the same rules as the MCP tools.
 */
final readonly class EnvTerminalCommands
{
    /**
     * @param Closure(): EnvManager $env Called for every command, so a long REPL session always sees the current files
     */
    public function __construct(
        private Closure $env,
    ) {
    }

    /**
     * @return array<string, array{Closure(list<string>, Terminal): int, string}>
     */
    public function definitions(): array
    {
        return [
            'env:validate' => [
                $this->validate(...),
                'Check .env against the installed Atom version, or one variable (`env:validate [KEY] [--json]`)',
            ],
            'env:list' => [$this->list(...), 'List .env variables with their access level, never values (`[--all] [--json]`)'],
            'env:get' => [$this->get(...), 'Read one .env variable; passwords, tokens and keys are refused (`env:get KEY [--json]`)'],
            'env:set' => [$this->set(...), 'Change one ordinary .env variable (`env:set KEY VALUE [--json]`)'],
        ];
    }

    /**
     * @param list<string> $args
     */
    private function validate(array $args, Terminal $terminal): int
    {
        [$names, $json] = self::split($args);
        $env = ($this->env)();
        $report = isset($names[0]) ? $env->inspect($names[0]) : $env->validate();
        $exitCode = $report['valid'] ? 0 : 1;
        if ($json) {
            return self::printJson($terminal, $report, $exitCode);
        }

        if (isset($names[0])) {
            $this->printVariable($terminal, $report);

            return $exitCode;
        }

        if ($report['issues'] !== []) {
            $terminal->table(['Level', 'Line', 'Variable', 'Message'], \array_map(
                static fn(array $issue): array => [
                    (string) $issue['severity'],
                    (string) ($issue['line'] ?? '-'),
                    $issue['key'] !== '' ? (string) $issue['key'] : '-',
                    (string) $issue['message'],
                ],
                $report['issues'],
            ));
        }

        $summary = "Atom {$report['atomVersion']}: {$report['variables']} variables, "
            . "{$report['errors']} errors, {$report['warnings']} warnings.";
        $report['valid'] ? $terminal->success($summary) : $terminal->error($summary);

        return $exitCode;
    }

    /**
     * @param list<string> $args
     */
    private function list(array $args, Terminal $terminal): int
    {
        $rows = ($this->env)()->list(\in_array('--all', $args, true));
        if (\in_array('--json', $args, true)) {
            return self::printJson($terminal, $rows);
        }

        $terminal->table(['Variable', 'Access', 'Type', 'In .env'], \array_map(
            static fn(array $row): array => [$row['key'], $row['access'], $row['type'], $row['set'] ? 'yes' : 'no'],
            $rows,
        ));

        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function get(array $args, Terminal $terminal): int
    {
        [$names, $json] = self::split($args);
        if (\count($names) !== 1) {
            throw new InvalidArgumentException('Usage: env:get KEY [--json]');
        }

        $variable = ($this->env)()->get($names[0]);
        if ($json) {
            return self::printJson($terminal, $variable);
        }

        $default = (string) \json_encode($variable['default'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $terminal->writeln($variable['set']
            ? "{$variable['key']}={$variable['value']}"
            : "{$variable['key']} is not set in .env, default: {$default}");
        self::printNotes($terminal, $variable['notes']);

        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function set(array $args, Terminal $terminal): int
    {
        [$parts, $json] = self::split($args);
        if (\count($parts) === 1 && \str_contains($parts[0], '=')) {
            $parts = \explode('=', $parts[0], 2);
        }
        if (\count($parts) !== 2) {
            throw new InvalidArgumentException('Usage: env:set KEY VALUE [--json] (quote a value that contains spaces)');
        }

        $change = ($this->env)()->set($parts[0], $parts[1]);
        if ($json) {
            return self::printJson($terminal, $change);
        }

        if ($change['changed']) {
            $terminal->success("{$change['key']} changed from " . ($change['previous'] ?? 'the default') . " to {$change['value']}.");
        } else {
            $terminal->info("{$change['key']} already has this value.");
        }
        self::printNotes($terminal, $change['notes']);

        return 0;
    }

    /**
     * @param array<string, mixed> $report
     */
    private function printVariable(Terminal $terminal, array $report): void
    {
        $name = (string) $report['key'];
        if (!$report['existsInCode']) {
            $similar = $report['similar'] !== [] ? ' Similar: ' . \implode(', ', $report['similar']) . '.' : '';
            $terminal->error("{$name} is not read by any PHP file of Atom {$report['atomVersion']}.{$similar}");

            return;
        }

        $terminal->table(['Property', 'Value'], [
            ['Variable', $name],
            ['Read as', (string) $report['type'] . ($report['choices'] !== [] ? ': ' . \implode(', ', $report['choices']) : '')],
            ['Configuration', $report['configPaths'] !== [] ? \implode(', ', $report['configPaths']) : '-'],
            ['PHP files', \implode(', ', $report['locations'])],
            ['Set in .env', $report['set'] ? 'yes' : 'no (the default is used)'],
            ['Access', (string) $report['access']],
        ]);
        foreach ($report['issues'] as $issue) {
            $message = "Line {$issue['line']}: {$name} {$issue['message']}";
            $issue['severity'] === EnvIssue::ERROR ? $terminal->error($message) : $terminal->warn($message);
        }
        if ($report['issues'] === []) {
            $terminal->success("{$name} is correct for Atom {$report['atomVersion']}.");
        }
    }

    /**
     * @param list<string> $notes
     */
    private static function printNotes(Terminal $terminal, array $notes): void
    {
        foreach ($notes as $note) {
            $terminal->warn($note);
        }
    }

    /**
     * @param list<string> $args
     * @return array{list<string>, bool} Arguments without `--json` and whether it was given
     */
    private static function split(array $args): array
    {
        return [
            \array_values(\array_filter($args, static fn(string $arg): bool => $arg !== '--json')),
            \in_array('--json', $args, true),
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function printJson(Terminal $terminal, array $data, int $exitCode = 0): int
    {
        $terminal->writeln((string) \json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

        return $exitCode;
    }
}
