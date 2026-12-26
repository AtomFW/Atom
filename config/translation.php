<?php

declare(strict_types=1);

/**
 * Texts in many languages (`Atom\Modules\Translation\Translator`, in code `t('cart.title')`)
 *
 * The main language is `app.locale` (`APP_LOCALE`); texts missing in another language are taken from
 * `app.fallbackLocale` (`APP_FALLBACK_LOCALE`). The module is switched with `MODULE_TRANSLATION`.
 */

return [
    /**
     * Languages a visitor may get, for example `pl,en,pt-BR`. An empty text means only the main one and the fallback one.
     *
     * @var string|list<string>
     */
    'locales' => env('TRANSLATION_LOCALES', ''),

    /**
     * Directory with texts: `resources/lang/pl/cart.php` gives the texts `cart.*` in Polish. Files `cart.json` and
     * `cart.tlang` (lines `key = text`) work too.
     *
     * @var string
     */
    'directory' => (string) env('TRANSLATION_DIRECTORY', 'resources/lang'),

    /**
     * Where the language of a visitor is taken from, in this order. The first one of the languages above wins.
     *
     * `path`: beginning of the address (`/en/cart` runs the route `/cart`; the main language has no prefix),
     * `query`: address (`?lang=en`), `cookie`: remembered with `Translator::remember()`, `user`: column `users.language`,
     * `header`: languages set in the browser. An empty text always gives the main language.
     *
     * With `path` a page without a prefix is always in the main language, and pages get tags `hreflang` for search engines.
     * Write it first: `path,cookie,user,header`. The other sources then count only for ATPI.
     *
     * @var string|list<string>
     */
    'detect' => env('TRANSLATION_DETECT', 'query,cookie,user,header'),

    /**
     * Directory of the application in the address, needed by `path`, for example `/shop`. Empty in the main directory.
     *
     * @var string
     */
    'pathBase' => (string) env('TRANSLATION_PATH_BASE', ''),

    /**
     * Time zone in which `Translator::format()` shows dates, for example `Europe/Warsaw`. Empty means `app.toTimezone`.
     *
     * @var string
     */
    'timeZone' => (string) env('TRANSLATION_TIME_ZONE', ''),

    /**
     * Name of the parameter in the address and of the cookie, and how long the cookie lasts.
     *
     * @var string
     */
    'queryName' => (string) env('TRANSLATION_QUERY_NAME', 'lang'),
    'cookieName' => (string) env('TRANSLATION_COOKIE_NAME', 'atom_lang'),

    /** @var int */
    'cookieDays' => (int) env('TRANSLATION_COOKIE_DAYS', 365),

    /**
     * What to do when a text or a value for its placeholder is missing.
     *
     * `fallback`: show the text in the fallback language, or at least its key, and write it in the log. `throw`: always
     * throw an exception. `auto`: like `fallback`, but with APP_DEBUG throw when no language has the text.
     *
     * @var 'auto'|'throw'|'fallback'
     */
    'missing' => (string) env('TRANSLATION_MISSING', 'auto'),

    /**
     * Let the application change texts in the database without touching files (table `translations`, created with
     * `php atom.php module:migrate Translation`). Changes are visible in other processes after `cacheSeconds`.
     *
     * @var bool
     */
    'database' => (bool) env('TRANSLATION_DATABASE', false),

    /** @var int */
    'cacheSeconds' => (int) env('TRANSLATION_CACHE_SECONDS', 60),

    /**
     * Groups of texts that anybody may read at `/_atom/lang/{language}`, for example `common,cart`. An empty text means
     * that this address does not exist. Texts can also be put in a page with `Translator::forScript()`.
     *
     * @var string|list<string>
     */
    'scriptGroups' => env('TRANSLATION_SCRIPT_GROUPS', ''),

    /**
     * Start of this address. Change it when the application is in a subdirectory, for example `/shop/_atom/lang`.
     *
     * @var string
     */
    'scriptPath' => (string) env('TRANSLATION_SCRIPT_PATH', '/_atom/lang'),

    /**
     * Directories in which `php atom.php translation:usage` looks for keys of texts.
     *
     * @var string|list<string>
     */
    'scan' => env('TRANSLATION_SCAN', 'app,public,resources'),
];
