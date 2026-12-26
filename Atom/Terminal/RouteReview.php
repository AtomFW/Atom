<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Atom;
use Atom\Permission\RouteAccess;
use Closure;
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
        return self::startApplication($this->projectRoot, static fn(Atom $app): array => $app->router->review());
    }

    /**
     * Starts the application, but instead of answering a request reads something from it.
     *
     * @template T
     * @param Closure(Atom): T $read
     * @return T
     */
    public static function startApplication(string $projectRoot, Closure $read): mixed
    {
        $entryFile = $projectRoot . '/public/index.php';
        if (!\is_file($entryFile)) {
            throw new InvalidArgumentException('There is no public/index.php, which starts the application.');
        }

        $result = [];
        Atom::insteadOfRun(static function (Atom $app) use (&$result, $read): void {
            $result = [$read($app)];
        });
        (static fn(): mixed => require $entryFile)();

        return $result === [] ? throw new LogicException('public/index.php did not call $app->run().') : $result[0];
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
