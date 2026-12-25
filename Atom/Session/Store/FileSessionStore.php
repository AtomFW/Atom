<?php

declare(strict_types=1);

namespace Atom\Session\Store;

use Override;
use RuntimeException;

/**
 * Stores every session in a separate file, which is locked for the time of a change.
 */
final readonly class FileSessionStore implements SessionStoreInterface
{
    private const string FILE_PREFIX = 'sess_';

    private string $directory;

    /**
     * @param int $cleanupDivisor Expired sessions are removed on average once per this many writes
     */
    public function __construct(string $directory, private int $cleanupDivisor = 200)
    {
        $this->directory = \rtrim($directory, '/\\');
    }

    #[Override]
    public function read(string $key): ?StoredSessionData
    {
        $file = $this->fileOf($key);
        if (!\is_file($file)) {
            return null;
        }

        $handle = $this->open($file, 'rb');
        if ($handle === null) {
            return null;
        }

        try {
            \flock($handle, \LOCK_SH);
            return StoredSessionData::decode((string) \stream_get_contents($handle));
        } finally {
            \fclose($handle);
        }
    }

    #[Override]
    public function write(string $key, array $changed, array $removed, int $ttlSeconds): bool
    {
        $this->ensureDirectory();
        $file = $this->fileOf($key);
        $isNew = !\is_file($file);
        $handle = $this->open($file, 'c+b');
        if ($handle === null) {
            return false;
        }

        try {
            if (!\flock($handle, \LOCK_EX)) {
                return false;
            }

            $current = StoredSessionData::decode((string) \stream_get_contents($handle));
            $payload = StoredSessionData::merge($current, $changed, $removed, $ttlSeconds)->encode();
            \rewind($handle);
            $saved = \ftruncate($handle, 0) && \fwrite($handle, $payload) === \strlen($payload) && \fflush($handle);
        } finally {
            \fclose($handle);
        }

        if ($isNew) {
            \chmod($file, 0600);
        }
        if (\random_int(1, \max(1, $this->cleanupDivisor)) === 1) {
            $this->removeExpired();
        }

        return $saved;
    }

    #[Override]
    public function delete(string $key): void
    {
        $this->unlinkQuietly($this->fileOf($key));
    }

    /**
     * Removes files of sessions that expired and returns how many were removed.
     */
    public function removeExpired(): int
    {
        $files = \glob($this->directory . \DIRECTORY_SEPARATOR . self::FILE_PREFIX . '*');
        $removed = 0;
        foreach ($files !== false ? $files : [] as $file) {
            $key = \substr(\basename($file), \strlen(self::FILE_PREFIX));
            if ($this->read($key) === null && $this->unlinkQuietly($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function fileOf(string $key): string
    {
        $safeKey = \preg_replace('/[^a-zA-Z0-9]/', '', $key) ?? '';
        if ($safeKey === '') {
            throw new RuntimeException('Session storage key is empty.');
        }

        return $this->directory . \DIRECTORY_SEPARATOR . self::FILE_PREFIX . $safeKey;
    }

    private function ensureDirectory(): void
    {
        if (!\is_dir($this->directory) && !\mkdir($this->directory, 0700, true) && !\is_dir($this->directory)) {
            throw new RuntimeException("Unable to create the session directory: {$this->directory}");
        }
    }

    /**
     * @return resource|null
     */
    private function open(string $file, string $mode): mixed
    {
        \set_error_handler(static fn(): bool => true);
        try {
            $handle = \fopen($file, $mode);
        } finally {
            \restore_error_handler();
        }

        return \is_resource($handle) ? $handle : null;
    }

    private function unlinkQuietly(string $file): bool
    {
        if (!\is_file($file)) {
            return false;
        }

        \set_error_handler(static fn(): bool => true);
        try {
            return \unlink($file);
        } finally {
            \restore_error_handler();
        }
    }
}
