<?php

declare(strict_types=1);

namespace Atom\Routing;

use Atom\Atom;
use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use BackedEnum;
use Closure;
use LogicException;
use ReflectionEnum;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Calls the function of a route and gives it what it asks for:
 *
 *     $router->get('/offer/{id}', static fn(int $id, Request $request): array => [...]);
 *
 * A parameter named like a part of the address gets its value, converted to the type of the parameter. `Request`, `Response` and
 * `Atom` are recognized by their types. The first and the second parameter without a type are the request and the response.
 */
final readonly class RouteCallback
{
    /**
     * @throws NotFoundException When the address has a value that does not fit the type, for example a text for `int $id`
     */
    public static function run(callable $callback, Request $request, Response $response): mixed
    {
        $function = $callback instanceof Closure ? $callback : $callback(...);
        $parameters = new ReflectionFunction($function)->getParameters();
        if ($parameters === []) {
            // It may still read them with func_get_args().
            return $function($request, $response);
        }

        $arguments = [];
        foreach ($parameters as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }
            $arguments[] = self::argument($parameter, $request, $response);
        }

        return $function(...$arguments);
    }

    private static function argument(ReflectionParameter $parameter, Request $request, Response $response): mixed
    {
        $type = $parameter->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : '';
        $isClass = $type instanceof ReflectionNamedType && !$type->isBuiltin();
        $values = $request->getRouteParams();
        $name = $parameter->getName();

        return match (true) {
            $isClass && $request instanceof $typeName => $request,
            $isClass && $response instanceof $typeName => $response,
            $isClass && isset(Atom::$app) && Atom::$app instanceof $typeName => Atom::$app,
            \array_key_exists($name, $values) => self::convert($values[$name], $typeName, $name),
            $parameter->getPosition() < 2 && \in_array($typeName, ['', 'mixed', 'object'], true)
                => $parameter->getPosition() === 0 ? $request : $response,
            $parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
            $parameter->allowsNull() => null,
            default => throw new LogicException("The function of the route {$request->getUrl()} needs \${$name}, but the address has no {{$name}}."),
        };
    }

    private static function convert(mixed $value, string $type, string $name): mixed
    {
        if (!\is_string($value)) {
            return $value;
        }
        if (\is_subclass_of($type, BackedEnum::class)) {
            $isNumber = (string) new ReflectionEnum($type)->getBackingType() === 'int';
            $key = $isNumber ? \filter_var($value, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) : $value;

            return ($key === null ? null : $type::tryFrom($key)) ?? throw new NotFoundException();
        }

        return match ($type) {
            '', 'string', 'mixed' => $value,
            'int' => \filter_var($value, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new NotFoundException(),
            'float' => \filter_var($value, \FILTER_VALIDATE_FLOAT, \FILTER_NULL_ON_FAILURE) ?? throw new NotFoundException(),
            'bool' => \filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new NotFoundException(),
            default => throw new LogicException("\${$name} comes from the address, so its type must be string, int, float, bool or an enum with values, not {$type}."),
        };
    }
}
