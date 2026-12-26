<?php

declare(strict_types=1);

/**
 * Quick: `{{products.0.available}}` placeholders in views and other texts (`Atom\Quick\Quick`)
 */

return [
    /**
     * Fill in placeholders written in view files. `quick()->render()` works also when it is off.
     *
     * Views with placeholders are prepared once in `runtime/cache/views`, so this directory must be writable.
     *
     * @var bool
     */
    'on' => (bool) env('QUICK_ON', true),

    /**
     * Escape values for HTML (XSS protection). `{!! key !!}` is never escaped.
     *
     * @var bool
     */
    'escapeHtml' => (bool) env('QUICK_ESCAPE_HTML', true),

    /**
     * Data of Atom allowed as `{{atom.*}}`. Everything else throws an exception.
     *
     * Available: name, version, url, locale (main language), language (of the visitor), date, datetime, year, request.path, request.method, user.id, user.name
     * and core.* (core.version, core.author…). `core.*` allows a whole branch, `*` everything, an empty text nothing.
     *
     * @var string|list<string>
     */
    'atom' => env('QUICK_ATOM', 'name,version,core.version,url,locale,language,date,year'),

    /**
     * Settings allowed as `{{config:*}}`, for example `app.name` or a whole branch `app.head.*`.
     *
     * Secrets, user names and database settings are never shown, even when they are listed here.
     *
     * @var string|list<string>
     */
    'config' => env('QUICK_CONFIG', 'app.name,app.locale,app.uri'),

    /**
     * Texts shown for true and false.
     *
     * @var string
     */
    'trueText' => (string) env('QUICK_TRUE_TEXT', 'true'),
    'falseText' => (string) env('QUICK_FALSE_TEXT', 'false'),
];
