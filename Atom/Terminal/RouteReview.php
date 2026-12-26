<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Atom;
use Atom\Permission\RouteAccess;
use InvalidArgumentException;
use LogicException;

/**
 * Command `route:review`: shows routes of the application that anybody can use and nobody marked as deliberately open.
 * It ends with the code 1 when it finds any, so it can stop a deployment.
 */
final readonly class RouteReview
{
    public function __construct(private string $projectRoot)
    {
    }

    /**
     * @param list<string> $written
     */
    public function run(Terminal $terminal, array $written): int
    {
        $input = CommandInput::read('route:review', $written, options: ['all?']);
        $routes = $this->routes();
        $isForgotten = static fn(array $route): bool => $route['access']->isOpen() && !$route['access']->isPublic;
        $forgotten = \array_filter($routes, $isForgotten);
        $shown = $input->has('all') ? $routes : $forgotten;

        if ($shown !== []) {
            $terminal->table(['Method', 'Address', 'Needs', 'Runs'], \array_map(static fn(array $route): array => [
                $route['method'],
                $route['address'],
                self::describe($route['access']),
                $route['runs'],
            ], \array_values($shown)));
        }
        if ($forgotten === []) {
            $terminal->success('Every route (' . \count($routes) . ') needs a permission or is marked as public.');

            return 0;
        }

        $terminal->warn(\count($forgotten) . ' of ' . \count($routes) . ' routes need no permission.');
        $terminal->writeln("Give each one ['permission' => '...'], or ['public' => true] when everybody may use it or its action checks the visitor.");

        return 1;
    }

    /**
     * @return list<array{method: string, address: string, access: RouteAccess, runs: string}>
     */
    private function routes(): array
    {
        $entryFile = $this->projectRoot . '/public/index.php';
        if (!\is_file($entryFile)) {
            throw new InvalidArgumentException('There is no public/index.php, in which routes are written.');
        }

        $routes = null;
        Atom::insteadOfRun(static function (Atom $app) use (&$routes): void {
            $routes = $app->router->review();
        });
        (static fn(): mixed => require $entryFile)();

        return $routes ?? throw new LogicException('public/index.php did not call $app->run().');
    }

    private static function describe(RouteAccess $access): string
    {
        $needs = [...$access->permissions, ...($access->needsPassword ? ['password typed again'] : [])];

        return match (true) {
            $needs !== [] => \implode(', ', $needs),
            $access->isPublic => 'nothing, public',
            default => 'NOTHING',
        };
    }
}
