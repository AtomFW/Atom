<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

use PhpToken;

/**
 * Looks in the code of the project for names that Atom no longer has, and for classes of `Atom\` and `App\` without a file.
 */
final class ProjectCode
{
    private const array DIRECTORIES = ['Atom' => 'Atom', 'App' => 'app'];

    /** @var array<string, list<string>> Names in a directory, kept because many files use the same classes */
    private array $entries = [];

    public function __construct(private readonly string $root)
    {
    }

    /**
     * @return iterable<Finding>
     */
    public function findings(string $file, string $source): iterable
    {
        $tokens = \array_values(\array_filter(
            PhpToken::tokenize($source),
            static fn(PhpToken $token): bool => !$token->is([\T_COMMENT, \T_DOC_COMMENT, \T_WHITESPACE]),
        ));
        yield from $this->classes($file, $tokens);
        yield from $this->members($file, $tokens);
    }

    /**
     * @param list<PhpToken> $tokens
     * @return iterable<Finding>
     */
    private function classes(string $file, array $tokens): iterable
    {
        $hasNamespace = \array_any($tokens, static fn(PhpToken $token): bool => $token->is(\T_NAMESPACE));
        $isImport = false;
        $seen = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(\T_USE)) {
                $isImport = true;
            } elseif ($token->is([';', '{', '('])) {
                $isImport = false;
            }
            if (!$token->is([\T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) || ($tokens[$i - 1] ?? null)?->is(\T_NAMESPACE) === true) {
                continue;
            }
            // Other names are counted from the namespace of the file, so they are not full.
            if ($token->is(\T_NAME_QUALIFIED) && $hasNamespace && !$isImport) {
                continue;
            }
            $name = \ltrim($token->text, '\\');
            if (isset($seen[$name]) || !isset(self::DIRECTORIES[\strstr($name, '\\', true) ?: ''])) {
                continue;
            }
            $seen[$name] = true;
            $place = "{$file}:{$token->line}";
            $found = $this->find($name);
            if ($found === null) {
                $new = RenamedNames::newClass($name);
                yield Finding::error("{$name} does not exist.", $new !== null ? "Write {$new} instead." : 'Correct or remove this name.', $place);
            } elseif ($found !== $name) {
                yield Finding::error("{$name} is written with other letter case than its file, so Linux does not find it.", "Write {$found} instead.", $place);
            }
        }
    }

    /**
     * @param list<PhpToken> $tokens
     * @return iterable<Finding>
     */
    private function members(string $file, array $tokens): iterable
    {
        foreach ($tokens as $i => $token) {
            $place = "{$file}:{$token->line}";
            if ($token->is(\T_INLINE_HTML)) {
                yield from $this->membersInTemplate($file, $token);
                continue;
            }
            if (!$token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            $isCall = ($tokens[$i + 1] ?? null)?->is('(') === true;
            $function = \strtolower(\ltrim($token->text, '\\'));
            if ($isCall && isset(RenamedNames::FUNCTIONS[$function]) && !self::isMemberOrDefinition($previous)) {
                yield Finding::error("The function {$function}() no longer exists.", 'Use ' . RenamedNames::FUNCTIONS[$function] . '.', $place);
            }
            // $app->dom, $this->app->dom, Atom::$app->dom
            $owner = $tokens[$i - 2] ?? null;
            if ($previous?->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR]) === true && \in_array($owner?->text, ['$app', 'app'], true)) {
                yield from self::member($token->text, $isCall, $place);
            }
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function membersInTemplate(string $file, PhpToken $token): iterable
    {
        if (!\str_ends_with($file, '.runner.php')) {
            return;
        }
        \preg_match_all('/\bapp\??->(\w+)(\s*\()?/', $token->text, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $line = $token->line + \substr_count($token->text, "\n", 0, $match[0][1]);
            yield from self::member($match[1][0], isset($match[2]), "{$file}:{$line}");
        }
    }

    /**
     * @return iterable<Finding>
     */
    private static function member(string $name, bool $isCall, string $place): iterable
    {
        $written = $name . ($isCall ? '()' : '');
        if (isset(RenamedNames::APPLICATION[$written])) {
            yield Finding::error("The application no longer has {$written}.", 'Use ' . RenamedNames::APPLICATION[$written] . '.', $place);
        }
    }

    private static function isMemberOrDefinition(?PhpToken $previous): bool
    {
        return $previous?->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION, \T_NEW]) === true;
    }

    /**
     * Name of the class or namespace as its file is called, or null when there is none.
     */
    private function find(string $name): ?string
    {
        $parts = \explode('\\', $name);
        $prefix = \array_shift($parts);
        $directory = self::DIRECTORIES[$prefix];
        $found = [$prefix];
        foreach ($parts as $i => $part) {
            $entries = $this->entries($directory);
            $isLast = $i === \count($parts) - 1;
            $entry = ($isLast ? self::pick($entries, "{$part}.php") : null) ?? self::pick($entries, $part);
            if ($entry === null) {
                return \class_exists($name, false) || \function_exists($name) || \defined($name) ? $name : null;
            }
            $directory .= "/{$entry}";
            $found[] = \basename($entry, '.php');
        }

        return \implode('\\', $found);
    }

    /**
     * @param list<string> $entries
     */
    private static function pick(array $entries, string $wanted): ?string
    {
        return \in_array($wanted, $entries, true)
            ? $wanted
            : \array_find($entries, static fn(string $entry): bool => \strcasecmp($entry, $wanted) === 0);
    }

    /**
     * @return list<string>
     */
    private function entries(string $directory): array
    {
        $path = "{$this->root}/{$directory}";

        return $this->entries[$directory] ??= \is_dir($path) ? \array_values(\array_diff(\scandir($path) ?: [], ['.', '..'])) : [];
    }
}
