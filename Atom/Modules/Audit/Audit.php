<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

use Atom\Atom;
use Atom\Modules\Audit\Check\ConfigCheck;
use Atom\Modules\Audit\Check\EnvironmentCheck;
use Atom\Modules\Audit\Check\FilesCheck;
use Atom\Modules\Audit\Check\ModulesCheck;
use Atom\Modules\Audit\Check\OutdatedCheck;
use Atom\Modules\Audit\Check\RoutesCheck;
use Atom\Modules\Audit\Check\SecurityCheck;
use Atom\Modules\Audit\Check\ServerCheck;
use Atom\Modules\Audit\Check\ServicesCheck;
use Atom\Modules\Audit\Check\ViewsCheck;
use Atom\Modules\Contract\Module;
use Atom\Terminal\Terminal;
use InvalidArgumentException;
use Override;
use Throwable;

/**
 * Looks through the whole application: mistakes in settings, names from older versions of Atom, open doors, missing migrations,
 * wrong templates. It changes nothing.
 *
 *     php atom.php audit
 *     $report = atom_module(Audit::class)->run(new AuditContext($root, app: $app));
 */
final class Audit extends Module
{
    /** @var list<AuditCheckInterface> Checks of the application */
    private array $added = [];

    /**
     * Adds a check of the application, also to an area that already exists.
     */
    public function add(AuditCheckInterface $check): void
    {
        $this->added[] = $check;
    }

    /**
     * @return list<string>
     */
    public function areas(): array
    {
        return \array_keys($this->checks());
    }

    /**
     * Made only for an audit, because the module starts with every request.
     *
     * @return array<string, list<AuditCheckInterface>>
     */
    private function checks(): array
    {
        $byArea = [];
        $checks = [
            new EnvironmentCheck(), new ConfigCheck(), new OutdatedCheck(), new SecurityCheck(), new ModulesCheck(),
            new ServerCheck(), new FilesCheck(), new ServicesCheck(), new ViewsCheck(), new RoutesCheck(), ...$this->added,
        ];
        foreach ($checks as $check) {
            $byArea[$check->area()][] = $check;
        }

        return $byArea;
    }

    /**
     * @param list<string> $areas All when empty
     */
    public function run(AuditContext $context, array $areas = []): AuditReport
    {
        $unknown = \array_diff($areas, $this->areas());
        if ($unknown !== []) {
            throw new InvalidArgumentException('There is no area ' . \implode(', ', $unknown) . '. Areas: ' . \implode(', ', $this->areas()) . '.');
        }

        $findings = [];
        foreach ($this->checks() as $area => $checks) {
            if ($areas !== [] && !\in_array($area, $areas, true)) {
                continue;
            }
            $findings[$area] = [];
            foreach ($checks as $check) {
                try {
                    foreach ($check->check($context) as $finding) {
                        $findings[$area][] = $finding;
                    }
                } catch (Throwable $e) {
                    // One check that fails must not hide what the others found.
                    $findings[$area][] = Finding::error(
                        'This area was not checked to the end: ' . $e::class . '.',
                        'Correct the other findings first, then run the audit again.',
                        \basename($e->getFile()) . ':' . $e->getLine(),
                    );
                }
            }
            \usort($findings[$area], static fn(Finding $a, Finding $b): int => $b->severity->weight() <=> $a->severity->weight());
        }

        return new AuditReport($findings);
    }

    /**
     * Context of the application that is running now.
     */
    public static function contextOf(Atom $app): AuditContext
    {
        return new AuditContext(\rtrim(\strtr(Atom::$ROOT_DIR, '\\', '/'), '/'), static fn() => $app->db, $app);
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return new AuditCommand($this)->register($terminal);
    }
}
