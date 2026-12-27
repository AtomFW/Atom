<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

/**
 * One text from a file: a plain one, or one with forms for numbers (`one`, `few`, `=0`...).
 *
 * A name in braces, `{name}`, is replaced with a value. The form is chosen by the value `count`.
 */
final class TranslationText
{
    public const string COUNT = 'count';

    private const string PLACEHOLDER = '/\{([A-Za-z_]\w*)\}/';

    /**
     * @param array<array-key, mixed> $value
     */
    public static function hasForms(array $value): bool
    {
        return $value !== [] && \array_all(\array_keys($value), self::isForm(...));
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, string>|null Null when something in it is not a text
     */
    public static function forms(array $value): ?array
    {
        $forms = [];
        foreach ($value as $name => $form) {
            if (!\is_string($form)) {
                return null;
            }
            $forms[(string) $name] = $form;
        }

        return $forms;
    }

    public static function isForm(int|string $name): bool
    {
        return \in_array($name, PluralRules::CATEGORIES, true) || \preg_match('/^=\d{1,9}$/D', (string) $name) === 1;
    }

    /**
     * @param string|array<string, string> $text
     * @return list<string> Names in braces, in alphabetical order
     */
    public static function placeholders(string|array $text): array
    {
        $names = [];
        foreach ((array) $text as $form) {
            \preg_match_all(self::PLACEHOLDER, $form, $found);
            $names = [...$names, ...$found[1]];
        }
        $names = \array_values(\array_unique($names));
        \sort($names);

        return $names;
    }

    /**
     * @param array<string, string> $forms
     */
    public static function choose(array $forms, string $locale, int|float $number): string
    {
        $exact = \is_int($number) || \floor($number) === $number ? '=' . (int) $number : '';

        return $forms[$exact] ?? $forms[PluralRules::category($locale, $number)] ?? $forms['other'];
    }

    /**
     * @param array<string, string> $values
     */
    public static function fill(string $text, array $values): string
    {
        return (string) \preg_replace_callback(
            self::PLACEHOLDER,
            static fn(array $found): string => $values[$found[1]] ?? $found[0],
            $text,
        );
    }
}
