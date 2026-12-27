<?php

declare(strict_types=1);

namespace Atom\Support;

/**
 * Shortens texts for messages. Works also without the extension mbstring, unlike `mb_strimwidth()`.
 */
final class ShortText
{
    /**
     * @param int $length Greatest number of characters, together with `$ending`
     */
    public static function of(string $text, int $length, string $ending = '...'): string
    {
        if (\mb_strlen($text, 'UTF-8') <= $length) {
            return $text;
        }

        return \mb_substr($text, 0, \max(0, $length - \mb_strlen($ending, 'UTF-8')), 'UTF-8') . $ending;
    }
}
