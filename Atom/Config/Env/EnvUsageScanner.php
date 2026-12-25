<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use PhpToken;

/**
 * Finds `env('KEY', default)`, `getEnvironmentVariable('KEY')` and `$_ENV['KEY']` in one tokenized PHP file.
 * `getenv()` is skipped on purpose: `.env` values are not copied to the process environment, so it never sees them.
 *
 * In configuration files it also follows the array nesting, so every variable is linked to its configuration key
 * and to the driver names listed in the neighbouring `choices` array.
 */
final class EnvUsageScanner
{
    /** @var list<string> */
    private const array READERS = ['env', 'getenvironmentvariable'];

    /** @var array<int, EnvType> */
    private const array CASTS = [
        \T_BOOL_CAST => EnvType::Boolean,
        \T_INT_CAST => EnvType::Integer,
        \T_DOUBLE_CAST => EnvType::Decimal,
        \T_STRING_CAST => EnvType::Text,
    ];

    /** @var list<PhpToken> */
    private array $tokens = [];

    /** @var list<array{array: bool, key: ?string}> */
    private array $frames = [];

    /** @var array<string, list<string>> */
    private array $choices = [];

    public function __construct(
        private readonly string $file,
        private readonly ?string $configSection = null,
    ) {
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<EnvDefinition>
     */
    public function scan(array $tokens): array
    {
        $this->tokens = \array_values(\array_filter($tokens, static fn(PhpToken $token): bool => !$token->isIgnorable()));
        $this->frames = [];
        $this->choices = [];

        $found = [];
        foreach ($this->tokens as $i => $token) {
            $this->followNesting($i, $token);

            $keyIndex = $this->keyIndexOf($i, $token);
            if ($keyIndex !== null) {
                $found[] = [$this->describe($i, $keyIndex), $this->path()];
            }
        }

        if ($this->configSection === null) {
            return \array_column($found, 0);
        }

        return \array_map(fn(array $entry): EnvDefinition => $this->withConfigPath($entry[0], $entry[1]), $found);
    }

    /**
     * Returns the index of the literal variable name when the token starts a supported read.
     */
    private function keyIndexOf(int $i, PhpToken $token): ?int
    {
        $isReader = $token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED])
            && \in_array(\strtolower(\ltrim($token->text, '\\')), self::READERS, true)
            && ($this->tokens[$i + 1] ?? null)?->text === '('
            && !($this->tokens[$i - 1] ?? null)?->is(\T_FUNCTION);
        $isSuperglobal = $token->is(\T_VARIABLE) && $token->text === '$_ENV' && ($this->tokens[$i + 1] ?? null)?->text === '[';

        $literal = $this->tokens[$i + 2] ?? null;
        $after = ($this->tokens[$i + 3] ?? null)?->text;

        return ($isReader || $isSuperglobal)
            && $literal !== null
            && $literal->is(\T_CONSTANT_ENCAPSED_STRING)
            && \in_array($after, [',', ')', ']'], true)
            && \preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', self::unquote($literal->text)) === 1
                ? $i + 2
                : null;
    }

    private function describe(int $callIndex, int $keyIndex): EnvDefinition
    {
        $hasDefault = false;
        $default = null;
        $separator = $this->tokens[$keyIndex + 1];

        if ($separator->text === ',') {
            [$hasDefault, $default] = $this->literalAt($keyIndex + 2);
        } elseif ($separator->text === ')') {
            $hasDefault = true;
        }

        $before = $this->tokens[$callIndex - 1] ?? null;
        $type = $before !== null && isset(self::CASTS[$before->id])
            ? self::CASTS[$before->id]
            : match (true) {
                \is_bool($default) => EnvType::Boolean,
                \is_int($default) => EnvType::Integer,
                \is_float($default) => EnvType::Decimal,
                default => EnvType::Text,
            };

        return new EnvDefinition(
            key: self::unquote($this->tokens[$keyIndex]->text),
            type: $type,
            hasLiteralDefault: $hasDefault,
            default: $default,
            locations: [$this->file . ':' . $this->tokens[$callIndex]->line],
        );
    }

    /**
     * Reads a default value that is a single literal; anything computed is reported as unknown.
     *
     * @return array{bool, string|int|float|bool|null}
     */
    private function literalAt(int $i): array
    {
        $negative = ($this->tokens[$i] ?? null)?->text === '-';
        $token = $this->tokens[$negative ? $i + 1 : $i] ?? null;
        $end = ($this->tokens[$negative ? $i + 2 : $i + 1] ?? null)?->text;
        if ($token === null || ($end !== ')' && $end !== ',')) {
            return [false, null];
        }

        if ($token->is(\T_LNUMBER)) {
            $number = \intval(\str_replace('_', '', $token->text), 0);
            return [true, $negative ? -$number : $number];
        }
        if ($token->is(\T_DNUMBER)) {
            $number = (float) \str_replace('_', '', $token->text);
            return [true, $negative ? -$number : $number];
        }
        if ($token->is(\T_CONSTANT_ENCAPSED_STRING)) {
            return [true, self::unquote($token->text)];
        }

        return match (\strtolower(\ltrim($token->text, '\\'))) {
            'true' => [true, true],
            'false' => [true, false],
            'null' => [true, null],
            default => [false, null],
        };
    }

    private function followNesting(int $i, PhpToken $token): void
    {
        switch ($token->text) {
            case '[':
            case '(':
                $this->frames[] = ['array' => $token->text === '[', 'key' => null];
                return;
            case ']':
            case ')':
                \array_pop($this->frames);
                return;
        }

        $top = \count($this->frames) - 1;
        if ($top < 0 || $this->frames[$top]['array'] === false) {
            return;
        }

        if ($token->text === ',') {
            $this->frames[$top]['key'] = null;
            return;
        }

        if (!$token->is(\T_DOUBLE_ARROW)) {
            return;
        }

        $name = $this->tokens[$i - 1] ?? null;
        $key = $name !== null && $name->is(\T_CONSTANT_ENCAPSED_STRING) ? self::unquote($name->text) : '*';
        $this->frames[$top]['key'] = $key;

        $path = $this->path();
        if ($key !== '*' && \count($path) > 1 && $path[\count($path) - 2] === 'choices') {
            $this->choices[\implode('.', \array_slice($path, 0, -2))][] = $key;
        }
    }

    /**
     * @return list<string>
     */
    private function path(): array
    {
        $path = [];
        foreach ($this->frames as $frame) {
            if ($frame['array'] && $frame['key'] !== null) {
                $path[] = $frame['key'];
            }
        }

        return $path;
    }

    /**
     * @param list<string> $path
     */
    private function withConfigPath(EnvDefinition $usage, array $path): EnvDefinition
    {
        $isDriver = $path !== [] && $path[\count($path) - 1] === 'default';

        return new EnvDefinition(
            key: $usage->key,
            type: $usage->type,
            hasLiteralDefault: $usage->hasLiteralDefault,
            default: $usage->default,
            choices: $isDriver ? ($this->choices[\implode('.', \array_slice($path, 0, -1))] ?? []) : [],
            configPaths: [\implode('.', [(string) $this->configSection, ...$path])],
            locations: $usage->locations,
        );
    }

    private static function unquote(string $literal): string
    {
        return \stripslashes(\substr($literal, 1, -1));
    }
}
