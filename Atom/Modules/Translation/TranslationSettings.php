<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\Config\Settings;
use InvalidArgumentException;

/**
 * Settings from `config/translation.php` and the languages from `config/app.php`.
 */
final readonly class TranslationSettings
{
    private const array SOURCES = ['path', 'query', 'cookie', 'user', 'header'];

    /** @var list<string> Languages a visitor may get, the main one first */
    public array $locales;

    public string $locale;

    public string $fallback;

    /** @var list<string> */
    public array $detect;

    /** @var list<string> */
    public array $scriptGroups;

    /**
     * @param list<string> $locales
     * @param list<string> $detect
     * @param string $missing auto, throw or fallback
     * @param list<string> $scriptGroups
     * @param list<string> $scan Directories of the project in which `translation:usage` looks for keys
     */
    public function __construct(
        string $locale = 'pl',
        string $fallback = 'en',
        array $locales = [],
        array $detect = ['query', 'cookie', 'user', 'header'],
        public string $directory = 'resources/lang',
        public string $queryName = 'lang',
        public string $cookieName = 'atom_lang',
        public int $cookieDays = 365,
        public string $missing = 'auto',
        public bool $isDebug = false,
        public bool $usesDatabase = false,
        public int $cacheSeconds = 60,
        array $scriptGroups = [],
        public string $scriptPath = '/_atom/lang',
        public string $timeZone = '',
        public string $pathBase = '',
        public array $scan = ['app', 'public', 'resources'],
    ) {
        $this->locale = Locale::normalize($locale);
        $this->fallback = Locale::normalize($fallback);
        $others = $locales === [] ? [$this->fallback] : \array_map(Locale::normalize(...), $locales);
        $this->locales = \array_values(\array_unique([$this->locale, ...$others]));

        $unknown = \array_diff($detect, self::SOURCES);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown sources of the language: ' . \implode(', ', $unknown) . '. Use ' . \implode(', ', self::SOURCES) . '.');
        }
        if (!\in_array($missing, ['auto', 'throw', 'fallback'], true)) {
            throw new InvalidArgumentException('"missing" in config/translation.php must be auto, throw or fallback.');
        }
        $this->detect = $detect;
        $this->scriptGroups = $scriptGroups;
    }

    /**
     * Tells whether the language is a part of the address.
     */
    public function usesPath(): bool
    {
        return \in_array('path', $this->detect, true) && \count($this->locales) > 1;
    }

    /**
     * @param array<array-key, mixed> $config Content of `config/translation.php`
     * @param array<array-key, mixed> $app Content of `config/app.php`
     * @param string $root Directory of the project
     */
    public static function fromConfig(array $config, array $app, string $root): self
    {
        $settings = Settings::of($config);
        $application = Settings::of($app);
        $directory = $settings->string('directory', 'resources/lang');
        $isAbsolute = \preg_match('~^(?:[/\\\\]|[A-Za-z]:)~', $directory) === 1;

        return new self(
            $application->string('locale', 'pl'),
            $application->string('fallbackLocale', $application->string('locale', 'en')),
            self::names($config['locales'] ?? ''),
            self::names($config['detect'] ?? 'query,cookie,user,header'),
            \rtrim($isAbsolute ? $directory : \rtrim($root, '/\\') . '/' . $directory, '/\\'),
            $settings->string('queryName', 'lang'),
            $settings->string('cookieName', 'atom_lang'),
            \max(0, $settings->int('cookieDays', 365)),
            $settings->string('missing', 'auto'),
            \filter_var($app['debug'] ?? false, \FILTER_VALIDATE_BOOL),
            \filter_var($config['database'] ?? false, \FILTER_VALIDATE_BOOL),
            \max(0, $settings->int('cacheSeconds', 60)),
            self::names($config['scriptGroups'] ?? ''),
            '/' . \trim($settings->string('scriptPath', '/_atom/lang'), '/'),
            $settings->string('timeZone'),
            \rtrim('/' . \trim($settings->string('pathBase'), '/'), '/'),
            self::names($config['scan'] ?? 'app,public,resources'),
        );
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $names): array
    {
        $names = \is_array($names) ? Settings::texts($names) : \explode(',', Settings::text($names));

        return \array_values(\array_unique(\array_diff(\array_map(\trim(...), $names), [''])));
    }
}
