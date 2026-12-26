<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

/**
 * Texts from files `<directory>/<language>/<group>.php`, `.json` or `.tlang` (`Tlang`). Each file is read once per process.
 *
 * @phpstan-type Texts array<string, string|array<string, string>>
 */
final class TranslationCatalog
{
    private const string GROUP = '[A-Za-z][A-Za-z0-9_-]{0,63}';
    private const string PART = '/^[A-Za-z0-9_-]{1,64}$/D';

    /** The first one with a text wins. */
    public const array EXTENSIONS = ['php', 'json', 'tlang'];

    /** Longest key that fits in the database. */
    private const int MAX_KEY = 190;

    /** @var array<string, array<string, Texts>> Language => group => texts */
    private array $read = [];

    /**
     * @param list<string> $directories The first one with a text wins
     */
    public function __construct(private array $directories)
    {
    }

    /**
     * Adds texts of a module or a plugin. Files of the application stay more important.
     */
    public function addDirectory(string $directory): void
    {
        if (!\in_array($directory, $this->directories, true)) {
            $this->directories[] = $directory;
            $this->read = [];
        }
    }

    /**
     * @return string|array<string, string>|null Null when the file of this language has no such text
     */
    public function find(string $locale, string $key): string|array|null
    {
        $group = \strstr($key, '.', true);

        return $group === false ? null : $this->group($locale, $group)[$key] ?? null;
    }

    /**
     * @return Texts Full keys with texts
     */
    public function group(string $locale, string $group): array
    {
        // Both names become a part of a path.
        if (\preg_match('/^' . self::GROUP . '$/D', $group) !== 1 || Locale::tryNormalize($locale) !== $locale) {
            return [];
        }

        return $this->read[$locale][$group] ??= $this->readGroup($locale, $group);
    }

    /**
     * @return list<string> Names of groups that have a file in this language
     */
    public function groups(string $locale): array
    {
        $groups = [];
        foreach ($this->directories as $directory) {
            foreach (\is_dir("{$directory}/{$locale}") ? \scandir("{$directory}/{$locale}") ?: [] : [] as $file) {
                if (\preg_match('/^(' . self::GROUP . ')\.(?:' . \implode('|', self::EXTENSIONS) . ')$/D', $file, $found) === 1) {
                    $groups[] = $found[1];
                }
            }
        }
        $groups = \array_values(\array_unique($groups));
        \sort($groups);

        return $groups;
    }

    /**
     * @return Texts
     */
    private function readGroup(string $locale, string $group): array
    {
        $texts = [];
        foreach ($this->directories as $directory) {
            foreach (self::EXTENSIONS as $extension) {
                $file = "{$directory}/{$locale}/{$group}.{$extension}";
                if (\is_file($file)) {
                    $texts += self::flatten(self::readFile($file), $group, $file);
                }
            }
        }

        return $texts;
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function readFile(string $file): array
    {
        if (\str_ends_with($file, '.tlang')) {
            return Tlang::read((string) \file_get_contents($file), $file);
        }
        $content = \str_ends_with($file, '.php')
            ? (static fn(string $__file): mixed => require $__file)($file)
            : \json_decode((string) \file_get_contents($file), true, 16);

        return \is_array($content)
            ? $content
            : throw new TranslationException("The file {$file} must " . (\str_ends_with($file, '.php') ? 'return an array.' : 'contain a correct JSON object.'));
    }

    /**
     * @param array<array-key, mixed> $content
     * @return Texts
     */
    private static function flatten(array $content, string $prefix, string $file): array
    {
        $texts = [];
        foreach ($content as $name => $value) {
            $key = "{$prefix}.{$name}";
            if (\preg_match(self::PART, (string) $name) !== 1 || \strlen($key) > self::MAX_KEY) {
                throw new TranslationException("Wrong key \"{$key}\" in {$file}. Use letters, digits, _ and -; levels are made with arrays, in .tlang with dots.");
            }

            if (\is_string($value)) {
                $texts[$key] = $value;
            } elseif (\is_array($value) && TranslationText::hasForms($value)) {
                $texts[$key] = self::assertForms($value, "\"{$key}\" in {$file}");
            } elseif (\is_array($value)) {
                $texts += self::flatten($value, $key, $file);
            } else {
                throw new TranslationException("The text \"{$key}\" in {$file} is " . \get_debug_type($value) . ', not a text.');
            }
        }

        return $texts;
    }

    /**
     * @param array<array-key, mixed> $forms
     * @return array<string, string>
     */
    public static function assertForms(array $forms, string $where): array
    {
        if (!TranslationText::hasForms($forms) || !isset($forms['other']) || !\array_all($forms, static fn(mixed $form): bool => \is_string($form))) {
            throw new TranslationException(
                "Forms for numbers of {$where} must be texts named zero, one, two, few, many, other or =5. The form \"other\" is required.",
            );
        }

        /** @var array<string, string> $forms */
        return $forms;
    }
}
