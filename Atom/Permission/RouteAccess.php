<?php

declare(strict_types=1);

namespace Atom\Permission;

use Atom\Config\Settings;
use Closure;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;

/**
 * What a route needs from the visitor.
 */
final readonly class RouteAccess
{
    /**
     * @param list<string> $permissions All of them are needed
     * @param bool $needsPassword The password must have been typed a moment ago
     * @param bool $isPublic Deliberately open; it matters only when nothing else is needed
     */
    public function __construct(
        public array $permissions = [],
        public bool $needsPassword = false,
        public bool $isPublic = false,
    ) {
    }

    /**
     * @param array<array-key, mixed>|bool $options Options `permission`, `confirmPassword` and `public` of a route or a group
     */
    public static function fromOptions(array|bool $options): self
    {
        if (\is_bool($options)) {
            return new self();
        }
        $access = new self(
            \array_values(\array_map(
                static fn(mixed $name): string => PermissionPattern::assertName(Settings::text($name)),
                (array) ($options['permission'] ?? []),
            )),
            (bool) ($options['confirmPassword'] ?? false),
            (bool) ($options['public'] ?? false),
        );
        if ($access->isPublic && !$access->isOpen()) {
            throw new InvalidArgumentException('A route cannot be public and need a permission or a password at the same time.');
        }

        return $access;
    }

    /**
     * Requirements written as attributes at whatever a route may run.
     */
    public static function ofHandler(mixed $handler): self
    {
        return match (true) {
            $handler instanceof Closure => self::of(new ReflectionFunction($handler)),
            \is_object($handler) => self::ofAction($handler::class, '__invoke'),
            \is_array($handler) => self::ofAction(self::controller($handler[0] ?? null), Settings::text($handler[1] ?? null)),
            default => new self(),
        };
    }

    /**
     * Joins requirements of a group, a route and its action. None is lost.
     */
    public function and(self $other): self
    {
        return new self(
            \array_values(\array_unique([...$this->permissions, ...$other->permissions])),
            $this->needsPassword || $other->needsPassword,
            $this->isPublic || $other->isPublic,
        );
    }

    /**
     * Tells whether anybody gets to the action.
     */
    public function isOpen(): bool
    {
        return $this->permissions === [] && !$this->needsPassword;
    }

    /**
     * @return class-string
     */
    private static function controller(mixed $controller): string
    {
        return match (true) {
            \is_object($controller) => $controller::class,
            \is_string($controller) && (\class_exists($controller) || \interface_exists($controller)) => $controller,
            default => throw new InvalidArgumentException('A route leads to a class that does not exist: ' . (\is_string($controller) ? $controller : \get_debug_type($controller)) . '.'),
        };
    }

    /**
     * @param class-string $controller
     */
    private static function ofAction(string $controller, string $action): self
    {
        $access = new self();
        for ($class = new ReflectionClass($controller); $class !== false; $class = $class->getParentClass()) {
            $access = $access->and(self::of($class));
            if ($class->hasMethod($action)) {
                $access = $access->and(self::of($class->getMethod($action)));
            }
        }

        return $access;
    }

    /**
     * @param ReflectionClass<object>|ReflectionFunctionAbstract $place
     */
    private static function of(ReflectionClass|ReflectionFunctionAbstract $place): self
    {
        $permissions = [];
        foreach ($place->getAttributes(RequirePermission::class) as $attribute) {
            $permissions = [...$permissions, ...$attribute->newInstance()->permissions];
        }

        return new self(
            $permissions,
            $place->getAttributes(ConfirmPassword::class) !== [],
            $place->getAttributes(PublicRoute::class) !== [],
        );
    }
}
