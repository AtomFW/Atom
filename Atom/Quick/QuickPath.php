<?php

declare(strict_types=1);

namespace Atom\Quick;

use ArrayAccess;
use Atom\Support\DataRegistry;
use Closure;
use Generator;
use ReflectionMethod;
use ReflectionProperty;
use Traversable;
use WeakMap;

/**
 * Finds a value by a key such as `products.0.available` in arrays, lists and objects.
 *
 * - `first`, `last` and `count` work on every list that has no element with such a name.
 * - `(first|0)` tries the names one after another and takes the first one that leads to a value.
 * - In an object it reads public properties and the methods `getName()`, `isName()` and `hasName()`; no other method is
 *   ever called.
 * - A function (closure) in the data is run on first use, once for a whole text.
 */
final class QuickPath
{
    private const int MAX_NAMES_IN_MESSAGE = 10;

    /** @var WeakMap<object, mixed> Results of closures and lists made of collections. */
    private WeakMap $prepared;

    /**
     * @param DataRegistry|null $registry Passed to closures, which may read other values from it
     */
    public function __construct(private readonly ?DataRegistry $registry = null)
    {
        $this->prepared = new WeakMap();
    }

    /**
     * @param array<int|string, mixed> $data
     */
    public function find(array $data, string $key): QuickMatch
    {
        // The whole key may be one name, for example ['page.title' => 'Shop'].
        if (\array_key_exists($key, $data)) {
            return QuickMatch::found($this->unwrap($data[$key]));
        }

        \preg_match_all('/\([^)]*\)|[^.]+/', $key, $parts);

        return $this->walk($data, $parts[0], 0);
    }

    /**
     * @param list<string> $parts Names from which `$depth` have already been found
     */
    private function walk(mixed $value, array $parts, int $depth): QuickMatch
    {
        $value = $this->unwrap($value);
        if (!isset($parts[$depth])) {
            return QuickMatch::found($value);
        }

        $part = $parts[$depth];
        $names = \str_starts_with($part, '(') ? \explode('|', \substr($part, 1, -1)) : [$part];
        $deepest = null;
        foreach ($names as $name) {
            $step = $this->step($value, $name, \implode('.', \array_slice($parts, 0, $depth)), $depth);
            $match = $step->isFound ? $this->walk($step->value, $parts, $depth + 1) : $step;
            if ($match->isFound) {
                return $match;
            }
            if ($deepest === null || $match->depth > $deepest->depth) {
                $deepest = $match;
            }
        }

        return $deepest;
    }

    /**
     * Takes one element, property or getter.
     */
    private function step(mixed $value, string $name, string $parent, int $depth): QuickMatch
    {
        $label = $parent === '' ? 'the data' : "\"{$parent}\"";
        if (\is_object($value)) {
            $match = $this->stepIntoObject($value, $name, $label, $depth);
            if ($match->isFound || !$value instanceof Traversable || $value instanceof Generator) {
                return $match;
            }
            $value = $this->prepared[$value] ??= \iterator_to_array($value);
        }

        if (!\is_array($value)) {
            return QuickMatch::missing("{$label} is " . self::describe($value) . ", so it has no \"{$name}\".", $depth);
        }
        if (\array_key_exists($name, $value)) {
            return QuickMatch::found($value[$name]);
        }
        if ($parent !== '' && $name === 'count') {
            return QuickMatch::found(\count($value));
        }
        if ($value === []) {
            return QuickMatch::missing("{$label} is empty, so it has no \"{$name}\".", $depth);
        }

        return match (true) {
            $parent !== '' && $name === 'first' => QuickMatch::found(\array_first($value)),
            $parent !== '' && $name === 'last' => QuickMatch::found(\array_last($value)),
            default => QuickMatch::missing("{$label} has no \"{$name}\". It has: " . self::names(\array_keys($value)) . '.', $depth),
        };
    }

    private function stepIntoObject(object $object, string $name, string $label, int $depth): QuickMatch
    {
        if ($object instanceof ArrayAccess && $object->offsetExists($name)) {
            return QuickMatch::found($object->offsetGet($name));
        }

        if (\property_exists($object, $name)) {
            $property = new ReflectionProperty($object, $name);
            if ($property->isPublic() && !$property->isStatic()) {
                return $property->isVirtual() || $property->isInitialized($object)
                    ? QuickMatch::found($object->{$name})
                    : QuickMatch::missing("\"{$name}\" of {$label} was not set yet.", $depth);
            }
        } elseif (isset($object->{$name})) {
            return QuickMatch::found($object->{$name});
        }

        $suffix = \str_replace(['_', '-'], '', \ucwords($name, '_-'));
        foreach (['get', 'is', 'has'] as $prefix) {
            if (\method_exists($object, $prefix . $suffix)) {
                $method = new ReflectionMethod($object, $prefix . $suffix);
                if ($method->isPublic() && !$method->isStatic() && $method->getNumberOfRequiredParameters() === 0) {
                    return QuickMatch::found($method->invoke($object));
                }
            }
        }

        $class = \str_contains($object::class, '@') ? 'an object' : 'an object ' . $object::class;

        return QuickMatch::missing("{$label} is {$class} without a public \"{$name}\", get{$suffix}(), is{$suffix}() or has{$suffix}().", $depth);
    }

    private function unwrap(mixed $value): mixed
    {
        while ($value instanceof Closure) {
            $result = $this->prepared[$value] ?? null;
            if (!\is_array($result)) {
                // Wrapped, because the result may be null.
                $result = [$value($this->registry)];
                $this->prepared[$value] = $result;
            }
            $value = $result[0];
        }

        return $value;
    }

    private static function describe(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_string($value) => 'a text',
            default => 'a number',
        };
    }

    /**
     * @param list<int|string> $names
     */
    private static function names(array $names): string
    {
        $shown = \implode(', ', \array_slice($names, 0, self::MAX_NAMES_IN_MESSAGE));
        $hidden = \count($names) - self::MAX_NAMES_IN_MESSAGE;

        return $hidden > 0 ? "{$shown} and {$hidden} more" : $shown;
    }
}
