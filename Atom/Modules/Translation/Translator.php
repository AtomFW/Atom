<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\AllowedValue\AllowedValue;
use Atom\Atom;
use Atom\Exception\HttpResponseException;
use Atom\HttpFoundation\Request;
use Atom\Language\LocaleFormat;
use Atom\Language\TranslatorInterface;
use Atom\User\UserModel;
use Closure;
use InvalidArgumentException;
use LogicException;
use Override;
use Stringable;
use WeakMap;
use WeakReference;

/**
 * Texts of the application in the language of the visitor (`Atom::$app->translator`, in short `t()`).
 *
 *     t('cart.title')                      // resources/lang/pl/cart.php, 'title'
 *     t('cart.hello', ['name' => 'Ala'])   // 'Cześć, {name}!'
 *     t('cart.items', ['count' => 3])      // form for the number: one, few, many, other or =0
 *
 * Texts and values are not escaped for HTML. Use `{{t:cart.title}}` in views, or escape the result.
 */
final class Translator implements TranslatorInterface
{
    private const int MAX_NOTED = 500;

    /** Language used without a running application, as in the terminal. */
    private ?string $ownLocale = null;

    /** @var WeakReference<Atom>|null */
    private readonly ?WeakReference $app;

    /** @var WeakMap<Request, array<string, array<string, string|array<string, string>>>> Changed texts read for a request */
    private WeakMap $changed;

    private readonly LocalePath $paths;

    private ?ContentTranslations $contents = null;

    /** @var array<string, LocaleFormat> By language */
    private array $formats = [];

    /** @var WeakMap<Request, array<string, array<int|string, array{text: string, hash: string}>>> Labels of allowed values read for a request */
    private WeakMap $labels;

    /** @var array<string, true> Problems already written in the log by this process */
    private array $noted = [];

    public function __construct(
        public readonly TranslationSettings $settings,
        public readonly TranslationCatalog $catalog,
        private readonly ?TranslationStore $store = null,
        ?Atom $app = null,
    ) {
        $this->app = $app === null ? null : WeakReference::create($app);
        $this->changed = self::emptyMap();
        /** @var WeakMap<Request, array<string, array<int|string, array{text: string, hash: string}>>> $labels */
        $labels = new WeakMap();
        $this->labels = $labels;
        $this->paths = new LocalePath($settings->locales, $settings->pathBase);
    }

    /**
     * Gives a text in the current language, or in the given one.
     *
     * @param array<string, mixed> $values Values for the names in braces; `count` also chooses the form of the text
     * @throws TranslationException Depending on `missing` in `config/translation.php`
     */
    #[Override]
    public function text(string $key, array $values = [], ?string $locale = null): string
    {
        $locale = $locale === null ? $this->locale() : $this->assertAvailable($locale);
        $chain = $this->chain($locale);
        foreach ($chain as $index => $source) {
            $text = $this->find($source, $key);
            if ($text === null) {
                continue;
            }
            if ($index > 0 && Locale::base($source) !== Locale::base($locale)) {
                $this->report("The text \"{$key}\" is missing in the language \"{$locale}\", so \"{$source}\" was used.", isFatal: false);
            }

            return $this->fill($key, $text, $values, $source);
        }

        $this->report("The text \"{$key}\" does not exist in any of the languages: " . \implode(', ', $chain) . '. Keys look like group.name, where the group is a file.', isFatal: true);

        return $key;
    }

    /**
     * A text with the names in braces left as they are, or null when it does not exist or has forms for numbers.
     */
    #[Override]
    public function template(string $key, ?string $locale = null): ?string
    {
        $locale = $locale === null ? $this->locale() : $this->assertAvailable($locale);
        $text = null;
        foreach ($this->chain($locale) as $source) {
            $text ??= $this->find($source, $key);
        }

        return \is_string($text) ? $text : null;
    }

    /**
     * Numbers, money and dates written as in the current language, or in the given one.
     */
    #[Override]
    public function format(?string $locale = null): LocaleFormat
    {
        $locale = $locale === null ? $this->locale() : $this->assertAvailable($locale);

        return $this->formats[$locale] ??= new LocaleFormat($locale, $this, $this->settings->timeZone);
    }

    /**
     * Content of the database in many languages, such as names of products.
     */
    public function contents(): ContentTranslations
    {
        return $this->contents ??= new ContentTranslations(
            $this->app?->get()->db ?? throw new LogicException('Translated content needs a database.'),
            $this,
        );
    }

    /**
     * Translation of the label of an allowed value that has no text in the files.
     *
     * @internal
     */
    #[Override]
    public function labelFromDatabase(AllowedValue $value, ?string $locale): ?string
    {
        $locale ??= $this->locale();
        $request = $this->app?->get()?->request;
        if (!$this->settings->usesDatabase || $request === null || $locale === $this->settings->locale) {
            return null;
        }
        $known = $this->labels[$request] ?? [];
        if (!isset($known[$locale])) {
            $known[$locale] = $this->contents()->column('allowed_values', 'value_label', $locale);
            $this->labels[$request] = $known;
        }
        $found = $known[$locale][(string) $value->id] ?? null;

        // The label may have changed, or its number may have been given to another value.
        return $found !== null && $found['hash'] === ContentTranslations::hashOf($value->label) ? $found['text'] : null;
    }

    /**
     * Address of a page in the current language, or in the given one: `/en/cart` when `detect` in
     * `config/translation.php` has `path`, otherwise `/cart?lang=en`.
     *
     * @param string $path Address within the application, without a language
     */
    public function url(string $path, ?string $locale = null): string
    {
        $locale = $locale === null ? $this->locale() : $this->assertAvailable($locale);
        [$path, $fragment] = [...\explode('#', $path, 2), ''];
        [$address, $query] = [...\explode('?', $path, 2), ''];
        $fragment = $fragment === '' ? '' : "#{$fragment}";
        if ($this->settings->usesPath()) {
            return $this->paths->write($address, $locale) . ($query === '' ? '' : "?{$query}") . $fragment;
        }
        $parameter = $this->settings->queryName . '=' . \rawurlencode($locale);

        return '/' . \ltrim($address, '/\\') . '?' . ($query === '' ? '' : "{$query}&") . $parameter . $fragment;
    }

    /**
     * Full addresses of the current page in all languages, for example to choose another one.
     *
     * @return array<string, string> Language => address
     */
    public function alternates(): array
    {
        $request = $this->app?->get()->request ?? throw new LogicException('Addresses of a page need a running application.');
        $site = \substr($request->getFullUrl(), 0, (int) \strpos($request->getFullUrl(), '/', 8));
        \parse_str($request->getQueryString(), $query);
        unset($query[$this->settings->queryName]);
        $path = $request->getUrl() . ($query === [] ? '' : '?' . \http_build_query($query, encoding_type: \PHP_QUERY_RFC3986));

        $addresses = [];
        foreach ($this->settings->locales as $locale) {
            $addresses[$locale] = $site . $this->url($path, $locale);
        }

        return $addresses;
    }

    /**
     * Tags `<link rel="alternate" hreflang=...>`, with which a search engine finds the page in other languages.
     */
    public function alternateTags(): string
    {
        $addresses = $this->alternates();
        $tags = '';
        foreach ([...$addresses, 'x-default' => $addresses[$this->settings->locale]] as $locale => $address) {
            $tags .= "<link rel=\"alternate\" hreflang=\"{$locale}\" href=\"" . \htmlspecialchars($address, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '">';
        }

        return $tags;
    }

    /**
     * `alternateTags()` when the page has other addresses in other languages, otherwise nothing. `Atom::$app->headTag` has them already; use this
     * method in a layout that does not print it.
     */
    #[Override]
    public function headTags(): string
    {
        if (!$this->settings->usesPath() || ($this->app?->get()?->response?->getStatusCode() ?? 200) >= 400) {
            return '';
        }
        $addresses = $this->alternates();

        // An address outside `pathBase` is the same in every language.
        return \count(\array_unique($addresses)) === \count($addresses) ? $this->alternateTags() : '';
    }

    /**
     * Takes the language out of the address, so routes are written without it: `/en/cart` runs the route `/cart`.
     *
     * @throws HttpResponseException When the address has the main language, which is written without a prefix
     */
    public function openPath(Atom $app): void
    {
        $request = $app->currentRequest();
        $found = $this->paths->read($request->getUrl());
        if ($found !== null) {
            if ($found['locale'] === $this->settings->locale && ($request->isGet() || $request->isHead())) {
                $query = $request->getQueryString();
                throw HttpResponseException::redirect($found['path'] . ($query === '' ? '' : "?{$query}"), 301);
            }
            $app->locale = null;
            $request->replacePath($found['path']);
        }
        if ($request->isGet() && !$app->currentResponse()->isAtpiManaged()) {
            $app->headTag .= $this->headTags();
        }
    }

    /**
     * Tells whether the text exists in the language or in the one used instead of it.
     */
    #[Override]
    public function has(string $key, ?string $locale = null): bool
    {
        $locale = $locale === null ? $this->locale() : $this->assertAvailable($locale);

        return \array_any($this->chain($locale), fn(string $source): bool => $this->find($source, $key) !== null);
    }

    /**
     * Language of the current visitor, recognized on first use.
     */
    #[Override]
    public function locale(): string
    {
        $app = $this->app?->get();
        if ($app === null) {
            return $this->ownLocale ?? $this->settings->locale;
        }

        return $app->locale ??= $this->detect($app);
    }

    /**
     * Changes the language until the end of the request.
     */
    public function setLocale(string $locale): void
    {
        $locale = $this->assertAvailable($locale);
        $app = $this->app?->get();
        if ($app === null) {
            $this->ownLocale = $locale;

            return;
        }

        $app->locale = $locale;
        $app->response?->setHeader('Content-Language', $locale);
    }

    /**
     * Changes the language and remembers the choice of the visitor in a cookie.
     */
    public function remember(string $locale): void
    {
        $this->setLocale($locale);
        $app = $this->app?->get();
        $app?->response?->setCookie(
            $this->settings->cookieName,
            $this->locale(),
            \time() + $this->settings->cookieDays * 86_400,
            secure: $app->request?->isSecure() ?? true,
        );
    }

    /**
     * Runs something in another language, for example preparing an e-mail for another person.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function using(string $locale, Closure $work): mixed
    {
        $locale = $this->assertAvailable($locale);
        $before = $this->locale();
        $this->switchTo($locale);
        try {
            return $work();
        } finally {
            $this->switchTo($before);
        }
    }

    /**
     * @return list<string> Languages a visitor may choose, the main one first
     */
    public function locales(): array
    {
        return $this->settings->locales;
    }

    /**
     * Texts of whole groups for `new AtomTranslate(...)` in JavaScript: `<script>const texts = {{js:texts}};</script>`.
     *
     * Everything in the groups becomes public. Texts missing in the language come from the one used instead of it.
     *
     * @param list<string> $groups
     * @return array{locale: string, texts: array<string, string|array<string, string>>}
     */
    public function forScript(array $groups, ?string $locale = null): array
    {
        $locale = $locale === null ? $this->locale() : $this->assertAvailable($locale);
        if ($groups === []) {
            throw new InvalidArgumentException('Give at least one group of texts for JavaScript.');
        }

        $texts = [];
        foreach ($groups as $group) {
            $found = [];
            foreach (\array_reverse($this->chain($locale)) as $source) {
                $changed = \array_intersect_key($this->changed($source), $this->catalog->group($source, $group));
                $found = [...$found, ...$this->catalog->group($source, $group), ...$changed];
            }
            if ($found === []) {
                throw new TranslationException("There is no group of texts \"{$group}\".");
            }
            $texts = [...$texts, ...$found];
        }

        return ['locale' => $locale, 'timeZone' => LocaleFormat::zoneToShow($this->settings->timeZone), 'texts' => $texts];
    }

    /**
     * Changes a text in the database. The text must exist in the files, and it may use only the same names in braces.
     *
     * The caller decides who may do it, for example with `can('translations.edit')`.
     *
     * @param string|array<string, string> $text Forms for numbers when the text in the files has them
     */
    public function change(string $locale, string $key, string|array $text, ?UserModel $by = null): void
    {
        $store = $this->store();
        $locale = $this->assertAvailable($locale);
        $this->assertFits($locale, $key, $text);

        $userId = $by === null ? null : $by->{$by::primaryKey()} ?? null;
        $store->save($locale, $key, $text, \is_numeric($userId) ? (int) $userId : null);
        $this->changed = self::emptyMap();
    }

    /**
     * Checks a new text against the one in the files: its kind and its names in braces.
     *
     * @param string|array<string, string> $text
     * @throws TranslationException
     */
    public function assertFits(string $locale, string $key, string|array $text): void
    {
        $original = \array_find(
            \array_map(fn(string $source): string|array|null => $this->catalog->find($source, $key), [...$this->chain($locale), ...$this->settings->locales]),
            static fn(string|array|null $found): bool => $found !== null,
        ) ?? throw new TranslationException("The files have no text \"{$key}\". Only texts from files can be changed.");

        if (\is_array($original) !== \is_array($text)) {
            throw new TranslationException("The text \"{$key}\" " . (\is_array($original) ? 'needs forms for numbers.' : 'is one text, without forms for numbers.'));
        }
        if (\is_array($text)) {
            TranslationCatalog::assertForms($text, "\"{$key}\"");
        }
        $allowed = [...TranslationText::placeholders($original), ...(\is_array($original) ? [TranslationText::COUNT] : [])];
        $unknown = \array_diff(TranslationText::placeholders($text), $allowed);
        if ($unknown !== []) {
            throw new TranslationException("The text \"{$key}\" gets no value for {" . \implode('}, {', $unknown) . '}.');
        }
        if (!\array_all((array) $text, static fn(string $form): bool => \mb_check_encoding($form, 'UTF-8') && \strlen($form) <= 20_000)) {
            throw new TranslationException('A text must be in UTF-8 and have up to 20000 bytes.');
        }
    }

    /**
     * Goes back to the text from the files.
     *
     * @return bool False when the text was not changed
     */
    public function reset(string $locale, string $key): bool
    {
        $isDeleted = $this->store()->delete($this->assertAvailable($locale), $key);
        $this->changed = self::emptyMap();

        return $isDeleted;
    }

    /**
     * Languages in which a text is looked for.
     *
     * @return non-empty-list<string>
     */
    public function chain(string $locale): array
    {
        $fallback = $this->settings->fallback;

        return \array_values(\array_unique([$locale, Locale::base($locale), $fallback, Locale::base($fallback), $this->settings->locale]));
    }

    private function switchTo(string $locale): void
    {
        $app = $this->app?->get();
        if ($app === null) {
            $this->ownLocale = $locale;
        } else {
            $app->locale = $locale;
        }
    }

    private function detect(Atom $app): string
    {
        $locales = $this->settings->locales;
        $found = null;
        $varies = [];
        foreach (\count($locales) > 1 ? $this->settings->detect : [] as $source) {
            if ($source === 'cookie' || $source === 'user') {
                $varies['Cookie'] = true;
            } elseif ($source === 'header') {
                $varies['Accept-Language'] = true;
            }
            $found = match ($source) {
                // A page without a prefix is in the main language. Other answers, such as ATPI, have no prefix at all.
                'path' => $this->paths->read($app->request?->getSentPath() ?? '')['locale']
                    ?? ($app->response?->isAtpiManaged() === true ? null : $this->settings->locale),
                'query' => self::exact($app->request?->query($this->settings->queryName), $locales),
                'cookie' => self::exact($app->request?->getCookie($this->settings->cookieName), $locales),
                'user' => self::exact($app->user === null ? null : \get_object_vars($app->user)['language'] ?? null, $locales),
                default => Locale::fromHeader((string) $app->request?->getHeader('Accept-Language'), $locales),
            };
            if ($found !== null) {
                break;
            }
        }

        $found ??= $this->settings->locale;
        $response = $app->response;
        if ($response !== null) {
            $response->setHeader('Content-Language', $found);
            $known = \array_filter(\array_map(\trim(...), \explode(',', $response->getHeader('Vary') ?? '')), static fn(string $name): bool => $name !== '');
            $all = \array_values(\array_unique([...$known, ...\array_keys($varies)]));
            if ($varies !== [] && !\in_array('*', $known, true)) {
                // Otherwise a shared cache could give a page in the language of another visitor.
                $response->setHeader('Vary', \implode(', ', $all));
            }
        }

        return $found;
    }

    /**
     * @param list<string> $available
     */
    private static function exact(mixed $wanted, array $available): ?string
    {
        return \is_string($wanted) && $wanted !== '' ? Locale::match($wanted, $available) : null;
    }

    private function assertAvailable(string $locale): string
    {
        $name = Locale::tryNormalize($locale);

        return $name !== null && \in_array($name, [...$this->settings->locales, $this->settings->fallback], true)
            ? $name
            : throw new InvalidArgumentException("The language \"{$locale}\" is not on the list \"locales\" in config/translation.php.");
    }

    /**
     * @return string|array<string, string>|null
     */
    private function find(string $locale, string $key): string|array|null
    {
        $text = $this->catalog->find($locale, $key);
        $changed = $this->store === null ? null : $this->changed($locale)[$key] ?? null;

        // After the files change, an old text from the database may no longer fit.
        return $changed !== null && ($text === null || \is_array($text) === \is_array($changed)) ? $changed : $text;
    }

    /**
     * @return array<string, string|array<string, string>>
     */
    private function changed(string $locale): array
    {
        if ($this->store === null) {
            return [];
        }
        $request = $this->app?->get()?->request;
        if ($request === null) {
            return $this->store->texts($locale);
        }

        $known = $this->changed[$request] ?? [];
        if (!isset($known[$locale])) {
            $known[$locale] = $this->store->texts($locale);
            $this->changed[$request] = $known;
        }

        return $known[$locale];
    }

    /**
     * @param string|array<string, string> $text
     * @param array<string, mixed> $values
     */
    private function fill(string $key, string|array $text, array $values, string $locale): string
    {
        $ready = [];
        foreach (\array_filter($values, static fn(mixed $value): bool => $value !== null) as $name => $value) {
            $ready[$name] = match (true) {
                \is_scalar($value) && !\is_bool($value), $value instanceof Stringable => (string) $value,
                default => throw new TranslationException("The value \"{$name}\" for the text \"{$key}\" is " . \get_debug_type($value) . ', not a text or a number.'),
            };
        }

        if (\is_array($text)) {
            $count = $values[TranslationText::COUNT] ?? null;
            if (!\is_int($count) && !\is_float($count)) {
                $this->report("The text \"{$key}\" has forms for numbers, so it needs a number \"count\".", isFatal: true);
                $text = $text['other'];
            } else {
                $text = TranslationText::choose($text, $locale, $count);
            }
        }

        $missing = \array_diff(TranslationText::placeholders($text), \array_keys($ready));
        if ($missing !== []) {
            $this->report("The text \"{$key}\" got no value for {" . \implode('}, {', $missing) . '}.', isFatal: true);
        }

        return $ready === [] ? $text : TranslationText::fill($text, $ready);
    }

    /**
     * @param bool $isFatal True when there is nothing right to show instead
     */
    private function report(string $problem, bool $isFatal): void
    {
        if ($this->settings->missing === 'throw' || ($isFatal && $this->settings->missing === 'auto' && $this->settings->isDebug)) {
            throw new TranslationException($problem);
        }
        if (isset($this->noted[$problem]) || \count($this->noted) >= self::MAX_NOTED) {
            return;
        }
        $this->noted[$problem] = true;

        $app = $this->app?->get();
        if ($app !== null && isset($app->log)) {
            $app->log->warning($problem);
        }
    }

    private function store(): TranslationStore
    {
        return $this->store ?? throw new LogicException('Changing texts needs TRANSLATION_DATABASE=true and a database.');
    }

    /**
     * @return WeakMap<Request, array<string, array<string, string|array<string, string>>>>
     */
    private static function emptyMap(): WeakMap
    {
        /** @var WeakMap<Request, array<string, array<string, string|array<string, string>>>> $map */
        $map = new WeakMap();

        return $map;
    }
}
