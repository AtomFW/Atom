<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Atom;
use RuntimeException;
use SensitiveParameter;

/**
 * Counters shared by all PHP processes of the application, which survive the end of a request.
 *
 * Memory of one process is not enough for security limits: PHP-FPM and Apache answer the next request in another
 * process or start with empty memory. Counters are kept in locked files, so two requests at the same moment never read
 * the same value. Keys are stored only as hashes. Every server of a cluster has its own counters.
 */
final readonly class SharedCounter
{
    private const int MAX_ENTRIES_PER_FILE = 20_000;

    public function __construct(private string $directory)
    {
    }

    /**
     * Counters kept in `runtime/state/<name>` of the project.
     */
    public static function inRuntime(string $name): self
    {
        $root = Atom::$ROOT_DIR !== '' ? Atom::$ROOT_DIR : \dirname(__DIR__, 2);
        $safeName = \preg_replace('/[^a-z0-9_-]/i', '', $name) ?? '';

        return new self(\rtrim($root, '/\\') . '/runtime/state/' . $safeName);
    }

    /**
     * Adds `$by`, which may be negative, and returns the new value. The counter disappears `$ttlSeconds` after its
     * first use.
     */
    public function increment(#[SensitiveParameter] string $key, int $ttlSeconds, int $by = 1, ?int $now = null): int
    {
        $now ??= \time();

        return $this->change($key, $now, static fn(int $value, int $expiresAt): array => [
            \max(0, $value + $by),
            $value === 0 ? $now + \max(1, $ttlSeconds) : $expiresAt,
        ]);
    }

    /**
     * Remembers the key and tells whether it was seen for the first time within `$ttlSeconds`.
     */
    public function addOnce(#[SensitiveParameter] string $key, int $ttlSeconds, ?int $now = null): bool
    {
        return $this->increment($key, $ttlSeconds, now: $now) === 1;
    }

    public function value(#[SensitiveParameter] string $key, ?int $now = null): int
    {
        return $this->change($key, $now ?? \time(), null);
    }

    public function forget(#[SensitiveParameter] string $key, ?int $now = null): void
    {
        $this->change($key, $now ?? \time(), static fn(): array => [0, 0]);
    }

    /**
     * Reads one counter and optionally replaces it, while no other process can use the same file.
     *
     * @param (callable(int, int): array{int, int})|null $change Gets and returns the value and the time it expires
     */
    private function change(#[SensitiveParameter] string $key, int $now, ?callable $change): int
    {
        $id = self::hash($key);
        $handle = $this->open(\substr($id, 0, 2));

        try {
            $entries = self::decode((string) \stream_get_contents($handle), $now);
            [$value, $expiresAt] = $entries[$id] ?? [0, 0];
            if ($change === null) {
                return $value;
            }

            [$value, $expiresAt] = $change($value, $expiresAt);
            unset($entries[$id]);
            if ($value > 0) {
                $entries[$id] = [$value, $expiresAt];
            }
            if (\count($entries) > self::MAX_ENTRIES_PER_FILE) {
                \uasort($entries, static fn(array $a, array $b): int => $b[1] <=> $a[1]);
                $entries = \array_slice($entries, 0, self::MAX_ENTRIES_PER_FILE, true);
            }

            $json = \json_encode((object) $entries, \JSON_THROW_ON_ERROR);
            if (!\rewind($handle) || !\ftruncate($handle, 0) || \fwrite($handle, $json) !== \strlen($json) || !\fflush($handle)) {
                throw new RuntimeException('A shared counter could not be stored in ' . $this->directory . '.');
            }

            return $value;
        } finally {
            \flock($handle, \LOCK_UN);
            \fclose($handle);
        }
    }

    /**
     * @return resource
     */
    private function open(string $name): mixed
    {
        \set_error_handler(static fn(): bool => true);
        try {
            if (!\is_dir($this->directory) && !\mkdir($this->directory, 0750, true) && !\is_dir($this->directory)) {
                throw new RuntimeException('The directory of shared counters could not be created: ' . $this->directory);
            }

            $handle = \fopen($this->directory . '/' . $name . '.json', 'c+b');
        } finally {
            \restore_error_handler();
        }

        if ($handle === false || !\flock($handle, \LOCK_EX)) {
            throw new RuntimeException('Shared counters are not writable: ' . $this->directory);
        }

        return $handle;
    }

    /**
     * @return array<string, array{int, int}> Counters that have not expired yet
     */
    private static function decode(string $json, int $now): array
    {
        $decoded = $json === '' ? [] : \json_decode($json, true);
        $entries = [];
        foreach (\is_array($decoded) ? $decoded : [] as $id => $entry) {
            if (\is_array($entry) && \is_int($entry[0] ?? null) && \is_int($entry[1] ?? null) && $entry[1] > $now) {
                $entries[(string) $id] = [$entry[0], $entry[1]];
            }
        }

        return $entries;
    }

    private static function hash(#[SensitiveParameter] string $key): string
    {
        // The letter keeps PHP from changing an all-digit hash used as an array key into a number.
        return \substr(\hash('sha256', $key), 0, 39) . 'k';
    }
}
