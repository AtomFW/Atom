<?php

declare(strict_types=1);

namespace Atom\Log;

/**
 * One log file. It may stay open between entries, because opening a file takes much longer than writing a line; on
 * Windows the folder of an open file cannot be removed.
 *
 * A file that reached the size limit is continued in the next part (`name.2.log`, `name.3.log`...). When a new file is
 * started, the oldest log files of the folder above the limit are removed. Only files named by `T4LOG` with a date
 * (`26_12_2026_8.6.0.log`) and with the same extension are counted and removed.
 */
final class LogFile
{
    private const string DATED_NAME = '/^\d{2}_\d{2}_\d{4}[\w.\-]*$/';

    /** @var resource|null */
    private $handle = null;
    private string $currentPath;

    /**
     * @param int $maxBytes Size after which the next part is started, 0 means no limit
     * @param int $maxFiles Number of files kept in the folder, 0 keeps all of them
     */
    public function __construct(
        private readonly string $path,
        private readonly int $maxBytes = 0,
        private readonly int $maxFiles = 0,
        private readonly bool $staysOpen = true,
    ) {
        $this->currentPath = $path;
    }

    /**
     * Path of the part that is written now.
     */
    public function path(): string
    {
        return $this->currentPath;
    }

    public function append(string $line): bool
    {
        if ($this->handle !== null && $this->mustReopen()) {
            $this->close();
        }

        $handle = $this->handle ??= $this->open();
        if ($handle === null) {
            return false;
        }

        // Many processes write to the same file; the lock keeps long entries in one piece.
        $isLocked = \flock($handle, \LOCK_EX);
        $written = \fwrite($handle, $line);
        if ($isLocked) {
            \flock($handle, \LOCK_UN);
        }
        if (!$this->staysOpen) {
            $this->close();
        }

        return $written === \strlen($line);
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            \fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * True when somebody removed the file or it is full.
     */
    private function mustReopen(): bool
    {
        $state = $this->handle !== null ? \fstat($this->handle) : false;

        return $state === false
            || $state['nlink'] === 0
            || ($this->maxBytes > 0 && $state['size'] >= $this->maxBytes);
    }

    /**
     * @return resource|null
     */
    private function open()
    {
        $directory = \dirname($this->path);
        if (!\is_dir($directory) && !@\mkdir($directory, 0750, true) && !\is_dir($directory)) {
            return null;
        }

        $this->currentPath = $this->findPart();
        $isNew = !\is_file($this->currentPath);
        $handle = @\fopen($this->currentPath, 'ab');
        if ($handle === false) {
            return null;
        }
        if ($isNew) {
            $this->removeOldFiles($directory);
        }

        return $handle;
    }

    private function findPart(): string
    {
        \clearstatcache(true, $this->path);
        if ($this->maxBytes <= 0 || !\is_file($this->path)) {
            return $this->path;
        }
        if (\filesize($this->path) < $this->maxBytes) {
            return $this->path;
        }

        $extension = \pathinfo($this->path, \PATHINFO_EXTENSION);
        $base = \substr($this->path, 0, -\strlen($extension) - 1);
        $last = 1;
        $prefixLength = \strlen(\basename($base)) + 1;
        foreach (\scandir(\dirname($this->path)) ?: [] as $name) {
            if (\str_starts_with($name, \basename($base) . '.') && \str_ends_with($name, '.' . $extension)) {
                $number = \substr($name, $prefixLength, -\strlen($extension) - 1);
                $last = \ctype_digit($number) ? \max($last, (int) $number) : $last;
            }
        }

        $part = $last === 1 ? $this->path : "{$base}.{$last}.{$extension}";
        \clearstatcache(true, $part);

        return \filesize($part) < $this->maxBytes ? $part : $base . '.' . ($last + 1) . '.' . $extension;
    }

    private function removeOldFiles(string $directory): void
    {
        if ($this->maxFiles <= 0) {
            return;
        }

        $extension = '.' . \pathinfo($this->path, \PATHINFO_EXTENSION);
        $files = [];
        foreach (\scandir($directory) ?: [] as $name) {
            $path = $directory . \DIRECTORY_SEPARATOR . $name;
            if (
                \str_ends_with($name, $extension)
                && \preg_match(self::DATED_NAME, $name) === 1
                && $name !== \basename($this->currentPath)
                && \is_file($path)
            ) {
                $files[$path] = (int) @\filemtime($path);
            }
        }

        \arsort($files);
        foreach (\array_slice(\array_keys($files), $this->maxFiles - 1) as $path) {
            // Another process may have removed it a moment ago.
            @\unlink($path);
        }
    }
}
