<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\Cache\MemoryCacheManager;
use Atom\DataBase\Database;
use Atom\DataBase\Row;
use Doctrine\DBAL\Exception\TableNotFoundException;
use LogicException;

/**
 * Texts changed in the application (table `translations`), used instead of the ones from files.
 */
final readonly class TranslationStore
{
    public function __construct(
        private Database $database,
        private ?MemoryCacheManager $cache = null,
        private int $cacheSeconds = 0,
    ) {
    }

    /**
     * @return array<string, string|array<string, string>> Key => text in this language
     */
    public function texts(string $locale): array
    {
        $cached = $this->isCached() ? $this->cache?->get($this->cacheKey($locale)) : null;
        if (\is_array($cached)) {
            return self::correct($cached);
        }

        try {
            $rows = $this->database->fetchRows('translations', ['locale' => $locale], ['text_key', 'value'], limit: 0);
        } catch (TableNotFoundException $e) {
            throw new LogicException(
                'The table of changed texts does not exist. Run: php atom.php module:migrate Translation, or set TRANSLATION_DATABASE=false.',
                previous: $e,
            );
        }

        $texts = [];
        foreach ($rows as $row) {
            $texts[Row::toString($row['text_key'])] = \json_decode(Row::toString($row['value']), true, 4, \JSON_THROW_ON_ERROR);
        }
        $texts = self::correct($texts);
        if ($this->isCached()) {
            $this->cache?->set($this->cacheKey($locale), $texts, $this->cacheSeconds);
        }

        return $texts;
    }

    /**
     * Leaves out whatever is neither a text nor forms of a text, so the text from the file is used.
     *
     * @param array<array-key, mixed> $values
     * @return array<string, string|array<string, string>>
     */
    private static function correct(array $values): array
    {
        $texts = [];
        foreach ($values as $key => $value) {
            $text = match (true) {
                \is_string($value) => $value,
                \is_array($value) => TranslationText::forms($value),
                default => null,
            };
            if ($text !== null) {
                $texts[(string) $key] = $text;
            }
        }

        return $texts;
    }

    /**
     * @param string|array<string, string> $text
     */
    public function save(string $locale, string $key, string|array $text, ?int $userId): void
    {
        $this->database->upsertRow('translations', [
            'locale' => $locale,
            'text_key' => $key,
            'value' => \json_encode($text, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            'updated_by' => $userId,
            'updated_at' => \time(),
        ], ['locale', 'text_key']);
        $this->cache?->delete($this->cacheKey($locale));
    }

    /**
     * @return bool False when the text was not changed in the application
     */
    public function delete(string $locale, string $key): bool
    {
        $isDeleted = $this->database->deleteRows('translations', ['locale' => $locale, 'text_key' => $key]) > 0;
        $this->cache?->delete($this->cacheKey($locale));

        return $isDeleted;
    }

    private function isCached(): bool
    {
        return $this->cache !== null && $this->cacheSeconds > 0;
    }

    private function cacheKey(string $locale): string
    {
        return "translation.{$this->database->tablePrefix}{$locale}";
    }
}
