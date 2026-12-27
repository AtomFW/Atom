<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Atom\User\UserModel;
use Closure;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Generator;
use LogicException;
use WeakMap;

/**
 * Content of the database in many languages (table `content_translations`), for example names of products. The text in the
 * main language stays where it was, in the row itself:
 *
 *     $contents = Atom::$app->translator->contents();
 *     $contents->save('products', 7, 'en', ['name' => 'Chair']);
 *     $products = $contents->rows('products', $products, ['name', 'description']);   // one query for the whole list
 *
 * A model uses it in a shorter way with the trait `HasTranslations`. The caller decides who may save translations.
 */
final class ContentTranslations
{
    private const string TABLE = 'content_translations';
    private const int BATCH = 500;
    private const int MAX_BYTES = 60_000;

    /** @var WeakMap<object, array<string, array<string, string>>> Model => language => field => text */
    private WeakMap $ofModels;

    public function __construct(
        private readonly Database $database,
        private readonly Translator $translator,
    ) {
        /** @var WeakMap<object, array<string, array<string, string>>> $map */
        $map = new WeakMap();
        $this->ofModels = $map;
    }

    /**
     * Saves texts of one row in a language other than the main one.
     *
     * @param array<string, string|null> $texts Column => text; null or an empty text removes the translation
     * @param string $key Primary key of the table
     */
    public function save(string $table, int|string $id, string $locale, array $texts, ?UserModel $by = null, string $key = 'id'): void
    {
        $locale = $this->assertOther($locale);
        self::assertNames($table, $key, ...\array_keys($texts));
        if ($texts === []) {
            return;
        }
        foreach ($texts as $field => $text) {
            if ($text !== null && (!\mb_check_encoding($text, 'UTF-8') || \strlen($text) > self::MAX_BYTES)) {
                throw new TranslationException("The translation of \"{$field}\" must be in UTF-8 and have up to " . self::MAX_BYTES . ' bytes.');
            }
        }

        $row = $this->database->fetchRow($table, [$key => $id], \array_keys($texts))
            ?? throw new TranslationException("The table {$table} has no row {$id} to translate.");
        $userId = $by === null ? null : $by->{$by::primaryKey()} ?? null;
        $this->withTable(fn(): mixed => $this->database->transactional(function () use ($table, $id, $locale, $texts, $row, $userId): null {
            foreach ($texts as $field => $text) {
                $place = ['table_name' => $table, 'row_id' => (string) $id, 'field_name' => $field, 'locale' => $locale];
                if ($text === null || \trim($text) === '') {
                    $this->database->deleteRows(self::TABLE, $place);
                    continue;
                }
                $this->database->upsertRow(self::TABLE, [
                    ...$place,
                    'value' => $text,
                    'source_hash' => self::hashOf(Row::toString($row[$field])),
                    'updated_by' => \is_numeric($userId) ? (int) $userId : null,
                    'updated_at' => \time(),
                ], \array_keys($place));
            }

            return null;
        }));
    }

    /**
     * Everything translated in one row, for a form that edits it.
     *
     * @return array<string, array<string, string>> Language => column => text
     */
    public function of(string $table, int|string $id): array
    {
        $texts = [];
        foreach ($this->read(['table_name' => $table, 'row_id' => (string) $id]) as $row) {
            $read = new Row($row);
            $texts[$read->string('locale')][$read->string('field_name')] = $read->string('value');
        }

        return $texts;
    }

    /**
     * Puts texts in the language of the visitor in rows read from the database. What has no translation stays as it is.
     * Only for showing: rows changed this way must not be saved back.
     *
     * @param array<array-key, array<string, mixed>> $rows
     * @param list<string> $fields Columns to translate
     * @param string $key Column with the number of the row
     * @return array<array-key, array<string, mixed>>
     */
    public function rows(string $table, array $rows, array $fields, ?string $locale = null, string $key = 'id'): array
    {
        $texts = $this->textsOf($table, \array_map(Row::toString(...), \array_column($rows, $key)), $fields, $locale);
        foreach ($rows as $index => $row) {
            $rows[$index] = [...$row, ...\array_intersect_key($texts[Row::toString($row[$key])] ?? [], $row)];
        }

        return $rows;
    }

    /**
     * Texts of many rows with as few queries as possible.
     *
     * @param array<array-key, int|string> $ids
     * @param list<string> $fields
     * @return array<string, array<string, string>> Row => column => text; only what is translated
     */
    public function textsOf(string $table, array $ids, array $fields, ?string $locale = null): array
    {
        $sources = $this->sources($locale);
        if ($sources === [] || $ids === [] || $fields === []) {
            return [];
        }

        $found = [];
        foreach (\array_chunk(\array_unique(\array_map(\strval(...), $ids)), self::BATCH) as $batch) {
            $criteria = ['table_name' => $table, 'row_id' => $batch, 'field_name' => $fields, 'locale' => $sources];
            foreach ($this->read($criteria) as $row) {
                $read = new Row($row);
                $found[$read->string('locale')][$read->string('row_id')][$read->string('field_name')] = $read->string('value');
            }
        }

        // The first language of the chain that has the text wins.
        $texts = [];
        foreach ($sources as $source) {
            foreach ($found[$source] ?? [] as $id => $byField) {
                $texts[$id] = ($texts[$id] ?? []) + $byField;
            }
        }

        return $texts;
    }

    /**
     * All translations of one column of a small table, such as a list of values. A translation of a text that has changed
     * since then is left out.
     *
     * @return array<int|string, array{text: string, hash: string}> Row => text with `hashOf()` of its original
     */
    public function column(string $table, string $field, ?string $locale = null): array
    {
        $sources = $this->sources($locale);
        $texts = [];
        foreach ($sources === [] ? [] : $this->read(['table_name' => $table, 'field_name' => $field, 'locale' => $sources]) as $row) {
            $read = new Row($row);
            $texts[$read->string('locale')][$read->string('row_id')] = ['text' => $read->string('value'), 'hash' => $read->string('source_hash')];
        }

        $all = [];
        foreach ($sources as $source) {
            $all += $texts[$source] ?? [];
        }

        return $all;
    }

    /**
     * Reads translations of many models at once, so showing a list does not ask the database for each of them.
     *
     * @template T of object
     * @param array<array-key, T> $models
     * @param Closure(T): (int|string) $idOf
     * @param list<string> $fields Columns
     */
    public function load(string $table, array $models, Closure $idOf, array $fields, ?string $locale = null): void
    {
        $locale ??= $this->translator->locale();
        $missing = \array_filter($models, fn(object $model): bool => !isset(($this->ofModels[$model] ?? [])[$locale]));
        $texts = $this->textsOf($table, \array_map($idOf, $missing), $fields, $locale);
        foreach ($missing as $model) {
            $known = $this->ofModels[$model] ?? [];
            $known[$locale] = $texts[(string) $idOf($model)] ?? [];
            $this->ofModels[$model] = $known;
        }
    }

    /**
     * @return string|null Null when there is no translation; the model must have been given to `load()` before
     */
    public function ofModel(object $model, string $field, ?string $locale = null): ?string
    {
        return ($this->ofModels[$model] ?? [])[$locale ?? $this->translator->locale()][$field] ?? null;
    }

    /**
     * Forgets what was read for a model.
     */
    public function forget(object $model): void
    {
        unset($this->ofModels[$model]);
    }

    /**
     * Removes translations of a deleted row, or only one language of it.
     */
    public function delete(string $table, int|string $id, ?string $locale = null): int
    {
        $criteria = ['table_name' => $table, 'row_id' => (string) $id, ...($locale === null ? [] : ['locale' => Locale::normalize($locale)])];

        return $this->withTable(fn(): int => $this->database->deleteRows(self::TABLE, $criteria));
    }

    /**
     * Finds what is still to be translated: missing texts, and ones whose original has changed since then.
     *
     * @param list<string> $fields
     * @return Generator<int, array{id: string, field: string, is_missing: bool}>
     */
    public function toDo(string $table, array $fields, string $locale, string $key = 'id'): Generator
    {
        $locale = $this->assertOther($locale);
        self::assertNames($table, $key, ...$fields);
        $columns = \implode(', ', \array_map($this->database->quoteIdentifier(...), [$key, ...$fields]));
        $id = $this->database->quoteIdentifier($key);
        $last = null;
        do {
            $sql = "SELECT {$columns} FROM {$this->database->quotedTable($table)}" . ($last === null ? '' : " WHERE {$id} > ?") . " ORDER BY {$id}";
            $rows = $this->database->rawQuery(
                $this->database->getDatabasePlatform()->modifyLimitQuery($sql, self::BATCH),
                $last === null ? [] : [$last],
            );
            $hashes = [];
            $criteria = ['table_name' => $table, 'row_id' => \array_map(Row::toString(...), \array_column($rows, $key)), 'field_name' => $fields, 'locale' => $locale];
            foreach ($rows === [] ? [] : $this->read($criteria) as $row) {
                $read = new Row($row);
                $hashes[$read->string('row_id')][$read->string('field_name')] = $read->string('source_hash');
            }
            foreach ($rows as $row) {
                $last = $row[$key];
                $rowId = Row::toString($last);
                foreach ($fields as $field) {
                    $original = Row::toString($row[$field]);
                    $hash = $hashes[$rowId][$field] ?? null;
                    if ($original !== '' && $hash !== self::hashOf($original)) {
                        yield ['id' => $rowId, 'field' => $field, 'is_missing' => $hash === null];
                    }
                }
            }
        } while (\count($rows) === self::BATCH);
    }

    public static function hashOf(string $original): string
    {
        return \hash('xxh128', $original);
    }

    /**
     * Languages to look for, before the main one, whose text is in the row itself.
     *
     * @return list<string>
     */
    private function sources(?string $locale): array
    {
        $sources = [];
        foreach ($this->translator->chain($locale === null ? $this->translator->locale() : Locale::normalize($locale)) as $source) {
            if ($source === $this->translator->settings->locale) {
                break;
            }
            $sources[] = $source;
        }

        return $sources;
    }

    private function assertOther(string $locale): string
    {
        $locale = Locale::normalize($locale);
        if ($locale === $this->translator->settings->locale) {
            throw new TranslationException("Texts in the main language \"{$locale}\" are in the row itself, so save them there.");
        }

        return \in_array($locale, $this->translator->locales(), true)
            ? $locale
            : throw new TranslationException("The language \"{$locale}\" is not on the list \"locales\" in config/translation.php.");
    }

    private static function assertNames(string ...$names): void
    {
        foreach ($names as $name) {
            if (\preg_match('/^[A-Za-z_]\w{0,63}$/D', $name) !== 1) {
                throw new TranslationException("\"{$name}\" is not a name of a table or a column.");
            }
        }
    }

    /**
     * @param array<string, mixed> $criteria
     * @return array<array-key, array<string, mixed>>
     */
    private function read(array $criteria): array
    {
        return $this->withTable(fn(): array => $this->database->fetchRows(self::TABLE, $criteria, limit: 0));
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function withTable(Closure $work): mixed
    {
        try {
            return $work();
        } catch (TableNotFoundException $e) {
            if (!\str_contains($e->getMessage(), self::TABLE)) {
                throw $e;
            }
            throw new LogicException('The table of translated content does not exist. Run: php atom.php module:migrate Translation.', previous: $e);
        }
    }
}
