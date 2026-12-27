<?php

declare(strict_types=1);

namespace Atom\Modules\Translation;

use Atom\Support\ShortText;

/**
 * Format `.tlang`: `key = text`, one under another or in one line with `||` between them. Both ways can be mixed.
 *
 *     # A comment is a whole line
 *     title = Koszyk
 *     items.one = {count} rzecz || items.other = {count} rzeczy || items.=0 = Koszyk jest pusty
 *
 * Levels are made with dots. Spaces around a key and around a text do not count. In a text `\n` is a new line, `\t` a tab,
 * `\s` a space at the beginning or at the end, `\|` the character |, and `\\` the character \.
 */
final class Tlang
{
    public const string SEPARATOR = '||';

    /** Space, key, `=` and the text. The ending `.=0` is a form for exactly this number. */
    private const string ENTRY = '/^([ \t]*)([A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\.=\d{1,9})?)([ \t]*=[ \t]*)(.*)$/Ds';

    private const string BOM = "\u{FEFF}";
    private const array ESCAPES = ['n' => "\n", 'r' => "\r", 't' => "\t", 's' => ' ', '|' => '|', '\\' => '\\'];

    /**
     * Tells whether the content looks like this format: it begins with a comment or with `key =`.
     */
    public static function matches(string $content): bool
    {
        $line = \ltrim((string) \strtok(self::withoutBom($content), "\r\n"), " \t");

        return \str_starts_with($line, '#') || \preg_match(self::ENTRY, $line) === 1;
    }

    /**
     * @param string $name Name of the file, for messages about mistakes
     * @return array<array-key, string> Keys with dots => texts, in the order of the file
     * @throws TranslationException When a line is wrong or a key is written twice
     */
    public static function entries(string $content, string $name): array
    {
        $texts = [];
        foreach (self::lines($content, $name) as $number => $parts) {
            if (self::isComment($parts)) {
                continue;
            }
            $where = "{$name}, line " . ($number + 1);
            foreach ($parts as $part) {
                if (\trim($part, " \t") === '') {
                    continue;
                }
                if (\preg_match(self::ENTRY, $part, $found) !== 1) {
                    throw new TranslationException("Wrong entry in {$where}: \"" . ShortText::of(\trim($part), 60) . '". Write key = text.');
                }
                if (isset($texts[$found[2]])) {
                    throw new TranslationException("The key \"{$found[2]}\" is written again in {$where}.");
                }
                $texts[$found[2]] = self::unescape(\rtrim($found[4], " \t"), $where);
            }
        }

        return $texts;
    }

    /**
     * @return array<array-key, mixed> The same as from a file `.php`: levels are arrays
     * @throws TranslationException
     */
    public static function read(string $content, string $name): array
    {
        $entries = self::entries($content, $name);
        $texts = [];
        foreach ($entries as $key => $text) {
            $path = '';
            $parts = \explode('.', (string) $key);
            foreach ($parts as $part) {
                if ($path !== '' && isset($entries[$path])) {
                    throw new TranslationException("In {$name} the key \"{$path}\" is a text, so it cannot have \"{$key}\" inside.");
                }
                $path .= ($path === '' ? '' : '.') . $part;
            }
            self::insert($texts, $parts, $text);
        }

        return $texts;
    }

    /**
     * @param array<array-key, mixed> $texts
     * @param non-empty-list<string> $path
     */
    private static function insert(array &$texts, array $path, string $text): void
    {
        $name = \array_shift($path);
        if ($path === []) {
            $texts[$name] = $text;

            return;
        }
        if (!\is_array($texts[$name] ?? null)) {
            $texts[$name] = [];
        }
        self::insert($texts[$name], $path, $text);
    }

    /**
     * Changes or adds texts. Comments, the order and the way of writing (lines or `||`) stay.
     *
     * @param array<array-key, string|array<string, string>> $texts Keys with dots => a text or forms for numbers
     * @throws TranslationException When the content is wrong
     */
    public static function change(string $content, array $texts, string $name): string
    {
        $lines = self::lines($content, $name);
        while ($lines !== [] && \trim(\implode('', \array_last($lines))) === '') {
            \array_pop($lines);
        }
        foreach ($texts as $key => $text) {
            $new = [];
            foreach (\is_array($text) ? $text : ['' => $text] as $form => $value) {
                $new[$form === '' ? (string) $key : "{$key}.{$form}"] = $value;
            }
            $lines = self::put($lines, (string) $key, $new);
        }

        $end = \str_contains($content, "\r\n") ? "\r\n" : "\n";
        $written = \implode('', \array_map(static fn(array $parts): string => \implode(self::SEPARATOR, $parts) . $end, $lines));
        self::read($written, $name);

        return $written;
    }

    /**
     * Writes a text so that it takes one line and is read back exactly the same.
     */
    public static function escape(string $text): string
    {
        $text = \strtr($text, ['\\' => '\\\\', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']);
        if (\str_contains($text, self::SEPARATOR) || \str_starts_with($text, '|') || \str_ends_with($text, '|')) {
            $text = \str_replace('|', '\\|', $text);
        }

        return (string) \preg_replace('/^ | $/D', '\\s', $text);
    }

    /**
     * @param list<non-empty-list<string>> $lines
     * @param array<array-key, string> $new Everything that the key should have now
     * @return list<non-empty-list<string>>
     */
    private static function put(array $lines, string $key, array $new): array
    {
        $result = [];
        $place = null;
        foreach ($lines as $parts) {
            $kept = [];
            $isFound = false;
            foreach (self::isComment($parts) ? [] : $parts as $part) {
                if (\preg_match(self::ENTRY, $part, $found) !== 1 || !\str_starts_with("{$found[2]}.", "{$key}.")) {
                    $kept[] = $part;
                    continue;
                }
                $isFound = true;
                if (isset($new[$found[2]])) {
                    $equals = \str_starts_with($found[3], ' ') ? \rtrim($found[3]) . ' ' : $found[3];
                    $kept[] = $found[1] . $found[2] . $equals . self::escape($new[$found[2]])
                        . \substr($found[4], \strlen(\rtrim($found[4], " \t")));
                    unset($new[$found[2]]);
                }
            }
            if (!$isFound) {
                $result[] = $parts;
            } elseif ($kept !== []) {
                $result[] = $kept;
            }
            $place = $isFound ? \count($result) - 1 : $place;
        }
        if ($new === []) {
            return $result;
        }

        $added = \array_map(static fn(int|string $name, string $text): string => "{$name} = " . self::escape($text), \array_keys($new), $new);
        $place ??= \count($result) - 1;
        $neighbour = $result[$place] ?? [];
        if (\count($neighbour) > 1) {
            // Texts are in one line here, so the new ones go there too.
            $line = \rtrim(\implode(self::SEPARATOR, $neighbour), " \t|");
            $result[$place] = self::split($line . ' || ' . \implode(' || ', $added));
        } else {
            \array_splice($result, $place + 1, 0, \array_map(static fn(string $entry): array => [$entry], $added));
        }

        return $result;
    }

    /**
     * @return list<non-empty-list<string>> Lines with their entries; a comment and an empty line have one part
     */
    private static function lines(string $content, string $name): array
    {
        $content = self::withoutBom($content);
        if (!\mb_check_encoding($content, 'UTF-8')) {
            throw new TranslationException("The file {$name} must be in UTF-8.");
        }

        return \array_map(
            static fn(string $line): array => self::isComment([$line]) ? [$line] : self::split($line),
            \explode("\n", \str_replace(["\r\n", "\r"], "\n", $content)),
        );
    }

    /**
     * @return non-empty-list<string>
     */
    private static function split(string $line): array
    {
        // A character after \ belongs to the text, so \|\| does not separate.
        \preg_match_all('/(?:[^\\\\|]++|\\\\.?|\|(?!\|))++|\|\|/s', $line, $found);
        $parts = [''];
        foreach ($found[0] as $piece) {
            if ($piece === self::SEPARATOR) {
                $parts[] = '';
            } else {
                $parts[\count($parts) - 1] .= $piece;
            }
        }

        return $parts;
    }

    /**
     * @param list<string> $parts
     */
    private static function isComment(array $parts): bool
    {
        return \count($parts) === 1 && \str_starts_with(\ltrim($parts[0], " \t"), '#');
    }

    private static function unescape(string $text, string $where): string
    {
        return (string) \preg_replace_callback(
            '/\\\\(.?)/su',
            static fn(array $found): string => self::ESCAPES[$found[1]] ?? throw new TranslationException(
                "Unknown \"{$found[0]}\" in {$where}. Use \\n, \\t, \\s or \\|, and write \\\\ for one \\.",
            ),
            $text,
        );
    }

    private static function withoutBom(string $content): string
    {
        return \str_starts_with($content, self::BOM) ? \substr($content, \strlen(self::BOM)) : $content;
    }
}
