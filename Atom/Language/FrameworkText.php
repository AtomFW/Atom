<?php

declare(strict_types=1);

namespace Atom\Language;

use Atom\Atom;
use Throwable;

/**
 * Texts of the framework (`atom.*`) in the language of the visitor. Without the module Translation they stay in English.
 */
final class FrameworkText
{
    /** Messages of exceptions that the framework itself shows to visitors. Messages written by the application stay as they are. */
    private const array SHOWN = [
        'You don\'t have permission to access this page' => 'error.forbidden',
        'The request was refused, because it was not sent from a page of this site. Reload the page and try again.' => 'error.foreign_page',
        'The key is wrong, ended or was removed.' => 'error.unauthorized',
        'The redirect was refused, because its address leads outside this site.' => 'error.foreign_redirect',
        'Type your password again to do this.' => 'error.password',
        'Page not found' => 'error.not_found',
        'This address does not accept this method.' => 'error.method',
        'Too Many Requests.' => 'error.too_many',
        'Internal Server Error' => 'error.server',
    ];

    /**
     * @param string $key Without the group, such as `rule.required`
     * @param array<string, string|int> $values
     */
    public static function get(string $key, string $default, array $values = []): string
    {
        $translator = isset(Atom::$app) ? Atom::$app->translator : null;

        $places = [];
        foreach ($values as $name => $value) {
            $places['{' . $name . '}'] = (string) $value;
        }

        return \strtr($translator?->template("atom.{$key}") ?? $default, $places);
    }

    /**
     * Message of an error page.
     */
    public static function ofException(Throwable $exception): string
    {
        $message = $exception->getMessage();
        $key = self::SHOWN[$message] ?? null;

        return $key === null ? $message : self::get($key, $message);
    }
}
