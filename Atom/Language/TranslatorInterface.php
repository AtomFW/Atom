<?php

declare(strict_types=1);

namespace Atom\Language;

use Atom\AllowedValue\AllowedValue;

/**
 * What the core needs from texts in many languages. The module `Translation` provides it as `Atom::$app->translator`;
 * without the module the property is null and texts stay as they are written in the code.
 */
interface TranslatorInterface
{
    /**
     * @param array<string, mixed> $values Values for the names in braces
     */
    public function text(string $key, array $values = [], ?string $locale = null): string;

    /**
     * A text with the names in braces left as they are, or null when it does not exist or has forms for numbers.
     */
    public function template(string $key, ?string $locale = null): ?string;

    public function has(string $key, ?string $locale = null): bool;

    /**
     * Current language, for example `pl`.
     */
    public function locale(): string;

    /**
     * Numbers, money and dates written as in the current language, or in the given one.
     */
    public function format(?string $locale = null): LocaleFormat;

    /**
     * Tags for `<head>` that show search engines the same page in other languages.
     */
    public function headTags(): string;

    /**
     * Translation of the label of an allowed value that has no text in the files.
     */
    public function labelFromDatabase(AllowedValue $value, ?string $locale): ?string;
}
