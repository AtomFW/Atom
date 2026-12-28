<?php

declare(strict_types=1);

namespace Atom\Routing;

use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Permission\RouteAccess;
use Closure;
use InvalidArgumentException;

/**
 * Functions called around a route: options `before` and `after` of a route or a group.
 *
 * `before` takes the same arguments as a route. When it returns anything other than null, that is the answer and the route
 * does not run. `after` gets the result of the route and returns the result to send.
 */
final readonly class RouteHooks
{
    /**
     * @param list<Closure> $before
     * @param list<Closure> $after
     */
    public function __construct(
        public array $before = [],
        public array $after = [],
    ) {
    }

    /**
     * @param array<array-key, mixed>|bool $options
     */
    public static function fromOptions(array|bool $options): self
    {
        return \is_bool($options) ? new self() : new self(self::functions($options, 'before'), self::functions($options, 'after'));
    }

    /**
     * Adds the functions of a route to those of its group: the group is first before the route and last after it.
     */
    public function around(self $inner): self
    {
        return new self([...$this->before, ...$inner->before], [...$inner->after, ...$this->after]);
    }

    /**
     * What the functions called before the route need from the visitor, written as their attributes.
     */
    public function access(): RouteAccess
    {
        $access = new RouteAccess();
        foreach ([...$this->before, ...$this->after] as $function) {
            $needed = RouteAccess::ofHandler($function);
            // A public function around the route does not make the route itself public.
            $access = $access->and(new RouteAccess($needed->permissions, $needed->needsPassword));
        }

        return $access;
    }

    /**
     * @param Closure(): mixed $route
     */
    public function run(Closure $route, Request $request, Response $response): mixed
    {
        foreach ($this->before as $before) {
            $answer = RouteCallback::run($before, $request, $response);
            if ($answer !== null) {
                return $answer;
            }
        }

        $result = $route();
        foreach ($this->after as $after) {
            $result = $after($result, $request, $response);
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $options
     * @return list<Closure>
     */
    private static function functions(array $options, string $name): array
    {
        $given = $options[$name] ?? [];
        $functions = [];
        foreach (\is_callable($given) || !\is_array($given) ? [$given] : $given as $function) {
            if (!\is_callable($function)) {
                // A function that is never called could leave the route without its protection.
                throw new InvalidArgumentException("The option \"{$name}\" of a route needs a function or a list of functions, not " . \get_debug_type($function) . '.');
            }
            $functions[] = $function(...);
        }

        return $functions;
    }
}
