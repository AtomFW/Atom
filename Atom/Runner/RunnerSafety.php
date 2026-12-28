<?php

declare(strict_types=1);

namespace Atom\Runner;

use PhpToken;

/**
 * Checks a template written by somebody who must not run PHP code on the server, such as an agent of the MCP server.
 *
 * A template is compiled to PHP, so the compiled code is read and everything outside a short list is refused: other functions,
 * calling methods, creating objects, superglobals, `@php` and values from the configuration. HTML and scripts are not judged.
 */
final class RunnerSafety
{
    /** @var list<string> Functions that only change the values given to them; none takes the name of another function */
    private const array FUNCTIONS = [
        'abs', 'array_chunk', 'array_column', 'array_combine', 'array_diff', 'array_fill_keys', 'array_first', 'array_flip', 'array_intersect',
        'array_is_list', 'array_key_exists', 'array_key_first', 'array_key_last', 'array_keys', 'array_last', 'array_merge', 'array_product',
        'array_reverse', 'array_search', 'array_slice', 'array_sum', 'array_unique', 'array_values', 'can', 'ceil', 'clamp', 'count', 'date',
        'explode', 'floor', 'fmod', 'htmlspecialchars', 'http_build_query', 'implode', 'in_array', 'intdiv', 'is_array', 'is_bool', 'is_float',
        'is_int', 'is_null', 'is_numeric', 'is_string', 'json_encode', 'lcfirst', 'ltrim', 'max', 'mb_lcfirst', 'mb_str_pad', 'mb_strimwidth',
        'mb_strlen', 'mb_strpos', 'mb_strtolower', 'mb_strtoupper', 'mb_substr', 'mb_trim', 'mb_ucfirst', 'min', 'nl2br', 'number_format',
        'range', 'rawurlencode', 'round', 'rtrim', 'sprintf', 'str_contains', 'str_ends_with', 'str_pad', 'str_replace', 'str_starts_with',
        'str_word_count', 'strip_tags', 'strlen', 'strpos', 'strrev', 'strtolower', 'strtoupper', 'substr', 'substr_count', 't', 'time', 'trim',
        'ucfirst', 'ucwords', 'urlencode', 'wordwrap',
    ];

    /** @var list<string> Methods of `$attributes`, `$slot` and `$exception`; `get` and `all` are left out, because models have them too */
    private const array METHODS = ['has', 'only', 'except', 'merge', 'isempty', 'getcode'];

    /** @var list<string> Used by `@csrf` and by the example of an error page */
    private const array STATIC_METHODS = ['atom\form\form::csrffield', 'atom\language\frameworktext::ofexception'];

    /** @var list<string> Words that are not names of constants of the application */
    private const array WORDS = ['true', 'false', 'null', 'php_eol', 'int', 'float', 'string', 'bool', 'mixed'];

    private const array TOKENS = [
        \T_OPEN_TAG, \T_OPEN_TAG_WITH_ECHO, \T_CLOSE_TAG, \T_INLINE_HTML, \T_WHITESPACE,
        \T_IF, \T_ELSEIF, \T_ELSE, \T_ENDIF, \T_FOREACH, \T_ENDFOREACH, \T_AS, \T_FOR, \T_ENDFOR, \T_WHILE, \T_ENDWHILE,
        \T_SWITCH, \T_ENDSWITCH, \T_CASE, \T_DEFAULT, \T_BREAK, \T_CONTINUE, \T_MATCH, \T_ECHO, \T_UNSET, \T_ISSET, \T_EMPTY,
        \T_FN, \T_DOUBLE_ARROW, \T_ARRAY, \T_LIST, \T_ELLIPSIS,
        \T_VARIABLE, \T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_LNUMBER, \T_DNUMBER, \T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE,
        \T_CURLY_OPEN, \T_NUM_STRING, \T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON,
        \T_COALESCE, \T_COALESCE_EQUAL, \T_BOOLEAN_AND, \T_BOOLEAN_OR, \T_LOGICAL_AND, \T_LOGICAL_OR, \T_LOGICAL_XOR,
        \T_IS_EQUAL, \T_IS_NOT_EQUAL, \T_IS_IDENTICAL, \T_IS_NOT_IDENTICAL, \T_IS_SMALLER_OR_EQUAL, \T_IS_GREATER_OR_EQUAL, \T_SPACESHIP,
        \T_PLUS_EQUAL, \T_MINUS_EQUAL, \T_MUL_EQUAL, \T_DIV_EQUAL, \T_CONCAT_EQUAL, \T_MOD_EQUAL, \T_INC, \T_DEC, \T_POW,
        \T_INT_CAST, \T_DOUBLE_CAST, \T_STRING_CAST, \T_BOOL_CAST, \T_ARRAY_CAST,
    ];

    private const array CHARACTERS = ['(', ')', '[', ']', '{', '}', ',', ';', ':', '?', '=', '+', '-', '*', '/', '%', '.', '!', '<', '>', '"', '$'];

    private const array ASSIGNMENTS = [
        '=', \T_COALESCE_EQUAL, \T_PLUS_EQUAL, \T_MINUS_EQUAL, \T_MUL_EQUAL, \T_DIV_EQUAL, \T_CONCAT_EQUAL, \T_MOD_EQUAL,
    ];

    /** @var list<PhpToken> Tokens of the compiled template without spaces and HTML */
    private array $tokens = [];

    private function __construct(private readonly string $file)
    {
    }

    /**
     * @param string $file Shown in messages
     * @throws RunnerException When the template has a mistake or something outside the list
     */
    public static function check(string $source, string $file): void
    {
        $safety = new self($file);
        $text = $safety->withoutComments($source);
        $safety->checkText($text);
        // Quick may be off in the application, and then other parts of the text are read as PHP.
        foreach ([true, false] as $isQuickOn) {
            $safety->checkCode(RunnerCompiler::compile($text, $file, self::runner($text), $isQuickOn));
        }
    }

    /**
     * Read in the same way as by the compiler: `<{{----}}?php` would otherwise look harmless here.
     */
    private function withoutComments(string $source): string
    {
        $text = (string) \preg_replace_callback(
            '/\{\{--.*?--\}\}/s',
            static fn(array $found): string => \str_repeat("\n", \substr_count($found[0], "\n")),
            $source,
        );

        return \str_contains($text, '{{--') ? throw $this->refuse('a comment that cannot be read') : $text;
    }

    /**
     * Things that cannot be told from the code written by the compiler later on.
     */
    private function checkText(string $text): void
    {
        $forbidden = [
            '/<\?/' => 'the tag <?',
            '/@(?:end)?php\b/i' => '@php',
            '/@use\s*\(/i' => '@use',
            '/@dump\b/i' => '@dump',
            '/\$__/' => 'names beginning with $__',
            '/get_defined_vars/i' => 'get_defined_vars()',
            '/\{(?:\{|!!)\s*(?:(?:js|url):\s*)?config:/i' => 'values from the configuration',
        ];
        foreach ($forbidden as $pattern => $what) {
            if (\preg_match($pattern, $text, $found, \PREG_OFFSET_CAPTURE) === 1) {
                throw $this->refuse($what, 1 + \substr_count($text, "\n", 0, $found[0][1]));
            }
        }
    }

    /**
     * Directives of the application are unknown here, but PHP code in their brackets must be checked too.
     */
    private static function runner(string $text): Runner
    {
        $runner = new Runner();
        \preg_match_all('/@([A-Za-z]\w*)\(/', $text, $found);
        foreach (\array_unique($found[1]) as $name) {
            if (!RunnerCompiler::isBuiltIn($name)) {
                $runner->directive($name, static fn(): string => '');
            }
        }

        return $runner;
    }

    private function checkCode(string $code): void
    {
        $this->tokens = [];
        foreach (PhpToken::tokenize($code) as $token) {
            if (!$token->is(self::TOKENS) && !\in_array($token->text, self::CHARACTERS, true)) {
                throw $this->refuse("\"{$token->text}\"", $token->line);
            }
            if (!$token->is([\T_WHITESPACE, \T_INLINE_HTML])) {
                $this->tokens[] = $token;
            }
        }

        foreach ($this->tokens as $at => $token) {
            $what = match (true) {
                $token->is(\T_VARIABLE) => $this->variable($token->text),
                $token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) => $this->name($at),
                $token->is(\T_CONSTANT_ENCAPSED_STRING) => \preg_match('/^.\s*config:/i', $token->text) === 1 ? 'values from the configuration' : null,
                $token->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR]) => $this->is($at + 1, \T_STRING) ? null : 'a property or method chosen by a variable',
                $token->is(\T_DOUBLE_COLON) => $this->isKnownStaticMethod($at) ? null : '"::"',
                $token->text === '(' => $this->isCallOfValue($at) ? 'calling a value as a function' : null,
                $token->text === '$' => $this->is($at + 1, \T_VARIABLE) && $this->tokens[$at + 1]->text === '$__name' ? null : 'a variable with a changing name',
                $token->is(self::ASSIGNMENTS) => $this->isChangingOther($at - 1) ? 'changing anything but a simple variable' : null,
                $token->is([\T_INC, \T_DEC]) => $this->is($at + 1, \T_VARIABLE) ? $this->increment($at) : ($this->isChangingOther($at - 1) ? 'changing anything but a simple variable' : null),
                $token->is(\T_AS) => $this->isLoopIntoProperty($at) ? 'a loop that changes a property' : null,
                default => null,
            };
            if ($what !== null) {
                throw $this->refuse($what, $token->line);
            }
        }
    }

    private function variable(string $name): ?string
    {
        return $name === '$this' || $name === '$GLOBALS' || (\str_starts_with($name, '$_') && !\str_starts_with($name, '$__')) ? $name : null;
    }

    private function name(int $at): ?string
    {
        $text = $this->tokens[$at]->text;
        $name = \strtolower(\ltrim($text, '\\'));
        $isCall = $this->isText($at + 1, '(');

        if ($this->is($at - 1, \T_DOUBLE_COLON)) {
            return null;
        }
        if ($this->is($at - 1, \T_OBJECT_OPERATOR) || $this->is($at - 1, \T_NULLSAFE_OBJECT_OPERATOR)) {
            return !$isCall || $this->isOfCompiler($at) || \in_array($name, self::METHODS, true) ? null : "the method {$text}()";
        }
        if ($isCall) {
            return \in_array($name, [...self::FUNCTIONS, 'get_defined_vars'], true) ? null : "the function {$text}()";
        }

        $isNamedArgument = $this->isText($at + 1, ':') && ($this->isText($at - 1, '(') || $this->isText($at - 1, ','));

        return $isNamedArgument || $this->isKnownStaticMethod($at + 1) || \in_array($name, self::WORDS, true) ? null : "the constant {$text}";
    }

    /**
     * `$__runner->write(` and `$__runner->format()->money(`. The text of the template has no `$__`, so only the compiler wrote it.
     */
    private function isOfCompiler(int $at): bool
    {
        if ($this->is($at - 2, \T_VARIABLE)) {
            return \str_starts_with($this->tokens[$at - 2]->text, '$__');
        }

        return $this->isText($at - 2, ')') && $this->isText($at - 3, '(') && $this->isText($at - 4, 'format')
            && $this->is($at - 5, \T_OBJECT_OPERATOR) && $this->isText($at - 6, '$__runner');
    }

    private function isKnownStaticMethod(int $at): bool
    {
        if (!$this->is($at, \T_DOUBLE_COLON) || !isset($this->tokens[$at - 1], $this->tokens[$at + 1]) || !$this->isText($at + 2, '(')) {
            return false;
        }
        $method = \ltrim($this->tokens[$at - 1]->text, '\\') . '::' . $this->tokens[$at + 1]->text;

        return \in_array(\strtolower($method), self::STATIC_METHODS, true);
    }

    /**
     * `$name(...)`, `'system'(...)`, `[$object, 'delete'](...)`, `(...)(...)`.
     */
    private function isCallOfValue(int $at): bool
    {
        $before = $this->tokens[$at - 1] ?? null;

        return $before !== null && ($before->is([\T_VARIABLE, \T_CONSTANT_ENCAPSED_STRING]) || \in_array($before->text, [')', ']', '}', '"'], true));
    }

    /**
     * Tells whether the place before an assignment is something else than a variable of the template, such as `$user->role`.
     */
    private function isChangingOther(int $at): bool
    {
        return !$this->is($at, \T_VARIABLE);
    }

    private function increment(int $at): ?string
    {
        $isLonger = $this->isText($at + 2, '[') || $this->is($at + 2, \T_OBJECT_OPERATOR) || $this->is($at + 2, \T_NULLSAFE_OBJECT_OPERATOR);

        return $isLonger ? 'changing anything but a simple variable' : null;
    }

    private function isLoopIntoProperty(int $at): bool
    {
        for ($at++; isset($this->tokens[$at]) && $this->tokens[$at]->text !== ')'; $at++) {
            if (
                !$this->tokens[$at]->is([\T_VARIABLE, \T_DOUBLE_ARROW, \T_CONSTANT_ENCAPSED_STRING, \T_LNUMBER, '[', ']', ','])
                || ($this->tokens[$at]->text === '[' && $this->is($at - 1, \T_VARIABLE))
            ) {
                return true;
            }
        }

        return false;
    }

    private function is(int $at, int $kind): bool
    {
        return isset($this->tokens[$at]) && $this->tokens[$at]->is($kind);
    }

    private function isText(int $at, string $text): bool
    {
        return isset($this->tokens[$at]) && $this->tokens[$at]->text === $text;
    }

    private function refuse(string $what, int $line = 1): RunnerException
    {
        return new RunnerException("This template may only show values, so it cannot use {$what}. Prepare the value in a controller.", $this->file, $line);
    }
}
