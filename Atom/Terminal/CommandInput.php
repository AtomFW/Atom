<?php

declare(strict_types=1);

namespace Atom\Terminal;

use InvalidArgumentException;

/**
 * Words written after the name of a command: `<list> <key> [--label=]`. Anything unexpected throws the correct usage.
 */
final readonly class CommandInput
{
    /**
     * @param array<string, string> $arguments
     * @param array<string, string> $options
     */
    private function __construct(
        private array $arguments,
        private array $options,
    ) {
    }

    /**
     * @param list<string> $written
     * @param string $arguments Names of required arguments, such as `<user> <role>`
     * @param list<string> $options Names of options that need a value; a name ending with `?` may stand alone, as `--dry-run`
     */
    public static function read(string $command, array $written, string $arguments = '', array $options = []): self
    {
        $flags = $known = [];
        foreach ($options as $option) {
            $name = \rtrim($option, '?');
            $known[] = $name;
            if ($name !== $option) {
                $flags[] = $name;
            }
        }
        $names = $arguments === '' ? [] : \explode(' ', \str_replace(['<', '>'], '', $arguments));
        $usage = \implode('', \array_map(
            static fn(string $name): string => \in_array($name, $flags, true) ? " [--{$name}]" : " [--{$name}=]",
            $known,
        ));
        $usage = 'Usage: ' . \trim("{$command} {$arguments}") . $usage;

        $given = $values = [];
        foreach ($written as $word) {
            if (!\str_starts_with($word, '--')) {
                $values[] = $word;
                continue;
            }
            [$name, $value] = [...\explode('=', \substr($word, 2), 2), ''];
            if (!\in_array($name, $known, true) || ($value === '' && !\in_array($name, $flags, true))) {
                throw new InvalidArgumentException($usage);
            }
            $given[$name] = $value;
        }
        if (\count($values) !== \count($names)) {
            throw new InvalidArgumentException($usage);
        }

        return new self(\array_combine($names, $values), $given);
    }

    public function argument(string $name): string
    {
        return $this->arguments[$name];
    }

    public function hasArgument(string $name): bool
    {
        return isset($this->arguments[$name]);
    }

    public function option(string $name): ?string
    {
        return $this->options[$name] ?? null;
    }

    public function has(string $option): bool
    {
        return isset($this->options[$option]);
    }

    public function number(string $option, int $min = 0, int $max = \PHP_INT_MAX): ?int
    {
        if (!isset($this->options[$option])) {
            return null;
        }
        $number = \filter_var($this->options[$option], \FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $number === false ? throw new InvalidArgumentException("--{$option} must be a whole number from {$min}" . ($max === \PHP_INT_MAX ? '.' : " to {$max}.")) : $number;
    }

    /**
     * @return list<string> Names separated by commas
     */
    public function names(string $option): array
    {
        return \array_values(\array_diff(\array_map(\trim(...), \explode(',', $this->options[$option] ?? '')), ['']));
    }

    /**
     * Texts written by people must not control the terminal.
     */
    public static function clean(string $text): string
    {
        return (string) \preg_replace('/\p{C}+/u', ' ', $text);
    }
}
