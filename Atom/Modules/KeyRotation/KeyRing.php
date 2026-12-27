<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;
use Dotenv\Parser\Value;

/**
 * Current keys from `.env`, also in a process that works for many days, such as OpenSwoole or a worker of the queue.
 *
 * The file is read again as soon as it changes, so no restart is needed after the keys are changed.
 */
final class KeyRing
{
    /** Added to the name of a variable: the next key before the change and the previous one just after it. */
    public const string ALTERNATE = '_ALT';

    private string $version = '';

    /** @var array<string, string> Lines of the file by the name of the variable */
    private array $lines = [];

    /** @var array<string, string> */
    private array $values = [];

    public function __construct(private readonly string $file)
    {
    }

    public static function ofProject(string $root): self
    {
        return new self(\rtrim($root, '/\\') . \DIRECTORY_SEPARATOR . '.env');
    }

    /**
     * A variable set by the system wins over the file, like in the whole application.
     */
    public function value(string $name): string
    {
        $process = \getenv($name);
        if ($process !== false) {
            return $process;
        }

        $this->refresh();

        return $this->values[$name] ??= isset($this->lines[$name]) ? self::parse($this->lines[$name]) : '';
    }

    /**
     * Keys accepted from other applications. The first one is the current key, used to sign and encrypt.
     *
     * @return list<string>
     */
    public function accepted(string $name): array
    {
        return \array_values(\array_unique(\array_filter(
            [$this->value($name), $this->value($name . self::ALTERNATE)],
            static fn(string $key): bool => $key !== '',
        )));
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['file' => $this->file, 'values' => '[hidden]'];
    }

    private function refresh(): void
    {
        \set_error_handler(static fn(): bool => true);
        try {
            \clearstatcache(true, $this->file);
            $stat = \stat($this->file);
            $version = $stat !== false ? "{$stat['ino']}:{$stat['mtime']}:{$stat['size']}" : '';
            if ($version === '' || $version === $this->version) {
                return;
            }
            $content = \file_get_contents($this->file);
        } finally {
            \restore_error_handler();
        }
        if ($content === false || $content === '') {
            return;
        }

        \preg_match_all('/^(?:\xEF\xBB\xBF)?\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=.*$/m', $content, $matches, \PREG_SET_ORDER);
        $this->version = $version;
        $this->values = [];
        $this->lines = \array_column($matches, 0, 1);
    }

    private static function parse(string $line): string
    {
        try {
            $entry = new Parser()->parse(\trim($line))[0] ?? null;
        } catch (InvalidFileException) {
            return '';
        }

        /** @var Value|null $value */
        $value = $entry?->getValue()->getOrElse(Value::blank());

        return $value?->getChars() ?? '';
    }
}
