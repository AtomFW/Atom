<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\Atom;
use Atom\DataBase\Row;
use Atom\User\UserModel;
use LogicException;

/**
 * Content of a model in many languages:
 *
 *     final class Product extends DbModel
 *     {
 *         use HasTranslations;
 *
 *         public static function translatedFields(): array
 *         {
 *             return ['name', 'description'];
 *         }
 *     }
 *
 *     $product->translated('name');                            // in the language of the visitor
 *     $product->saveTranslations('en', ['name' => 'Chair']);
 *     $products = Product::withTranslations($products);        // before showing a list: one query for all
 *
 * The properties of the model always hold the main language, so saving the model never mixes languages.
 */
trait HasTranslations
{
    /**
     * @return list<string> Names of translated columns
     */
    abstract public static function translatedFields(): array;

    /**
     * The text in the language of the visitor, or in the given one. Without a translation it is the original.
     */
    public function translated(string $field, ?string $locale = null): string
    {
        self::assertTranslated($field);
        $contents = self::contentTranslations();
        $contents?->load(static::tableName(), [$this], self::translationId(...), static::translatedFields(), $locale);

        return $contents?->ofModel($this, $field, $locale) ?? Row::toString($this->{self::translatedProperty($field)} ?? '');
    }

    /**
     * @param array<string, string|null> $texts Column => text; null or an empty text removes the translation
     */
    public function saveTranslations(string $locale, array $texts, ?UserModel $by = null): void
    {
        \array_map(self::assertTranslated(...), \array_keys($texts));
        $contents = self::contentTranslations() ?? throw new LogicException('Translated content needs the module Translation (MODULE_TRANSLATION=true).');
        $contents->save(static::tableName(), self::translationId($this), $locale, $texts, $by, static::primaryKey());
        $contents->forget($this);
    }

    /**
     * Reads translations of a whole list with one query.
     *
     * @template T of self
     * @param array<array-key, T> $models
     * @return array<array-key, T> The same models
     */
    public static function withTranslations(array $models, ?string $locale = null): array
    {
        self::contentTranslations()?->load(static::tableName(), $models, self::translationId(...), static::translatedFields(), $locale);

        return $models;
    }

    /**
     * Call it after deleting the row.
     */
    public static function deleteTranslations(int|string $id): void
    {
        self::contentTranslations()?->delete(static::tableName(), $id);
    }

    private static function contentTranslations(): ?ContentTranslations
    {
        $translator = isset(Atom::$app) ? Atom::$app->translator : null;

        return $translator instanceof Translator ? $translator->contents() : null;
    }

    private static function translationId(self $model): int|string
    {
        $id = $model->{$model::primaryKey()};

        return \is_int($id) || \is_string($id) ? $id : throw new LogicException('Save the row before its translations.');
    }

    private static function assertTranslated(string $field): void
    {
        if (!\in_array($field, static::translatedFields(), true)) {
            throw new LogicException(static::class . " has no translated field \"{$field}\". It has: " . \implode(', ', static::translatedFields()) . '.');
        }
    }

    /**
     * The property of the column `short_name` is `shortName`, unless the model has one named like the column.
     */
    private static function translatedProperty(string $field): string
    {
        return \property_exists(static::class, $field) ? $field : \lcfirst(\str_replace('_', '', \ucwords($field, '_')));
    }
}
