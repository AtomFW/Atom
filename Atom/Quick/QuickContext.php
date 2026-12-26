<?php

declare(strict_types=1);

namespace Atom\Quick;

/**
 * Follows the HTML of a view and tells whether a placeholder stands in a place where its value is safe.
 *
 * Escaping for HTML protects text and attributes in quotes. It does not protect code, addresses such as
 * `javascript:...` and places inside a tag without quotes.
 */
final class QuickContext
{
    /** @var list<string> Attributes with an address that the browser opens */
    private const array URL_ATTRIBUTES = [
        'href', 'src', 'action', 'formaction', 'data', 'poster', 'background', 'manifest', 'ping', 'cite', 'xlink:href',
    ];

    /** @var list<string> Elements whose content has no tags */
    private const array RAW_ELEMENTS = ['script', 'style', 'title', 'textarea'];

    private QuickContextState $state = QuickContextState::Text;
    private string $element = '';
    private string $attribute = '';
    private string $quote = '';
    /** Text of the attribute written by the author, without inserted values. */
    private string $value = '';
    private QuickScript $script;

    public function __construct()
    {
        $this->script = new QuickScript();
    }

    /**
     * A copy is made for every branch of a condition, which must not change the others.
     */
    public function __clone(): void
    {
        $this->script = clone $this->script;
    }

    /**
     * Tells what the browser does with the value of an attribute: `code`, `url` (opens the address) or `text`.
     */
    public static function kindOf(string $attribute): string
    {
        $attribute = \strtolower($attribute);

        return match (true) {
            \preg_match('/^on[a-z]+$/', $attribute) === 1, $attribute === 'style', $attribute === 'srcdoc' => 'code',
            \in_array($attribute, self::URL_ATTRIBUTES, true) => 'url',
            default => 'text',
        };
    }

    public function read(string $html): void
    {
        $length = \strlen($html);
        for ($at = 0; $at < $length;) {
            $at = match ($this->state) {
                QuickContextState::Text => $this->readText($html, $at),
                QuickContextState::Raw => $this->readRaw($html, $at),
                QuickContextState::Comment => $this->readComment($html, $at),
                QuickContextState::Tag => $this->readTag($html, $at),
                QuickContextState::AttributeName => $this->readAttributeName($html, $at),
                QuickContextState::BeforeValue => $this->readBeforeValue($html, $at),
                QuickContextState::Value => $this->readValue($html, $at),
            };
        }
    }

    /**
     * Notes a value printed at this place, whose text is not known yet.
     */
    public function insertValue(): void
    {
        if ($this->state === QuickContextState::BeforeValue) {
            $this->startValue('');
        }
        $this->script->insertValue();
    }

    /**
     * Tells whether the place is an attribute, where also a value for JavaScript must be escaped for HTML.
     */
    public function isInAttribute(): bool
    {
        return $this->state === QuickContextState::Value;
    }

    /**
     * Tells whether the place is between the tags, where elements can be put.
     */
    public function isInText(): bool
    {
        return $this->state === QuickContextState::Text;
    }

    /**
     * Tells whether the place is inside a tag, where attributes can be put.
     */
    public function isInTag(): bool
    {
        return $this->state === QuickContextState::Tag;
    }

    /**
     * Returns the reason why the value would not be safe here, or null.
     *
     * @param string $prefix `js`, `url` or an empty text
     */
    public function problem(string $prefix, string $key): ?string
    {
        return match ($this->state) {
            QuickContextState::Text, QuickContextState::Comment => $this->problemInText($prefix),
            QuickContextState::Raw => match ($this->element) {
                'script' => $this->problemInScript($prefix, $key, 'inside <script>'),
                'style' => 'a value inside <style> is not safe. Put it in a class or a data attribute, or write '
                    . "{!! {$key} !!} when nobody but you can change it.",
                default => $this->problemInText($prefix),
            },
            QuickContextState::Value => $this->quote === '' ? self::problemInTag($key) : $this->problemInAttribute($prefix, $key),
            default => self::problemInTag($key),
        };
    }

    private function problemInText(string $prefix): ?string
    {
        return $prefix === 'js' ? 'js: works only inside <script> and in attributes. Here write the key without js:.' : null;
    }

    private static function problemInTag(string $key): string
    {
        return "a value inside a tag must be in quotes, for example title=\"{{{$key}}}\". Write {!! {$key} !!} when nobody but you can change it.";
    }

    private function problemInScript(string $prefix, string $key, string $place): ?string
    {
        if ($prefix !== 'js') {
            return "{$place} write {{js:{$key}}}. For a JavaScript template write @{{{$key}}}.";
        }

        return $this->script->isInText()
            ? "{{js:{$key}}} adds quotes itself, so it cannot stand inside quotes. Write for example: \"Hello \" + {{js:{$key}}}."
            : null;
    }

    private function problemInAttribute(string $prefix, string $key): ?string
    {
        if ($this->isEventAttribute()) {
            return $this->problemInScript($prefix, $key, "in {$this->attribute}");
        }
        if ($this->attribute === 'style' || $this->attribute === 'srcdoc') {
            return "a value in {$this->attribute} is not safe. Write {!! {$key} !!} when nobody but you can change it.";
        }
        if (!\in_array($this->attribute, self::URL_ATTRIBUTES, true)) {
            return null;
        }

        $address = \strtolower((string) \preg_replace('/[\x00-\x20]+/', '', \html_entity_decode($this->value, \ENT_QUOTES | \ENT_HTML5)));
        if (\preg_match('/^(?:javascript|vbscript|data):/', $address) === 1) {
            return "a value in an address with code is not safe. Use onclick with {{js:{$key}}}.";
        }

        // The address of the application comes from its settings, not from visitors.
        $isTrusted = \str_starts_with($key, 'config:') || $key === 'atom.url';

        return $prefix === 'js' || ($prefix === '' && $address === '' && !$isTrusted)
            ? "in {$this->attribute} write {{url:{$key}}}, which lets only safe addresses through."
            : null;
    }

    private function isEventAttribute(): bool
    {
        return \preg_match('/^on[a-z]+$/', $this->attribute) === 1;
    }

    private function readText(string $html, int $at): int
    {
        $start = \strpos($html, '<', $at);
        if ($start === false) {
            return \strlen($html);
        }
        if (\substr_compare($html, '<!--', $start, 4) === 0) {
            $this->state = QuickContextState::Comment;
            return $start + 4;
        }
        // `<` just before an inserted value starts a tag as well.
        if (\preg_match('~\G<(?:[/!?]?[a-z][^\s/>]*|/?$)~iD', $html, $found, 0, $start) !== 1) {
            return $start + 1;
        }

        $this->state = QuickContextState::Tag;
        $this->element = \strtolower(\substr($found[0], 1));

        return $start + \strlen($found[0]);
    }

    private function readRaw(string $html, int $at): int
    {
        $end = \stripos($html, "</{$this->element}", $at);
        $text = \substr($html, $at, ($end === false ? \strlen($html) : $end) - $at);
        if ($this->element === 'script') {
            $this->script->read($text);
        }
        if ($end === false) {
            return \strlen($html);
        }

        $this->state = QuickContextState::Tag;
        $end += \strlen($this->element) + 2;
        $this->element = "/{$this->element}";

        return $end;
    }

    private function readComment(string $html, int $at): int
    {
        $end = \strpos($html, '-->', $at);
        if ($end === false) {
            return \strlen($html);
        }
        $this->state = QuickContextState::Text;

        return $end + 3;
    }

    private function readTag(string $html, int $at): int
    {
        $at += \strspn($html, " \t\r\n\f/", $at);
        if ($at >= \strlen($html)) {
            return $at;
        }
        if ($html[$at] === '>') {
            return $this->endTag($at);
        }

        $length = 1 + \strcspn($html, " \t\r\n\f/>=", $at + 1);
        $this->attribute = \strtolower(\substr($html, $at, $length));
        $this->state = QuickContextState::AttributeName;

        return $at + $length;
    }

    private function readAttributeName(string $html, int $at): int
    {
        $at += \strspn($html, " \t\r\n\f", $at);
        if ($at >= \strlen($html)) {
            return $at;
        }
        $hasValue = $html[$at] === '=';
        $this->state = $hasValue ? QuickContextState::BeforeValue : QuickContextState::Tag;

        return $hasValue ? $at + 1 : $at;
    }

    private function readBeforeValue(string $html, int $at): int
    {
        $at += \strspn($html, " \t\r\n\f", $at);
        if ($at >= \strlen($html)) {
            return $at;
        }
        if ($html[$at] === '>') {
            return $this->endTag($at);
        }

        $isQuoted = $html[$at] === '"' || $html[$at] === "'";
        $this->startValue($isQuoted ? $html[$at] : '');

        return $isQuoted ? $at + 1 : $at;
    }

    private function readValue(string $html, int $at): int
    {
        $length = \strcspn($html, $this->quote !== '' ? $this->quote : " \t\r\n\f>", $at);
        $text = \substr($html, $at, $length);
        $this->value .= $text;
        if ($this->isEventAttribute()) {
            $this->script->read(\html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5));
        }
        $at += $length;
        if ($at >= \strlen($html)) {
            return $at;
        }
        $this->state = QuickContextState::Tag;

        return $this->quote !== '' ? $at + 1 : $at;
    }

    private function startValue(string $quote): void
    {
        $this->state = QuickContextState::Value;
        $this->quote = $quote;
        $this->value = '';
        $this->script = new QuickScript();
    }

    private function endTag(int $at): int
    {
        $isRaw = \in_array($this->element, self::RAW_ELEMENTS, true);
        $this->state = $isRaw ? QuickContextState::Raw : QuickContextState::Text;
        $this->script = new QuickScript();

        return $at + 1;
    }
}
