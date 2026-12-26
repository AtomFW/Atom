<?php

declare(strict_types=1);

namespace Atom\Support;

use RuntimeException;

/**
 * Prepared copies of view files, kept in `runtime/cache/views`.
 */
final class ViewCache
{
    /**
     * Returns the file of the copy. It is another one after every change of the view or of the version.
     *
     * @param string ...$version Everything apart from the view that changes the copy
     */
    public static function path(string $viewFile, string $cacheDir, string ...$version): string
    {
        $parts = [...\array_values($version), $viewFile, \filemtime($viewFile), \filesize($viewFile)];

        return $cacheDir . \DIRECTORY_SEPARATOR . \hash('xxh128', \implode("\0", $parts)) . '.php';
    }

    /**
     * Tells whether the copy can be used. One as old as the view may miss a change saved within the same second.
     */
    public static function isFresh(string $target, string $viewFile): bool
    {
        return \is_file($target) && \filemtime($target) > \filemtime($viewFile);
    }

    public static function write(string $target, string $code): void
    {
        $directory = \dirname($target);
        if (!\is_dir($directory) && !\mkdir($directory, 0750, true) && !\is_dir($directory)) {
            throw new RuntimeException("Failed to create view cache directory: {$directory}");
        }

        $temporary = $target . '.' . \bin2hex(\random_bytes(6)) . '.tmp';
        if (\file_put_contents($temporary, $code, \LOCK_EX) === false) {
            throw new RuntimeException("Failed to write view cache file: {$temporary}");
        }

        if (!\rename($temporary, $target)) {
            \unlink($temporary);
            // Another process may have prepared the same view at the same moment.
            if (!\is_file($target)) {
                throw new RuntimeException("Failed to move view cache file into place: {$target}");
            }
        }
    }
}
