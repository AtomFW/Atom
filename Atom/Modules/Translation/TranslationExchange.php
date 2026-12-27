<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use InvalidArgumentException;

/**
 * Texts for a translator who does not work with code: a table (CSV), JSON or `.tlang` with the original and the translation. What
 * comes back is checked before anything is written.
 */
final readonly class TranslationExchange
{
    private const string BOM = "\u{FEFF}";

    public function __construct(private Translator $translator)
    {
    }

    /**
     * @param string $format `csv`, `json` or `tlang`
     * @param list<string> $groups Empty means all groups of the application
     * @param bool $onlyMissing Only texts without a translation
     */
    public function export(string $locale, string $format = 'csv', array $groups = [], bool $onlyMissing = false): string
    {
        $locale = $this->target($locale);
        $from = $this->translator->settings->locale;
        $rows = [];
        foreach ($this->originals($groups) as $key => $original) {
            $translated = $this->own($locale, $key);
            if (!$onlyMissing || $translated === null || \is_array($translated) !== \is_array($original)) {
                $rows[$key] = ['from' => $original, 'to' => $translated];
            }
        }

        return match ($format) {
            'json' => \json_encode(
                ['from' => $from, 'to' => $locale, 'texts' => (object) $rows],
                \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            ) . "\n",
            'csv' => self::BOM . self::line(['key', 'form', $from, $locale]) . \implode('', \array_map(
                static fn(string $key, array $row): string => self::toLines($key, $row['from'], $row['to'], $locale),
                \array_keys($rows),
                $rows,
            )),
            'tlang' => "# translation: {$from} > {$locale}\n# Write the translation after =. Lines beginning with # show the original.\n" . \implode('', \array_map(
                static fn(string $key, array $row): string => self::toEntries($key, $row['from'], $row['to'], $locale),
                \array_keys($rows),
                $rows,
            )),
            default => throw new InvalidArgumentException('The format must be csv, json or tlang.'),
        };
    }

    /**
     * Reads what a translator sent back.
     *
     * @return array{texts: array<string, string|array<string, string>>, problems: list<string>} Only texts that differ from the present ones
     */
    public function read(string $locale, string $content): array
    {
        $locale = $this->target($locale);
        $content = \str_starts_with($content, self::BOM) ? \substr($content, \strlen(self::BOM)) : $content;
        if (!\mb_check_encoding($content, 'UTF-8')) {
            throw new TranslationException('The file must be in UTF-8. In Excel save it as "CSV UTF-8".');
        }
        $given = match (true) {
            \str_starts_with(\ltrim($content), '{') => self::readJson($content, $locale),
            Tlang::matches($content) => $this->readTlang($content, $locale),
            default => self::readCsv($content, $locale),
        };

        $texts = $problems = [];
        foreach ($given as $key => $text) {
            try {
                $this->translator->assertFits($locale, (string) $key, $text);
            } catch (TranslationException $e) {
                $problems[] = $e->getMessage();
                continue;
            }
            $missing = \is_array($text) ? \array_diff(PluralRules::categoriesOf($locale), \array_keys($text)) : [];
            if ($missing !== []) {
                $problems[] = "The text \"{$key}\" has no form for: " . \implode(', ', $missing) . '.';
            } elseif ($text !== $this->own($locale, (string) $key)) {
                $texts[(string) $key] = $text;
            }
        }

        return ['texts' => $texts, 'problems' => $problems];
    }

    /**
     * Writes texts to the files of a language. Comments between the texts of a changed PHP file are lost; in `.tlang` they
     * stay.
     *
     * @param array<string, string|array<string, string>> $texts Checked by `read()`
     * @return list<string> Changed files
     */
    public function write(string $locale, array $texts): array
    {
        $locale = $this->target($locale);
        $directory = "{$this->translator->settings->directory}/{$locale}";
        if (!\is_dir($directory) && !\mkdir($directory, 0o775, true) && !\is_dir($directory)) {
            throw new TranslationException("The directory {$directory} cannot be made.");
        }

        $byGroup = [];
        foreach ($texts as $key => $text) {
            [$group, $path] = \explode('.', $key, 2);
            $byGroup[$group][$path] = $text;
        }
        $files = [];
        foreach ($byGroup as $group => $changed) {
            $file = "{$directory}/{$group}." . ($this->extension($locale, $group) ?? $this->extension($this->translator->settings->locale, $group) ?? 'php');
            if (\str_ends_with($file, '.tlang')) {
                self::save($file, Tlang::change(\is_file($file) ? (string) \file_get_contents($file) : '', $changed, $file));
            } else {
                $content = \is_file($file) ? TranslationCatalog::readFile($file) : [];
                foreach ($changed as $path => $text) {
                    $content = self::put($content, \explode('.', (string) $path), $text);
                }
                self::save($file, self::toFile($file, $content));
            }
            $files[] = $file;
        }

        return $files;
    }

    /**
     * @return string|null Null when the language has no file with this group
     */
    private function extension(string $locale, string $group): ?string
    {
        return \array_find(
            TranslationCatalog::EXTENSIONS,
            fn(string $extension): bool => \is_file("{$this->translator->settings->directory}/{$locale}/{$group}.{$extension}"),
        );
    }

    /**
     * @param list<string> $groups
     * @return array<string, string|array<string, string>> Texts in the main language, or in another one that has them
     */
    private function originals(array $groups): array
    {
        $catalog = $this->translator->catalog;
        $texts = [];
        foreach (\array_unique([...$this->translator->chain($this->translator->settings->locale), ...$this->translator->locales()]) as $source) {
            // Texts of the framework are translated only when somebody asks for them.
            foreach ($groups === [] ? \array_diff($catalog->groups($source), ['atom']) : $groups as $group) {
                $texts += $catalog->group($source, $group);
            }
        }
        if ($texts === []) {
            throw new TranslationException('There are no such texts to translate.');
        }

        return $texts;
    }

    /**
     * @return string|array<string, string>|null Text written for this language, also for all its countries together
     */
    private function own(string $locale, string $key): string|array|null
    {
        return $this->translator->catalog->find($locale, $key) ?? $this->translator->catalog->find(Locale::base($locale), $key);
    }

    private function target(string $locale): string
    {
        $locale = Locale::normalize($locale);

        return \in_array($locale, $this->translator->locales(), true)
            ? $locale
            : throw new InvalidArgumentException("The language \"{$locale}\" is not on the list \"locales\" in config/translation.php.");
    }

    /**
     * @param string|array<string, string> $original
     * @param string|array<string, string>|null $translated
     */
    private static function toLines(string $key, string|array $original, string|array|null $translated, string $locale): string
    {
        if (!\is_array($original)) {
            return self::line([$key, '', $original, \is_string($translated) ? $translated : '']);
        }
        $translated = \is_array($translated) ? $translated : [];
        $lines = '';
        foreach (self::forms($original, $translated, $locale) as $form) {
            $lines .= self::line([$key, $form, $original[$form] ?? $original['other'], $translated[$form] ?? '']);
        }

        return $lines;
    }

    /**
     * @param string|array<string, string> $original
     * @param string|array<string, string>|null $translated
     */
    private static function toEntries(string $key, string|array $original, string|array|null $translated, string $locale): string
    {
        if (!\is_array($original)) {
            return "\n# " . Tlang::escape($original) . "\n{$key} = " . Tlang::escape(\is_string($translated) ? $translated : '') . "\n";
        }
        $translated = \is_array($translated) ? $translated : [];
        $lines = "\n";
        foreach (self::forms($original, $translated, $locale) as $form) {
            $lines .= '# ' . Tlang::escape($original[$form] ?? $original['other']) . "\n{$key}.{$form} = " . Tlang::escape($translated[$form] ?? '') . "\n";
        }

        return $lines;
    }

    /**
     * Forms for numbers that the translator should fill in.
     *
     * @param array<string, string> $original
     * @param array<string, string> $translated
     * @return list<string>
     */
    private static function forms(array $original, array $translated, string $locale): array
    {
        $exact = \array_filter(\array_keys($original + $translated), static fn(string $form): bool => \str_starts_with($form, '='));

        return \array_values(\array_unique([...$exact, ...PluralRules::categoriesOf($locale), 'other']));
    }

    /**
     * @param list<string> $cells
     */
    private static function line(array $cells): string
    {
        // A spreadsheet would run a cell that begins with such a character.
        return \implode(';', \array_map(static function (string $cell): string {
            $safe = \preg_match('/^\'*[=+\-@\t\r]/', $cell) === 1 ? "'{$cell}" : $cell;

            return \strpbrk($safe, ";,\"\r\n\t'") === false ? $safe : '"' . \str_replace('"', '""', $safe) . '"';
        }, $cells)) . "\r\n";
    }

    /**
     * @return array<string, string|array<string, string>>
     */
    private static function readCsv(string $content, string $locale): array
    {
        $header = \strtok($content, "\r\n");
        if ($header === false) {
            throw new TranslationException('The file is empty.');
        }
        // A spreadsheet writes commas, semicolons or tabs, depending on the language of the computer.
        $separator = \array_find([';', ',', "\t"], static fn(string $one): bool => \str_contains($header, $one)) ?? ';';
        $stream = \fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new TranslationException('The file cannot be read.');
        }
        \fwrite($stream, $content);
        \rewind($stream);
        $columns = \array_map(static fn(?string $name): string => \trim((string) $name), \fgetcsv($stream, null, $separator, escape: '') ?: []);
        $places = [\array_search('key', $columns, true), \array_search('form', $columns, true), \array_search($locale, $columns, true)];
        if (\in_array(false, $places, true)) {
            throw new TranslationException("The first line must have the columns key, form and {$locale}.");
        }

        $texts = [];
        while (($cells = \fgetcsv($stream, null, $separator, escape: '')) !== false) {
            [$key, $form, $text] = \array_map(static fn(int $place): string => (string) ($cells[$place] ?? ''), $places);
            $key = \trim($key);
            $form = self::unquote(\trim($form));
            if ($key === '' || $text === '') {
                continue;
            }
            $text = \str_replace("\r\n", "\n", self::unquote($text));
            $known = $texts[$key] ?? [];
            if ($form === '') {
                $texts[$key] = $text;
            } elseif (\is_array($known)) {
                $texts[$key] = [...$known, $form => $text];
            } else {
                throw new TranslationException("The text \"{$key}\" is in the file with forms and without them.");
            }
        }
        \fclose($stream);

        return $texts;
    }

    /**
     * @return array<string, string|array<string, string>>
     */
    private function readTlang(string $content, string $locale): array
    {
        if (\preg_match('/^# translation: \S+ > (\S+)/', $content, $found) === 1 && $found[1] !== $locale) {
            throw new TranslationException("The file is not for the language \"{$locale}\".");
        }

        $texts = [];
        foreach (Tlang::entries($content, 'the file') as $key => $text) {
            if ($text === '') {
                continue;
            }
            $key = (string) $key;
            $end = (int) \strrpos($key, '.');
            $form = \substr($key, $end + 1);
            $whole = \substr($key, 0, $end);
            $known = $texts[$whole] ?? [];
            // A text may also be named "other", without being a form.
            if ($end === 0 || !TranslationText::isForm($form) || $this->translator->has($key)) {
                $texts[$key] = $text;
            } elseif (\is_array($known)) {
                $texts[$whole] = [...$known, $form => $text];
            } else {
                throw new TranslationException("The text \"{$whole}\" is in the file with forms and without them.");
            }
        }

        return $texts;
    }

    /**
     * @return array<string, string|array<string, string>>
     */
    private static function readJson(string $content, string $locale): array
    {
        $data = \json_decode($content, true, 8);
        if (!\is_array($data) || !\is_array($data['texts'] ?? null)) {
            throw new TranslationException('The file is not correct JSON made by translation:export.');
        }
        if (($data['to'] ?? null) !== $locale) {
            throw new TranslationException("The file is not for the language \"{$locale}\".");
        }

        $texts = [];
        foreach ($data['texts'] as $key => $row) {
            $text = \is_array($row) ? $row['to'] ?? null : null;
            if ($text === null || $text === '' || $text === []) {
                continue;
            }
            $correct = match (true) {
                \is_string($text) => $text,
                \is_array($text) => TranslationText::forms($text),
                default => null,
            };
            if ($correct === null) {
                throw new TranslationException("The text \"{$key}\" must be a text or forms for numbers.");
            }
            $texts[(string) $key] = $correct;
        }

        return $texts;
    }

    private static function unquote(string $cell): string
    {
        return \preg_match('/^\'+[=+\-@\t\r]/', $cell) === 1 ? \substr($cell, 1) : $cell;
    }

    /**
     * @param array<array-key, mixed> $content
     * @param non-empty-list<string> $path
     * @param string|array<string, string> $text
     * @return array<array-key, mixed>
     */
    private static function put(array $content, array $path, string|array $text): array
    {
        $name = \array_shift($path);
        $inner = $content[$name] ?? [];
        $content[$name] = $path === [] ? $text : self::put(\is_array($inner) ? $inner : [], $path, $text);

        return $content;
    }

    /**
     * @param array<array-key, mixed> $content
     */
    private static function toFile(string $file, array $content): string
    {
        if (\str_ends_with($file, '.json')) {
            return \json_encode($content, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n";
        }
        // Everything before the texts, such as a description of the file, stays.
        $old = \is_file($file) ? \str_replace("\r\n", "\n", (string) \file_get_contents($file)) : '';
        $head = \preg_match('/^(<\?php\n(?:.*?\n)??)return [\[(a]/s', $old, $found) === 1 ? $found[1] : "<?php\n\ndeclare(strict_types=1);\n\n";

        return $head . 'return ' . self::toPhp($content) . ";\n";
    }

    private static function save(string $file, string $written): void
    {
        $temporary = $file . '.' . \bin2hex(\random_bytes(4)) . '.tmp';
        if (\file_put_contents($temporary, $written, \LOCK_EX) !== \strlen($written) || !\rename($temporary, $file)) {
            if (\is_file($temporary)) {
                \unlink($temporary);
            }
            throw new TranslationException("The file {$file} cannot be written.");
        }
        if (\function_exists('opcache_invalidate')) {
            \opcache_invalidate($file, true);
        }
    }

    /**
     * @param array<array-key, mixed> $content
     */
    private static function toPhp(array $content, string $indent = ''): string
    {
        $lines = '';
        foreach ($content as $name => $value) {
            $lines .= "{$indent}    " . \var_export($name, true) . ' => '
                . (\is_array($value) ? self::toPhp($value, $indent . '    ') : \var_export($value, true)) . ",\n";
        }

        return $lines === '' ? '[]' : "[\n{$lines}{$indent}]";
    }
}
