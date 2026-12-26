<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use InvalidArgumentException;
use MessageFormatter;

/**
 * Which form of a text goes with a number: in Polish 1 is `one`, 2 is `few`, 5 is `many` and 1.5 is `other`.
 *
 * The extension `intl` knows the rules of every language. Without it only the languages listed below work.
 */
final class PluralRules
{
    /** @var list<string> */
    public const array CATEGORIES = ['zero', 'one', 'two', 'few', 'many', 'other'];

    private const string PATTERN = '{0,plural,zero{zero}one{one}two{two}few{few}many{many}other{other}}';

    /** @var array<string, string> Language => rule used without `intl` */
    private const array RULES = [
        'pl' => 'polish',
        'ru' => 'eastern', 'uk' => 'eastern', 'be' => 'eastern',
        'cs' => 'czech', 'sk' => 'czech',
        'en' => 'english', 'de' => 'english', 'nl' => 'english', 'sv' => 'english', 'fi' => 'english', 'et' => 'english',
        'no' => 'plain', 'nb' => 'plain', 'hu' => 'plain', 'bg' => 'plain', 'el' => 'plain', 'tr' => 'plain',
        'ja' => 'none', 'ko' => 'none', 'zh' => 'none', 'vi' => 'none', 'th' => 'none', 'id' => 'none',
    ];

    /**
     * @param bool|null $useIntl Null uses the extension when it is installed
     */
    public static function category(string $locale, int|float $number, ?bool $useIntl = null): string
    {
        if ($useIntl ?? \class_exists(MessageFormatter::class)) {
            $category = MessageFormatter::formatMessage(\str_replace('-', '_', $locale), self::PATTERN, [\abs($number)]);
            if (\is_string($category) && $category !== '') {
                return $category;
            }
        }

        return self::ownCategory($locale, \abs($number));
    }

    /**
     * Forms the language uses for whole numbers and fractions.
     *
     * @return list<string>
     */
    public static function categoriesOf(string $locale): array
    {
        $used = [];
        foreach ([...\range(0, 200), 1000, 1_000_000, 0.5, 1.5, 2.5] as $number) {
            $used[self::category($locale, $number)] = true;
        }

        return \array_values(\array_filter(self::CATEGORIES, static fn(string $name): bool => isset($used[$name])));
    }

    private static function ownCategory(string $locale, int|float $number): string
    {
        $rule = self::RULES[Locale::base($locale)]
            ?? throw new InvalidArgumentException("The forms of numbers in the language \"{$locale}\" need the PHP extension intl.");
        $isWhole = \floor((float) $number) === (float) $number;
        $last = $isWhole ? \fmod((float) $number, 10) : -1.0;
        $lastTwo = $isWhole ? \fmod((float) $number, 100) : -1.0;
        $isFew = $last >= 2 && $last <= 4 && ($lastTwo < 12 || $lastTwo > 14);

        return match ($rule) {
            'none' => 'other',
            'plain' => $number == 1 ? 'one' : 'other',
            'english' => $isWhole && $number == 1 ? 'one' : 'other',
            'czech' => match (true) {
                !$isWhole => 'many',
                $number == 1 => 'one',
                $number >= 2 && $number <= 4 => 'few',
                default => 'other',
            },
            'polish' => match (true) {
                !$isWhole => 'other',
                $number == 1 => 'one',
                $isFew => 'few',
                default => 'many',
            },
            default => match (true) {
                !$isWhole => 'other',
                $last === 1.0 && $lastTwo !== 11.0 => 'one',
                $isFew => 'few',
                default => 'many',
            },
        };
    }
}
