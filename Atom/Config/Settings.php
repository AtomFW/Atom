<?php

declare(strict_types=1);

namespace Atom\Config;

use InvalidArgumentException;
use SensitiveParameter;
use Stringable;

/**
 * Reads values of a known type from an array of settings, such as a part of the configuration.
 *
 * A setting that is missing, null or impossible to convert (for example a list where a text is expected) gives the default.
 */
final readonly class Settings
{
    /**
     * @param array<array-key, mixed> $values
     */
    private function __construct(#[SensitiveParameter] private array $values)
    {
    }

    /**
     * @param mixed $values Anything other than an array is treated as a part without settings
     */
    public static function of(#[SensitiveParameter] mixed $values): self
    {
        return new self(\is_array($values) ? $values : []);
    }

    public function string(string $name, string $default = ''): string
    {
        $value = $this->values[$name] ?? null;

        return \is_scalar($value) || $value instanceof Stringable ? (string) $value : $default;
    }

    public function int(string $name, int $default = 0): int
    {
        $value = $this->values[$name] ?? null;

        return \is_scalar($value) ? (int) $value : $default;
    }

    public function float(string $name, float $default = 0.0): float
    {
        $value = $this->values[$name] ?? null;

        return \is_scalar($value) ? (float) $value : $default;
    }

    /**
     * Converts like PHP does, so every text other than `''` and `'0'` is true.
     */
    public function bool(string $name, bool $default = false): bool
    {
        return (bool) ($this->values[$name] ?? $default);
    }

    /**
     * A nested part, empty when it is missing.
     */
    public function section(string $name): self
    {
        return self::of($this->values[$name] ?? null);
    }

    /**
     * Converts a value that has to be one text. It is meant for settings where a default used instead of a wrong value
     * could open something that should stay closed.
     *
     * @throws InvalidArgumentException When the value is an array or an object without a text
     */
    public static function text(#[SensitiveParameter] mixed $value): string
    {
        return $value === null || \is_scalar($value) || $value instanceof Stringable
            ? (string) $value
            : throw new InvalidArgumentException('One text is needed here, not a value of the type ' . \get_debug_type($value) . '.');
    }

    /**
     * Converts a list of texts. A wrong entry is refused, because skipping it could change the meaning of the whole list.
     *
     * @param array<array-key, mixed> $values
     * @return list<string>
     * @throws InvalidArgumentException When an entry is an array or an object without a text
     */
    public static function texts(#[SensitiveParameter] array $values): array
    {
        $texts = [];
        foreach ($values as $value) {
            $texts[] = $value === null || \is_scalar($value) || $value instanceof Stringable
                ? (string) $value
                : throw new InvalidArgumentException('A list of texts has an entry of the type ' . \get_debug_type($value) . '.');
        }

        return $texts;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $all = [];
        foreach ($this->values as $name => $value) {
            $all[(string) $name] = $value;
        }

        return $all;
    }
}
