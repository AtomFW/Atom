<?php

declare(strict_types=1);

namespace Atom\Runner;

/**
 * Finds the end of PHP code written inside a template: `@if (count($a[')']) > 1)`.
 */
final class RunnerReader
{
    /**
     * Returns the position of the closing text, skipping texts in quotes and pairs of brackets, or null.
     */
    public static function find(string $code, int $at, string $closing): ?int
    {
        $length = \strlen($code);
        for ($depth = 0; $at < $length; $at++) {
            if ($depth === 0 && \substr_compare($code, $closing, $at, \strlen($closing)) === 0) {
                return $at;
            }
            $character = $code[$at];
            if ($character === '"' || $character === "'") {
                $at = self::endOfText($code, $at);
                if ($at === null) {
                    return null;
                }
            } elseif (\str_contains('([{', $character)) {
                $depth++;
            } elseif (\str_contains(')]}', $character) && --$depth < 0) {
                return null;
            }
        }

        return null;
    }

    /**
     * Splits arguments at commas that are not inside brackets or quotes.
     *
     * @return list<string>
     */
    public static function arguments(string $code): array
    {
        $arguments = [];
        for ($start = 0; ($comma = self::find($code, $start, ',')) !== null; $start = $comma + 1) {
            $arguments[] = \trim(\substr($code, $start, $comma - $start));
        }
        $last = \trim(\substr($code, $start));

        return $last === '' ? $arguments : [...$arguments, $last];
    }

    private static function endOfText(string $code, int $at): ?int
    {
        $quote = $code[$at];
        for ($at++; $at < \strlen($code); $at++) {
            if ($code[$at] === '\\') {
                $at++;
            } elseif ($code[$at] === $quote) {
                return $at;
            }
        }

        return null;
    }
}
