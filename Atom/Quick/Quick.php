<?php

declare(strict_types=1);

namespace Atom\Quick;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\DotConfig;
use Atom\Config\Settings;
use Atom\Language\TranslatorInterface;
use Atom\Support\DataRegistry;
use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use RuntimeException;
use SensitiveParameter;
use Stringable;
use Time\Duration;
use UnitEnum;

/**
 * Quick: replaces `{{products.0.available}}` in views and other texts with values given by the application.
 *
 * - `{{key}}` is escaped for HTML, `{!! key !!}` is inserted as it is, `@{{key}}` is left for JavaScript as `{{key}}`.
 * - `{{key ?? "text"}}` gives a text for a value that may be missing. Without it a missing value throws `QuickException`.
 * - `{{url:key}}` lets only safe addresses through, `{{js:key}}` gives a value for JavaScript. A plain `{{key}}` at the
 *   start of `href`, in `<script>`, in `onclick` and in other places where escaping does not help throws an exception.
 * - `{{{key}}}` is not touched. A key may have any characters except . ( ) | ? { } and quotes.
 * - Values are looked for in the given values, then in the registries. See `QuickPath` for the keys.
 * - `{{t:cart.title}}` gives a text in the language of the visitor (module Translation).
 * - `{{atom.*}}` and `{{config:*}}` show data of Atom allowed in `config/quick.php`.
 *
 * Inserted values are never searched for further placeholders.
 */
final readonly class Quick
{
    /**
     * Matches one placeholder of any kind. Groups: 1 = `@`, 2 or 3 = text between the braces.
     *
     * It reads bytes, not characters, so data with a wrong encoding on the same page does no harm. An `@` that is part
     * of an address (`shop@{{domain}}`) does not turn the placeholder off.
     */
    public const string PLACEHOLDER = '/(?:(?<![A-Za-z0-9._\-\x80-\xff])(@))?'
        . '(?:(?<!\{)\{\{([^{}\r\n]+)\}\}(?!\})|\{!!([^{}\r\n]+)!!\})/';

    /** Follows the marker when a value for JavaScript stands in an attribute and must be escaped for HTML as well. */
    public const string ATTRIBUTE_FLAG = '&';

    /** The same without `@`, used when the marker has already been added. */
    private const string MARKED = '(&)?(?:\{\{([^{}\r\n]+)\}\}|\{!!([^{}\r\n]+)!!\})/';

    /** @var list<string> Kinds of addresses accepted by `{{url:key}}`, apart from paths on this site */
    private const array URL_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** A name may have any characters except those that have a meaning in a key. */
    private const string PART = '(?:[^.()|?"\']+|\([^.()|?"\']+(?:\|[^.()|?"\']+)*\))';
    private const string KEY = '/^' . self::PART . '(?:\.' . self::PART . ')*$/';

    public function __construct(
        private QuickAtomData $atomData = new QuickAtomData(),
        public bool $isOn = true,
        public bool $escapesHtml = true,
        private string $trueText = 'true',
        private string $falseText = 'false',
    ) {
    }

    /**
     * Creates Quick with the settings from `config/quick.php`; a missing file or setting means the default value.
     */
    public static function fromConfig(): self
    {
        $config = Config::isLoaded('quick') ? Config::get('quick') : [];

        return new self(
            new QuickAtomData(
                self::names($config['atom'] ?? QuickAtomData::DEFAULT_ATOM),
                self::names($config['config'] ?? QuickAtomData::DEFAULT_CONFIG),
            ),
            (bool) ($config['on'] ?? true),
            (bool) ($config['escapeHtml'] ?? true),
            Settings::of($config)->string('trueText', 'true'),
            Settings::of($config)->string('falseText', 'false'),
        );
    }

    /**
     * Gives a value under any key to all views and texts of the current request.
     *
     * @param string|array<int|string, mixed> $key A key, or many keys with their values
     * @param mixed $value Any value or a function that returns it, run only when a text uses the key
     */
    public function set(string|array $key, mixed $value = null): self
    {
        $registry = self::applicationData() ?? throw new RuntimeException('Quick keeps values in the running application, which has not started yet.');
        foreach (\is_array($key) ? $key : [$key => $value] as $name => $item) {
            $registry->set((string) $name, $item);
        }

        return $this;
    }

    /**
     * Fills in every placeholder of a text, for example of an e-mail.
     *
     * Pass only a text written by the author of the application, never one that contains data typed by visitors.
     *
     * @param array<string, mixed> $values
     * @param bool|null $escapeHtml False for plain text; null takes the setting
     * @throws QuickException When a value is missing
     */
    public function render(string $text, array $values = [], ?bool $escapeHtml = null): string
    {
        return $this->fill($text, $values, [self::applicationData()], $escapeHtml ?? $this->escapesHtml);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<DataRegistry|null> $registries Asked in this order when `$values` do not have the key
     * @param string $marker When given, only placeholders directly preceded by it are replaced, and it is removed from the result
     * @throws QuickException When a value is missing
     */
    public function fill(string $text, array $values, array $registries, bool $escapeHtml, #[SensitiveParameter] string $marker = ''): string
    {
        if (!\str_contains($text, '{{') && !\str_contains($text, '{!!')) {
            return $text;
        }
        if ($marker === '') {
            $marker = QuickCompiler::marker();
            $text = QuickCompiler::mark($text, $escapeHtml ? new QuickContext() : null, $marker);
        }

        $registries = \array_values(\array_filter($registries));
        $sources = self::sources($values, $registries);
        $path = new QuickPath($registries[0] ?? null);

        $filled = \preg_replace_callback(
            '/' . \preg_quote($marker, '/') . self::MARKED,
            function (array $found) use ($sources, $path, $escapeHtml, $marker): string {
                $flag = $found[1] ?? '';
                $isInAttribute = $flag !== '';
                $placeholder = \substr($found[0], \strlen($marker . $flag));
                $isRaw = isset($found[3]);
                [$prefix, $inside] = self::splitPrefix($found[3] ?? $found[2] ?? '');
                if ($isRaw && $prefix !== '') {
                    throw QuickException::because($placeholder, "{$prefix}: works only in {{ }}.");
                }

                $value = $this->value($inside, $placeholder, $prefix, $sources, $path);

                return $this->write($value, $placeholder, $prefix, $isInAttribute, $isRaw || !$escapeHtml);
            },
            $text,
        );
        if ($filled === null) {
            throw new RuntimeException('Quick cannot read the text: ' . \preg_last_error_msg() . '.');
        }

        return \str_replace($marker, '', $filled);
    }

    /**
     * Writes a value the way a placeholder does.
     *
     * @param string $placeholder Shown in the message when the value cannot be written
     * @param string $prefix `js`, `url` or an empty text
     * @param bool $isInAttribute Whether a value for JavaScript stands in an attribute and must be escaped for HTML as well
     * @throws QuickException When the value has no text form or is not a safe address
     */
    public function write(mixed $value, string $placeholder, string $prefix = '', bool $isInAttribute = false, bool $isRaw = false): string
    {
        $text = $this->convert($value, $placeholder, $prefix);
        $isEscaped = $prefix === 'js' ? $isInAttribute : !$isRaw;

        return $isEscaped ? \htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') : $text;
    }

    /**
     * Tells whether the text between the braces is a key, perhaps with `?? "text"`.
     */
    public static function isKey(string $inside): bool
    {
        return \preg_match(self::KEY, \trim(\explode('??', $inside, 2)[0])) === 1;
    }

    /**
     * Separates `js:` or `url:` from the key.
     *
     * @return array{string, string} Prefix without the colon, or an empty text, and the rest
     */
    public static function splitPrefix(string $inside): array
    {
        return \preg_match('/^\s*(js|url):(.*)$/s', $inside, $found) === 1
            ? [$found[1], \trim($found[2])]
            : ['', \trim($inside)];
    }

    /**
     * Tells whether a key leads to a value.
     *
     * @param array<string, mixed> $values
     * @param list<DataRegistry|null> $registries
     */
    public function has(string $key, array $values, array $registries): bool
    {
        $registries = \array_values(\array_filter($registries));

        return $this->find($key, self::sources($values, $registries), new QuickPath($registries[0] ?? null))->isFound;
    }

    /**
     * Finds the value of one placeholder.
     *
     * @param string $inside Text between the braces without the prefix: a key and perhaps `?? "text"`
     * @param non-empty-list<array<int|string, mixed>> $sources
     * @throws QuickException When the value is missing or not allowed
     */
    public function value(string $inside, string $placeholder, string $prefix, array $sources, QuickPath $path): mixed
    {
        $parts = \explode('??', $inside, 2);
        $key = \trim($parts[0]);
        $default = isset($parts[1]) ? \trim($parts[1]) : null;
        $forJavaScript = "For JavaScript write @{$placeholder}.";
        if (\preg_match(self::KEY, $key) !== 1) {
            throw QuickException::because($placeholder, "\"{$key}\" is not a correct key. Write names separated by dots, for example products.0.name. {$forJavaScript}");
        }
        if ($default !== null && \preg_match('/^(?:"[^"]*"|\'[^\']*\')$/', $default) !== 1) {
            throw QuickException::because($placeholder, 'the text after ?? must be in quotes, for example {{name ?? "none"}}.');
        }

        $match = $this->find($key, $sources, $path);
        if ($match->isFound) {
            return $match->value;
        }
        if ($match->isForbidden) {
            throw QuickException::because($placeholder, $match->problem);
        }
        if ($default === null && \str_starts_with($key, 't:') && self::translator() !== null) {
            // The module decides what happens with a missing text, the same as for t().
            return self::translator()->text(\substr($key, 2));
        }
        if ($default !== null) {
            return \substr($default, 1, -1);
        }

        $optional = ($prefix === '' ? '' : "{$prefix}:") . $key;
        throw QuickException::because($placeholder, "{$match->problem} When the value is optional, write {{{$optional} ?? \"text\"}}. {$forJavaScript}");
    }

    private function convert(mixed $value, string $placeholder, string $prefix): string
    {
        return match ($prefix) {
            'js' => $this->toScript($value, $placeholder),
            'url' => $this->toUrl($value, $placeholder),
            default => $this->toText($value, $placeholder),
        };
    }

    /**
     * Writes a value as JavaScript that can end neither `<script>` nor a text around it.
     */
    private function toScript(mixed $value, string $placeholder): string
    {
        $isPlain = $value === null || \is_scalar($value) || \is_array($value) || $value instanceof JsonSerializable;
        $json = \json_encode(
            $isPlain || $value instanceof BackedEnum ? $value : $this->toText($value, $placeholder),
            \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return $json !== false
            ? $json
            : throw QuickException::because($placeholder, 'the value cannot be written for JavaScript: ' . \json_last_error_msg() . '.');
    }

    /**
     * Accepts a path on this site or an address of a known kind.
     */
    private function toUrl(mixed $value, string $placeholder): string
    {
        $url = \trim($this->toText($value, $placeholder));
        $problem = match (true) {
            // The browser skips such characters, so `java\nscript:` would still be code.
            \preg_match('/[\x00-\x1f\x7f]/', $url) === 1 => 'has a line break or another hidden character',
            \preg_match('~^[/\\\\]{2}~', $url) === 1 => 'leads to another site without https://',
            \preg_match('/^([^\/?#:]*):/', $url, $found) === 1 && !\in_array(\strtolower($found[1]), self::URL_SCHEMES, true)
                => "starts with \"{$found[1]}:\"",
            default => null,
        };

        return $problem === null ? $url : throw QuickException::because(
            $placeholder,
            "the address {$problem}. Allowed are paths on this site and addresses with " . \implode(', ', self::URL_SCHEMES) . '.',
        );
    }

    /**
     * @param array<string, mixed> $values
     * @param list<DataRegistry> $registries
     * @return non-empty-list<array<int|string, mixed>>
     */
    private static function sources(array $values, array $registries): array
    {
        return [$values, ...\array_map(static fn(DataRegistry $registry): array => $registry->toArray(), $registries)];
    }

    /**
     * @param non-empty-list<array<int|string, mixed>> $sources
     */
    private function find(string $key, array $sources, QuickPath $path): QuickMatch
    {
        if (\str_starts_with($key, 'config:')) {
            return $this->atomData->config(\substr($key, 7));
        }
        if (\str_starts_with($key, 't:')) {
            $translator = self::translator();
            $name = \substr($key, 2);

            return match (true) {
                $translator === null => QuickMatch::forbidden('texts in many languages need the module Translation (MODULE_TRANSLATION=true).'),
                $translator->has($name) => QuickMatch::found($translator->text($name)),
                default => QuickMatch::missing("there is no text \"{$name}\"."),
            };
        }

        $names = [];
        $best = null;
        foreach ($sources as $source) {
            $match = $path->find($source, $key);
            if ($match->isFound) {
                return $match;
            }
            if ($best === null || $match->depth > $best->depth) {
                $best = $match;
            }
            $names = [...$names, ...\array_keys($source)];
        }

        if (\str_starts_with($key, 'atom.')) {
            return $this->atomData->atom(\substr($key, 5));
        }
        if ($best->depth > 0) {
            return $best;
        }

        $known = \implode(', ', \array_slice(\array_unique($names), 0, 20));

        return QuickMatch::missing('no value was given under this key. ' . ($known === '' ? 'No values were given at all.' : "Given: {$known}."));
    }

    private function toText(mixed $value, string $placeholder): string
    {
        if (\is_array($value) || $value instanceof JsonSerializable) {
            $json = \json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);

            return $json !== false ? $json : throw QuickException::because($placeholder, 'the list cannot be written as JSON: ' . \json_last_error_msg() . '.');
        }

        return match (true) {
            $value === null => '',
            \is_bool($value) => $value ? $this->trueText : $this->falseText,
            \is_scalar($value), $value instanceof Stringable => (string) $value,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Duration => $value->seconds . 's',
            $value instanceof DateTimeInterface => $value->format(Settings::text(DotConfig::get('app.datetimeFormat', 'Y-m-d H:i'))),
            default => throw QuickException::because(
                $placeholder,
                'the value is ' . \get_debug_type($value) . ', which cannot be shown as text. Choose one of its properties.',
            ),
        };
    }

    private static function translator(): ?TranslatorInterface
    {
        return isset(Atom::$app) ? Atom::$app->translator : null;
    }

    private static function applicationData(): ?DataRegistry
    {
        return isset(Atom::$app) && isset(Atom::$app->data) ? Atom::$app->data : null;
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $names): array
    {
        $names = \is_array($names) ? Settings::texts($names) : \explode(',', Settings::text($names));

        return \array_values(\array_filter(\array_map(\trim(...), $names)));
    }
}
