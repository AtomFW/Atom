<?php

declare(strict_types=1);

namespace Atom\Quick;

/**
 * Reads JavaScript only as far as needed to tell whether a place lies inside a quoted text.
 *
 * There `{{js:key}}` would close the text with its own quotes and the rest of the value would run as code.
 */
final class QuickScript
{
    /** Words after which `/` starts a regular expression and is not a division. */
    private const array WORDS_BEFORE_REGEX = ['return', 'typeof', 'case', 'in', 'of', 'delete', 'void', 'throw', 'new', 'else', 'do'];

    /** @var list<string> Open parts, the innermost last: a quote, `//`, `/*`, `{` or `${` */
    private array $open = [];
    private string $previous = '';
    private string $lastCharacter = '';

    public function isInText(): bool
    {
        return \in_array(\array_last($this->open), ['"', "'", '`'], true) || \in_array($this->lastCharacter, ['"', "'", '`'], true);
    }

    /**
     * Notes a value printed at this place, whose text is not known yet.
     */
    public function insertValue(): void
    {
        $this->previous = 'value';
        $this->lastCharacter = '';
    }

    public function read(string $code): void
    {
        $length = \strlen($code);
        for ($at = 0; $at < $length;) {
            $at += \strlen(match (\array_last($this->open)) {
                '"' => $this->readText($code, $at, '/\G(?:[^\\\\"\r\n]|\\\\.)*+/s'),
                "'" => $this->readText($code, $at, "/\\G(?:[^\\\\'\\r\\n]|\\\\.)*+/s"),
                '`' => $this->readText($code, $at, '/\G(?:[^\\\\`$]|\\\\.|\$(?!\{))*+/s'),
                '//' => $this->readComment($code, $at, "\n"),
                '/*' => $this->readComment($code, $at, '*/'),
                default => $this->readCode($code, $at),
            });
        }
        if ($length > 0) {
            $this->lastCharacter = $code[$length - 1];
        }
    }

    private function readText(string $code, int $at, string $pattern): string
    {
        $text = \preg_match($pattern, $code, $found, 0, $at) === 1 ? $found[0] : '';
        $end = $code[$at + \strlen($text)] ?? '';
        if ($end === '$') {
            $this->open[] = '${';
            $this->previous = '';

            return $text . '${';
        }
        // A line break ends the text as well, because the code is wrong anyway. A lone `\` can only be the last character.
        if ($end !== '' && $end !== '\\') {
            \array_pop($this->open);
            $this->previous = 'value';
        }

        return $text . $end;
    }

    private function readComment(string $code, int $at, string $ending): string
    {
        $end = \strpos($code, $ending, $at);
        if ($end === false) {
            return \substr($code, $at);
        }
        \array_pop($this->open);

        return \substr($code, $at, $end - $at) . $ending;
    }

    private function readCode(string $code, int $at): string
    {
        $part = \preg_match('~\G(?:\s++|//|/\*|[\w$\x80-\xff]++)~', $code, $found, 0, $at) === 1 ? $found[0] : $code[$at];
        if (\trim($part) === '') {
            return $part;
        }
        if (\in_array($part, ['"', "'", '`', '//', '/*', '{'], true)) {
            $this->open[] = $part;
        } elseif ($part === '}') {
            \array_pop($this->open);
        } elseif ($part === '/' && $this->isRegexAllowed()) {
            $regex = '~\G/(?:[^\\\\/\[\r\n]|\\\\.|\[(?:[^\]\\\\\r\n]|\\\\.)*+\])++/\w*~';
            $part = \preg_match($regex, $code, $found, 0, $at) === 1 ? $found[0] : $part;
        }

        if ($part !== '//' && $part !== '/*') {
            $this->previous = $part;
        }

        return $part;
    }

    private function isRegexAllowed(): bool
    {
        return \in_array($this->previous, self::WORDS_BEFORE_REGEX, true)
            || \preg_match('~(?:[\w$\x80-\xff)\]}]|./\w*)$~D', $this->previous) !== 1;
    }
}
