<?php

declare(strict_types=1);

namespace Atom\Runner;

use Atom\Head\PageHead;
use Atom\Support\ShortText;
use InvalidArgumentException;
use PhpToken;

/**
 * Text of a template read without running it: its layout, sections, parts, values and `@head([...])`.
 */
final readonly class RunnerSource
{
    /** The text with comments, PHP code and `@verbatim` replaced with spaces, so positions stay the same. */
    private string $visible;

    public function __construct(public string $text)
    {
        $this->visible = (string) \preg_replace_callback(
            '~\{\{--.*?--\}\}|@verbatim\b.*?@endverbatim|(?<!@)@php\b(?!\s*\().*?@endphp|<\?(?:php\b|=).*?(?:\?>|\z)~s',
            static fn(array $found): string => (string) \preg_replace('/[^\r\n]/', ' ', $found[0]),
            $text,
        );
    }

    // ---- What the template uses --------------------------------------------------------------------------------------

    /**
     * Name of the layout from `@extends`, or null when there is none or it is chosen by PHP code.
     */
    public function layout(): ?string
    {
        return $this->names('extends')[0]['name'] ?? null;
    }

    /**
     * Names written as the first argument of a directive, such as `@section('title')`.
     *
     * @return list<array{name: string, line: int}>
     */
    public function names(string $directive): array
    {
        \preg_match_all('/(?<![\w@])@' . $directive . '\s*\(\s*([\'"])([^\'"$]+)\1/', $this->visible, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);

        return \array_map(fn(array $found): array => ['name' => $found[2][0], 'line' => $this->lineOf($found[0][1])], $all);
    }

    /**
     * Views that must exist: the layout, included parts and components.
     *
     * @return list<array{kind: string, name: string, line: int}>
     */
    public function parts(): array
    {
        $parts = [];
        foreach (['extends', 'include', 'each', 'component'] as $directive) {
            foreach ($this->names($directive) as $one) {
                $parts[] = ['kind' => "@{$directive}", ...$one];
            }
        }
        $html = (string) \preg_replace_callback(
            '~<(script|style)\b.*?</\1>|<!--.*?-->~is',
            static fn(array $found): string => (string) \preg_replace('/[^\r\n]/', ' ', $found[0]),
            $this->visible,
        );
        \preg_match_all('~<x-(?!slot\b)([\w.\-]+)~', $html, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        foreach ($all as $found) {
            $parts[] = ['kind' => "<x-{$found[1][0]}>", 'name' => 'Components/' . \str_replace('.', '/', $found[1][0]), 'line' => $this->lineOf($found[0][1])];
        }
        \usort($parts, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);

        return $parts;
    }

    public function has(string $text): bool
    {
        return \str_contains($this->visible, $text);
    }

    /**
     * Values of a component named in `@props`.
     *
     * @return array<string, bool> Name of the variable => whether the component works without it
     */
    public function props(): array
    {
        $props = [];
        if (\preg_match('/(?<![\w@])@props\s*\(\s*\[/', $this->visible, $found, \PREG_OFFSET_CAPTURE) === 1) {
            $start = $found[0][1] + \strlen($found[0][0]);
            $end = RunnerReader::find($this->text, $start, ']') ?? $start;
            foreach (RunnerReader::arguments(\substr($this->text, $start, $end - $start)) as $prop) {
                if (\preg_match('/^([\'"])([\w\-]+)\1(\s*=>)?/', $prop, $name) === 1) {
                    $props[\lcfirst(\str_replace('-', '', \ucwords($name[2], '-')))] = isset($name[3]);
                }
            }
        }

        return $props;
    }

    /**
     * Tells whether the template prints the tags of `<head>`: `@head` without values.
     */
    public function printsHead(): bool
    {
        return \preg_match('/(?<![\w@])@head\b(?!\s*\(\s*[^\s)])/', $this->visible) === 1;
    }

    /**
     * Values the template takes from outside.
     *
     * @param string $code The prepared template from `RunnerCompiler::compile()`
     * @return array<string, bool> Name => whether the template works without it
     */
    public static function values(string $code): array
    {
        $tokens = \array_values(\array_filter(PhpToken::tokenize($code), static fn(PhpToken $one): bool => !$one->isIgnorable()));
        $own = ['$this' => true, '$loop' => true, '$attributes' => true, '$slot' => true];
        $used = [];
        $isParameter = false;
        foreach ($tokens as $at => $token) {
            $before = $tokens[$at - 1] ?? null;
            $after = $tokens[$at + 1] ?? null;
            if ($token->is([\T_FN, \T_FUNCTION])) {
                $isParameter = true;
            } elseif ($isParameter && $token->is([\T_DOUBLE_ARROW, '{'])) {
                $isParameter = false;
            }
            if ($token->is(\T_CONSTANT_ENCAPSED_STRING) && $before?->text === '(' && ($tokens[$at - 2] ?? null)?->text === 'fill') {
                $name = (string) \preg_replace('/^(\w+).*$/s', '$1', \trim($token->text, "'"));
                if (\preg_match('/^\'(?:atom\.|\w+:)/', $token->text) !== 1 && $name !== 'content') {
                    $used['$' . $name] = ($used['$' . $name] ?? false) || \str_contains($token->text, '??');
                }
            }
            if (!$token->is(\T_VARIABLE) || \str_starts_with($token->text, '$__')) {
                continue;
            }
            if ($isParameter || $after?->text === '=' || $before?->is(\T_AS) || self::isLoopVariable($tokens, $at)) {
                $own[$token->text] ??= !isset($used[$token->text]);
                continue;
            }
            if ($before?->text === '=' && \str_starts_with($tokens[$at - 2]->text ?? '', '$__')) {
                // @error and @flash keep the previous $message.
                continue;
            }
            $isOptional = $after?->is(\T_COALESCE) || ($before?->text === '(' && ($tokens[$at - 2] ?? null)?->is([\T_ISSET, \T_EMPTY]));
            $used[$token->text] = ($used[$token->text] ?? false) || $isOptional;
        }

        $values = [];
        foreach (\array_diff_key($used, \array_filter($own)) as $name => $isOptional) {
            $values[\substr($name, 1)] = $isOptional;
        }

        return $values;
    }

    /**
     * `$x` in `foreach (... as $key => $x)` and `foreach (... as ['id' => $x])`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isLoopVariable(array $tokens, int $at): bool
    {
        for ($depth = 0, $at--; $at >= 0; $at--) {
            $text = $tokens[$at]->text;
            if ($tokens[$at]->is(\T_AS)) {
                return true;
            }
            if ($text === ']') {
                $depth++;
            } elseif ($text === '[') {
                $depth--;
            } elseif (!$tokens[$at]->is([\T_VARIABLE, \T_DOUBLE_ARROW, \T_CONSTANT_ENCAPSED_STRING, \T_LNUMBER]) && $text !== ',') {
                return false;
            }
        }

        return false;
    }

    // ---- @head([...]) ------------------------------------------------------------------------------------------------

    /**
     * Values of `@head([...])` as PHP code.
     *
     * @return array<string, string>
     * @throws InvalidArgumentException When they are written in a way that cannot be changed safely
     */
    public function head(): array
    {
        $place = $this->headPlace();
        if ($place === null) {
            return [];
        }

        $byHand = new InvalidArgumentException("@head on line {$this->lineOf($place['start'])} is not a simple list of values, so change it by hand.");
        $code = \trim($place['arguments']);
        if (!\str_starts_with($code, '[') || RunnerReader::find($code, 1, ']') !== \strlen($code) - 1) {
            throw $byHand;
        }
        $entries = [];
        foreach (RunnerReader::arguments(\substr($code, 1, -1)) as $entry) {
            if (\preg_match('/^([\'"])(\w+)\1\s*=>\s*(.+)$/s', $entry, $found) !== 1) {
                throw $byHand;
            }
            $entries[$found[2]] = $found[3];
        }

        return $entries;
    }

    /**
     * Returns the template with other values of `@head([...])`. Without any value the directive disappears.
     *
     * @param array<string, string> $entries Names from `PageHead::KEYS` => PHP code
     */
    public function withHead(array $entries): string
    {
        PageHead::assertKeys($entries);
        $end = \str_contains($this->text, "\r\n") ? "\r\n" : "\n";
        $directive = '';
        if ($entries !== []) {
            $directive = "@head([{$end}";
            foreach ($entries as $key => $code) {
                $directive .= "    '{$key}' => {$code},{$end}";
            }
            $directive .= '])';
        }

        $place = $this->headPlace();
        if ($place !== null) {
            $rest = \substr($this->text, $place['end']);

            return \substr($this->text, 0, $place['start']) . $directive . ($directive === '' ? \preg_replace('/^[ \t]*\r?\n/', '', $rest) : $rest);
        }
        if ($directive === '') {
            return $this->text;
        }

        // Behind @extends, or behind a comment at the beginning.
        $at = 0;
        if (\preg_match('/(?<![\w@])@extends\s*\(/', $this->visible, $found, \PREG_OFFSET_CAPTURE) === 1) {
            $at = (RunnerReader::find($this->text, $found[0][1] + \strlen($found[0][0]), ')') ?? -1) + 1;
        } elseif (\preg_match('/^\s*\{\{--.*?--\}\}/s', $this->text, $found) === 1) {
            $at = \strlen($found[0]);
        }
        $rest = \substr($this->text, $at);
        $isLineEnd = \preg_match('/^[ \t]*(?:\r?\n|$)/', $rest) === 1;

        return \substr($this->text, 0, $at) . ($at > 0 ? $end : '') . $directive . ($at > 0 && $isLineEnd ? '' : $end) . $rest;
    }

    /**
     * @return array{start: int, end: int, arguments: string}|null
     */
    private function headPlace(): ?array
    {
        \preg_match_all('/(?<![\w@])@head\(\s*(?!\))/', $this->visible, $all, \PREG_OFFSET_CAPTURE);
        if ($all[0] === []) {
            return null;
        }
        if (isset($all[0][1])) {
            throw new InvalidArgumentException('The template has more than one @head([...]), so change it by hand.');
        }

        $start = $all[0][0][1];
        $inside = $start + \strlen('@head(');
        $end = RunnerReader::find($this->text, $inside, ')')
            ?? throw new InvalidArgumentException("@head on line {$this->lineOf($start)} has no closing bracket.");

        return ['start' => $start, 'end' => $end + 1, 'arguments' => \substr($this->text, $inside, $end - $inside)];
    }

    // ---- Texts written in a terminal ---------------------------------------------------------------------------------

    /**
     * PHP code of a value: `t:cart.title` is a translated text, `$product->name` stays, and anything else is a text.
     */
    public static function code(string $value): string
    {
        return match (true) {
            \preg_match('/^t:([\w.\-]+)$/', $value, $found) === 1 => "t('{$found[1]}')",
            \preg_match('/^\$[A-Za-z_]\w*(?:\??->\w+|\[(?:\w+|\'[\w.\-]+\')\])*$/', $value) === 1 => $value,
            default => "'" . \addcslashes($value, "'\\") . "'",
        };
    }

    /**
     * The same value for a place in HTML.
     */
    public static function html(string $value): string
    {
        $code = self::code($value);

        return match (true) {
            \str_starts_with($code, 't(') => '{{' . $value . '}}',
            \str_starts_with($code, "'") && \preg_match('/[@{}]|<\?/', $value) !== 1 => \htmlspecialchars($value, \ENT_NOQUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
            default => "{{ {$code} }}",
        };
    }

    /**
     * Finds the title and the description in the content: the first `<h1>` and the first `<p>` with a text.
     *
     * @return array{title?: string, description?: string} PHP code
     */
    public function guessHead(): array
    {
        $guessed = [];
        foreach (['title' => 'h1', 'description' => 'p'] as $key => $tag) {
            \preg_match_all("~<{$tag}\\b[^>]*>(.*?)</{$tag}>~is", $this->visible, $all, \PREG_OFFSET_CAPTURE);
            foreach ($all[1] as [$inside, $at]) {
                $code = $this->isInLoop($at) ? null : self::codeOfHtml($inside);
                // A paragraph with a variable is rarely a description of the page.
                if ($code !== null && ($key === 'title' || $code[0] !== '$')) {
                    $guessed[$key] = $code;
                    break;
                }
            }
        }

        return $guessed;
    }

    private function isInLoop(int $at): bool
    {
        $before = \substr($this->visible, 0, $at);

        return \preg_match_all('/(?<![\w@])@(?:foreach|forelse|for|while)\s*\(/', $before) > \preg_match_all('/@end(?:foreach|forelse|for|while)\b/', $before);
    }

    private static function codeOfHtml(string $html): ?string
    {
        $text = \trim((string) \preg_replace('/\s+/u', ' ', \strip_tags($html)));
        if (\preg_match('/^(?:\{\{\s*t:([\w.\-]+)\s*\}\}|@t\(\s*[\'"]([\w.\-]+)[\'"]\s*\))$/', $text, $found) === 1) {
            return "t('" . ($found[2] ?? $found[1]) . "')";
        }
        if (\preg_match('/^\{\{\s*(\$[^{}]+?)\s*\}\}$/', $text, $found) === 1 && self::code($found[1]) === $found[1]) {
            return $found[1];
        }
        if ($text === '' || \preg_match('/\{\{|\{!!|@\w+/', $text) === 1) {
            return null;
        }

        return self::code(ShortText::of(\html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), 160, '…'));
    }

    private function lineOf(int $position): int
    {
        return 1 + \substr_count($this->text, "\n", 0, $position);
    }
}
