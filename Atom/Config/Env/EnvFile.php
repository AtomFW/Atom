<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use Closure;
use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Parser;
use Dotenv\Parser\Value;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * In-memory `.env` file that can change exactly one variable and be written back atomically.
 *
 * Values are read by phpdotenv, the same parser that loads the application. No message, exception or dump
 * produced here contains a value.
 */
final class EnvFile
{
    private const string LINE_BREAK = '/(\r\n|\n|\r)/';
    private const string BOM = "\xEF\xBB\xBF";

    /**
     * @param list<EnvEntry> $entries
     * @param list<array{line: int, key: string}> $errors Lines phpdotenv cannot read
     */
    private function __construct(
        private readonly string $path,
        #[SensitiveParameter]
        private readonly string $original,
        #[SensitiveParameter]
        private readonly string $content,
        private readonly array $entries,
        private readonly array $errors,
        private readonly bool $consistent,
    ) {
    }

    /**
     * @throws RuntimeException When the file is missing or unreadable
     */
    public static function load(string $path): self
    {
        $content = \is_file($path) ? self::quietly(static fn(): string|false => \file_get_contents($path)) : false;
        if (!\is_string($content)) {
            throw new RuntimeException('The .env file does not exist or cannot be read.');
        }

        return self::parse($path, $content, $content);
    }

    /**
     * @return list<EnvEntry>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @return list<array{line: int, key: string}>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Tells whether phpdotenv reads the whole file and sees the same variables as this class.
     */
    public function isValid(): bool
    {
        return $this->errors === [] && $this->consistent;
    }

    /**
     * Returns the effective definition: phpdotenv uses the last one when a variable is repeated.
     */
    public function find(string $key): ?EnvEntry
    {
        return \array_last($this->findAll($key));
    }

    /**
     * @return list<EnvEntry>
     */
    public function findAll(string $key): array
    {
        return \array_values(\array_filter($this->entries, static fn(EnvEntry $entry): bool => $entry->key === $key));
    }

    /**
     * Returns a copy in which only the given variable differs; missing variables are added at the end.
     *
     * @throws RuntimeException When the change cannot be made without touching anything else
     */
    public function with(string $key, #[SensitiveParameter] string $value): self
    {
        if (!$this->isValid()) {
            throw new RuntimeException('The .env file has lines that cannot be read. Run env:validate and correct them by hand first.');
        }

        $current = $this->findAll($key);
        if (\count($current) > 1) {
            throw new RuntimeException("{$key} is defined more than once in the .env file. Remove the duplicates by hand first.");
        }

        $content = $current === []
            ? $this->appended($key . '=' . self::encode($value))
            : $this->replaced($current[0], $value);

        $changed = self::parse($this->path, $this->original, $content);
        $others = static fn(EnvEntry $entry): bool => $entry->key !== $key;
        $describe = static fn(EnvEntry $entry): array => [$entry->key, $entry->value, $entry->interpolated];
        $untouched = \array_map($describe, \array_values(\array_filter($this->entries, $others)))
            === \array_map($describe, \array_values(\array_filter($changed->entries, $others)));

        if (!$changed->isValid() || !$untouched || \count($changed->findAll($key)) !== 1 || $changed->find($key)?->value !== $value) {
            throw new RuntimeException("{$key} cannot be changed safely in its current form. Edit the line by hand.");
        }

        return $changed;
    }

    /**
     * Atomically replaces the file on disk, keeping its permissions and owner.
     *
     * @throws RuntimeException When the file changed in the meantime or cannot be replaced
     */
    public function save(): void
    {
        $target = \realpath($this->path);
        if ($target === false || !\is_writable($target)) {
            throw new RuntimeException('The .env file is not writable by this process.');
        }

        // Prepared next to the original, because only a rename within one directory is certain to be atomic.
        // The ".cache" suffix keeps a file left over after a crash out of git (see .gitignore).
        $temporary = \dirname($target) . \DIRECTORY_SEPARATOR . '.env.' . \bin2hex(\random_bytes(8)) . '.cache';

        try {
            if (!self::quietly(fn(): bool => $this->writeTemporary($temporary, $target))) {
                throw new RuntimeException('The new .env file cannot get the same owner and permissions; nothing was changed.');
            }
            if (self::quietly(static fn(): string|false => \file_get_contents($target)) !== $this->original) {
                throw new RuntimeException('The .env file was changed by someone else in the meantime; nothing was changed. Try again.');
            }
            if (!self::quietly(static fn(): bool => \rename($temporary, $target))) {
                throw new RuntimeException('The .env file could not be replaced; nothing was changed.');
            }
        } finally {
            if (\is_file($temporary)) {
                \unlink($temporary);
            }
            \clearstatcache(true, $target);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['content' => '[hidden]', 'variables' => \count($this->entries), 'valid' => $this->isValid()];
    }

    private static function parse(string $path, #[SensitiveParameter] string $original, #[SensitiveParameter] string $content): self
    {
        $text = \str_starts_with($content, self::BOM) ? \substr($content, \strlen(self::BOM)) : $content;
        $lines = \preg_split(self::LINE_BREAK, $text);
        $lines = $lines !== false ? $lines : [];
        $entries = [];
        $errors = [];

        for ($i = 0, $count = \count($lines); $i < $count; $i++) {
            $line = $i + 1;
            $chunk = $lines[$i];
            if (self::opensMultiline($chunk)) {
                do {
                    $i++;
                    $chunk .= "\n" . ($lines[$i] ?? '');
                } while ($i < $count && self::countQuotes($lines[$i]) === 0);
            }

            try {
                foreach (new Parser()->parse($chunk) as $entry) {
                    $entries[] = self::toEntry($entry, $line, $i + 1 > $line);
                }
            } catch (InvalidFileException) {
                // The original message quotes the value, so only the place is kept.
                $name = \preg_match('/^\s*(?:export\s+)?([A-Za-z0-9_.]+)\s*=/', $chunk, $match) === 1 ? $match[1] : '';
                $errors[] = ['line' => $line, 'key' => $name];
            }
        }

        return new self($path, $original, $content, $entries, $errors, self::matchesParser($text, $entries));
    }

    /**
     * Confirms that splitting the file into lines gave exactly what phpdotenv reads from the whole file.
     *
     * @param list<EnvEntry> $entries
     */
    private static function matchesParser(#[SensitiveParameter] string $text, array $entries): bool
    {
        if (!\mb_check_encoding($text, 'UTF-8')) {
            return false;
        }

        try {
            $reference = \array_map(static fn(Entry $entry): EnvEntry => self::toEntry($entry, 0, false), new Parser()->parse($text));
        } catch (InvalidFileException) {
            return false;
        }

        $describe = static fn(EnvEntry $entry): array => [$entry->key, $entry->value];

        return \array_map($describe, \array_values($reference)) === \array_map($describe, $entries);
    }

    private static function toEntry(Entry $entry, int $line, bool $multiline): EnvEntry
    {
        /** @var Value $value */
        $value = $entry->getValue()->getOrElse(Value::blank());
        $text = $value->getChars();

        return new EnvEntry(
            key: $entry->getName(),
            value: $text,
            line: $line,
            interpolated: \array_any(
                $value->getVars(),
                static fn(int $position): bool => \preg_match('/\A\$\{[a-zA-Z0-9_.]+\}/', \mb_substr($text, $position)) === 1,
            ),
            multiline: $multiline,
        );
    }

    /**
     * Mirrors phpdotenv: a value opened with `="` and not closed in the same line continues below.
     */
    private static function opensMultiline(#[SensitiveParameter] string $line): bool
    {
        $start = \strpos($line, '="');
        $comment = \strpos($line, '#');

        return $start !== false && ($comment === false || $comment > $start) && self::countQuotes($line) < 2;
    }

    private static function countQuotes(#[SensitiveParameter] string $line): int
    {
        return (int) \preg_match_all('/(?<!\\\\)"/', \str_replace('\\\\', '', $line));
    }

    private function replaced(EnvEntry $entry, #[SensitiveParameter] string $value): string
    {
        $parts = \preg_split(self::LINE_BREAK, $this->content, -1, \PREG_SPLIT_DELIM_CAPTURE);
        $index = ($entry->line - 1) * 2;
        $pattern = '/^((?:\xEF\xBB\xBF)?\s*(?:export\s+)?(["\']?)' . \preg_quote($entry->key, '/') . '\2\s*=\s*)'
            . '("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^\s#"\']*)(\s*(?:#.*)?)$/';

        if ($entry->multiline || $parts === false || \preg_match($pattern, $parts[$index] ?? '', $match) !== 1) {
            throw new RuntimeException("{$entry->key} cannot be changed safely in its current form. Edit the line by hand.");
        }

        $tail = \str_starts_with($match[4], '#') ? ' ' . $match[4] : $match[4];
        $parts[$index] = $match[1] . self::encode($value) . $tail;

        return \implode('', $parts);
    }

    private function appended(#[SensitiveParameter] string $line): string
    {
        $lineBreak = \preg_match(self::LINE_BREAK, $this->content, $match) === 1 ? $match[1] : "\n";
        $end = \strlen(\rtrim($this->content));
        $rest = \substr($this->content, $end);

        return \substr($this->content, 0, $end) . ($end > 0 ? $lineBreak : '') . $line . ($rest !== '' ? $rest : $lineBreak);
    }

    /**
     * Writes a value so that phpdotenv reads back the same text: plain when harmless, otherwise quoted.
     */
    private static function encode(#[SensitiveParameter] string $value): string
    {
        if (\preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('The value contains a line break or a control character.');
        }

        return match (true) {
            \preg_match('~^[A-Za-z0-9_./:,@%+-]*$~', $value) === 1 => $value,
            !\str_contains($value, "'") => "'" . $value . "'",
            default => '"' . \addcslashes($value, '\\"$') . '"',
        };
    }

    /**
     * Prepares the replacement next to the original: private from the first byte, then given the original permissions.
     */
    private function writeTemporary(string $temporary, string $target): bool
    {
        $handle = \fopen($temporary, 'xb');
        if ($handle === false) {
            return false;
        }

        try {
            $written = \chmod($temporary, 0600)
                && \fwrite($handle, $this->content) === \strlen($this->content)
                && \fflush($handle)
                && \fsync($handle);
        } finally {
            \fclose($handle);
        }

        \clearstatcache(true, $temporary);
        $sameOwner = \PHP_OS_FAMILY === 'Windows'
            || ((\fileowner($temporary) === \fileowner($target) || \chown($temporary, (int) \fileowner($target)))
                && (\filegroup($temporary) === \filegroup($target) || \chgrp($temporary, (int) \filegroup($target))));

        return $written && $sameOwner && \chmod($temporary, (int) \fileperms($target) & 0777);
    }

    /**
     * Runs a file operation without emitting PHP warnings, which would reveal paths and break JSON output.
     *
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private static function quietly(Closure $operation): mixed
    {
        \set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }
}
