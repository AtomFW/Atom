<?php

declare(strict_types=1);

namespace Atom\Runner;

use Atom\Config\Settings;

/**
 * Attributes given to a component, `$attributes`. Print them with `@attributes(['class' => 'alert'])` or
 * `<div {{ $attributes }}>`.
 */
final readonly class RunnerAttributes
{
    /**
     * @param array<string, mixed> $values
     * @param list<string> $dynamic Names whose values are not written in the template, so they are checked before printing
     */
    public function __construct(private array $values = [], private array $dynamic = [])
    {
    }

    public function has(string $name): bool
    {
        return \array_key_exists($name, $this->values);
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->values[$name] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }

    public function only(string ...$names): self
    {
        return new self(\array_intersect_key($this->values, \array_flip($names)), $this->dynamic);
    }

    public function except(string ...$names): self
    {
        return new self(\array_diff_key($this->values, \array_flip($names)), $this->dynamic);
    }

    /**
     * Adds default values. Classes are joined, any other attribute given to the component wins.
     *
     * @param array<string, mixed> $defaults
     */
    public function merge(array $defaults): self
    {
        $values = [...$defaults, ...$this->values];
        if (isset($defaults['class'], $this->values['class'])) {
            $values['class'] = \trim(self::classes($defaults['class']) . ' ' . self::classes($this->values['class']));
        }
        $added = \array_keys(\array_diff_key($defaults, $this->values));

        return new self($values, \array_values(\array_unique([...$this->dynamic, ...$added])));
    }

    public function isDynamic(string $name): bool
    {
        return \in_array($name, $this->dynamic, true);
    }

    /**
     * Joins classes: `['box', 'active' => $isActive]` gives `box active` or `box`.
     *
     * @param mixed $classes Text, or a list of texts and conditions
     */
    public static function classes(mixed $classes): string
    {
        if (!\is_array($classes)) {
            return \trim(Settings::text($classes));
        }

        $chosen = [];
        foreach ($classes as $name => $isUsed) {
            $class = \is_int($name) ? Settings::text($isUsed) : ($isUsed ? $name : '');
            if (\trim($class) !== '') {
                $chosen[] = \trim($class);
            }
        }

        return \implode(' ', $chosen);
    }
}
