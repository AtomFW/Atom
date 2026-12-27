<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use Atom\Config\Settings;
use InvalidArgumentException;

/**
 * Switches that open access to `.env` variables. They are taken from the `.env` file itself on every call.
 *
 * A process variable, the configuration cache or `config/mcp.php` can only close the gate, never open it.
 * Anything unclear (a missing, repeated or misspelled switch) means "off" and "read-only".
 */
final readonly class EnvGate
{
    public const string ON = 'MCP_ENV_ON';
    public const string READ_ONLY = 'MCP_ENV_READ_ONLY';
    public const string WRITABLE = 'MCP_ENV_WRITABLE';
    public const string DENY = 'MCP_ENV_DENY';

    /**
     * @param list<list<string>> $writable Every list must contain the variable (none = no narrowing)
     * @param list<string> $deny
     */
    private function __construct(
        public bool $on,
        public bool $readOnly,
        private array $writable,
        private array $deny,
    ) {
    }

    public static function fromFile(EnvFile $file): self
    {
        $literal = \array_all(
            $file->entries(),
            static fn(EnvEntry $entry): bool => !$entry->interpolated
                || !\in_array($entry->key, [self::ON, self::READ_ONLY, self::WRITABLE, self::DENY], true),
        );
        $lists = static fn(string $key): array => \array_values(\array_filter(\array_map(
            static fn(EnvEntry $entry): array => self::patterns($entry->value),
            $file->findAll($key),
        )));

        return new self(
            on: $file->isValid() && $literal && self::isSet($file, self::ON, ['true', '(true)', '1']),
            readOnly: !self::isSet($file, self::READ_ONLY, ['false', '(false)', '0']),
            writable: $lists(self::WRITABLE),
            deny: \array_merge(...$lists(self::DENY)),
        );
    }

    /**
     * Applies the `env` section of `config/mcp.php`, which may only restrict access further.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException When a list is not a text, because ignoring it would open the variables it guards
     */
    public function tightenedBy(array $config): self
    {
        $writable = self::patterns(Settings::text($config['writable'] ?? ''));

        return new self(
            on: $this->on && (bool) ($config['on'] ?? true),
            readOnly: $this->readOnly || (bool) ($config['readOnly'] ?? false),
            writable: $writable !== [] ? [...$this->writable, $writable] : $this->writable,
            deny: [...$this->deny, ...self::patterns(Settings::text($config['deny'] ?? ''))],
        );
    }

    public function denies(string $key): bool
    {
        return self::matches($key, $this->deny);
    }

    public function allowsChange(string $key): bool
    {
        return \array_all($this->writable, static fn(array $patterns): bool => self::matches($key, $patterns));
    }

    /**
     * @param list<string> $expected
     */
    private static function isSet(EnvFile $file, string $key, array $expected): bool
    {
        $entries = $file->findAll($key);

        return \count($entries) === 1 && \in_array(\strtolower(\trim($entries[0]->value)), $expected, true);
    }

    /**
     * @return list<string>
     */
    private static function patterns(string $list): array
    {
        $names = \array_map(static fn(string $name): string => \strtoupper(\trim($name)), \explode(',', $list));

        return \array_values(\array_filter($names, static fn(string $name): bool => $name !== ''));
    }

    /**
     * @param list<string> $patterns Exact names or prefixes ending with `*`
     */
    private static function matches(string $key, array $patterns): bool
    {
        $name = \strtoupper($key);

        return \array_any($patterns, static fn(string $pattern): bool => \str_ends_with($pattern, '*')
            ? \str_starts_with($name, \substr($pattern, 0, -1))
            : $name === $pattern);
    }
}
