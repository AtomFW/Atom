<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use InvalidArgumentException;

/**
 * Names of languages: `pl`, `en-GB`, `zh-Hant`.
 */
final class Locale
{
    private const int MAX_HEADER = 1000;

    /**
     * Writes a name in one way: `pt_br` becomes `pt-BR`.
     *
     * @return string|null Null when it is not a name of a language
     */
    public static function tryNormalize(string $locale): ?string
    {
        if (\preg_match('/^([A-Za-z]{2,3})(?:[-_]([A-Za-z]{4}))?(?:[-_]([A-Za-z]{2}|\d{3}))?$/D', $locale, $parts) !== 1) {
            return null;
        }

        return \implode('-', \array_filter([
            \strtolower($parts[1]),
            \ucfirst(\strtolower($parts[2] ?? '')),
            \strtoupper($parts[3] ?? ''),
        ], static fn(string $part): bool => $part !== ''));
    }

    public static function normalize(string $locale): string
    {
        return self::tryNormalize($locale)
            ?? throw new InvalidArgumentException("\"{$locale}\" is not a name of a language. Write for example pl or pt-BR.");
    }

    /**
     * The language without the country: `pt` for `pt-BR`.
     */
    public static function base(string $locale): string
    {
        return \explode('-', $locale)[0];
    }

    /**
     * Finds the wanted language, or the same one from another country, among the available ones.
     *
     * @param list<string> $available
     */
    public static function match(string $wanted, array $available): ?string
    {
        $wanted = self::tryNormalize($wanted);
        if ($wanted === null) {
            return null;
        }

        $base = self::base($wanted);
        foreach ([$wanted, $base] as $name) {
            if (\in_array($name, $available, true)) {
                return $name;
            }
        }

        return \array_find($available, static fn(string $locale): bool => self::base($locale) === $base);
    }

    /**
     * Picks the best language from the header `Accept-Language`.
     *
     * @param list<string> $available
     */
    public static function fromHeader(string $header, array $available): ?string
    {
        $wanted = [];
        foreach (\explode(',', \substr($header, 0, self::MAX_HEADER)) as $range) {
            if (\preg_match('/^\s*([A-Za-z0-9-]+)\s*(?:;\s*q=([01](?:\.\d{0,3})?))?\s*$/D', $range, $parts) === 1) {
                $weight = (float) ($parts[2] ?? 1);
                if ($weight > 0) {
                    $wanted[$parts[1]] = $weight;
                }
            }
        }
        // Languages of the same weight stay in the order of the header.
        \arsort($wanted);

        foreach (\array_keys($wanted) as $name) {
            $found = self::match((string) $name, $available);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
