<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

use Atom\Atom;
use Atom\Terminal\CommandInput;
use Atom\Terminal\RouteReview;
use Atom\Terminal\Terminal;
use InvalidArgumentException;

/**
 * Command `audit`. It ends with the code 1 when there is an error, so it can stop a deployment.
 */
final readonly class AuditCommand
{
    public function __construct(private Audit $audit)
    {
    }

    public function register(Terminal $terminal): Terminal
    {
        return $terminal->withCommand(
            'audit',
            $this->run(...),
            'Look for mistakes in settings, outdated names, open doors and missing migrations '
                . '(`audit [--area=env,security] [--level=error|warning|info] [--app] [--strict] [--json]`)',
            fn(): array => \array_map(static fn(string $area): string => "--area={$area}", $this->audit->areas()),
        );
    }

    /**
     * @param list<string> $written
     */
    public function run(array $written, Terminal $terminal): int
    {
        $input = CommandInput::read('audit', $written, options: ['area', 'level', 'app?', 'strict?', 'json?']);
        $level = Severity::tryFrom($input->option('level') ?? Severity::Info->value)
            ?? throw new InvalidArgumentException('--level must be error, warning or info.');
        $root = \strtr($terminal->projectRoot(), '\\', '/');
        $check = fn(?Atom $app): AuditReport => $this->audit->run(new AuditContext($root, $terminal->database(...), $app), $input->names('area'));

        $all = $input->has('app') ? RouteReview::startApplication($root, $check) : $check(null);
        $shown = $all->atLeast($level);
        $terminal->returnValue($shown->toArray());
        if ($input->has('json')) {
            $terminal->writeJson($shown->toArray());
        } else {
            self::show($terminal, $shown, $all);
        }

        return $all->count(Severity::Error) > 0 || ($input->has('strict') && $all->count(Severity::Warning) > 0) ? 1 : 0;
    }

    private static function show(Terminal $terminal, AuditReport $report, AuditReport $all): void
    {
        foreach (\array_filter($report->findings) as $area => $findings) {
            $terminal->writeln($terminal->style(\strtoupper($area), 'bold'));
            foreach ($findings as $finding) {
                $text = CommandInput::clean(($finding->place !== '' ? "{$finding->place}: " : '') . $finding->message);
                match ($finding->severity) {
                    Severity::Error => $terminal->error($text),
                    Severity::Warning => $terminal->warn($text),
                    Severity::Info => $terminal->info($text),
                };
                if ($finding->advice !== '') {
                    $terminal->writeln('    ' . CommandInput::clean($finding->advice));
                }
            }
            $terminal->writeln();
        }

        $counts = \sprintf(
            'Errors: %d, warnings: %d, information: %d. Areas: %s.',
            $all->count(Severity::Error),
            $all->count(Severity::Warning),
            $all->count(Severity::Info),
            \implode(', ', \array_keys($all->findings)),
        );
        $all->count(Severity::Error) > 0 ? $terminal->error($counts) : $terminal->success($counts);
    }
}
