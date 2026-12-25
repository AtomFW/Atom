<?php

declare(strict_types=1);

namespace Atom\Support;

use PhpToken;
use RuntimeException;

/**
 * Prepares view files so that only placeholders written in the file itself are replaced.
 *
 * A finished page also contains text typed by visitors, and such text may look like a placeholder. Every placeholder
 * of the view file is therefore preceded by a random marker, and only marked placeholders are filled in.
 */
final class TemplateCompiler
{
    private static ?string $marker = null;

    /**
     * Returns the text that precedes trusted placeholders. It is random for every process and never sent to a browser.
     */
    public static function marker(): string
    {
        return self::$marker ??= '%' . \bin2hex(\random_bytes(16)) . '%';
    }

    /**
     * Returns the file to include: the view itself, or its prepared copy when the view contains placeholders.
     */
    public static function compile(string $viewFile, string $cacheDir): string
    {
        $modified = \filemtime($viewFile);
        $version = \implode("\0", [$viewFile, $modified, \filesize($viewFile)]);
        $target = $cacheDir . \DIRECTORY_SEPARATOR . \hash('xxh128', $version) . '.php';
        // A copy as old as the view may miss a change saved within the same second.
        if (\is_file($target) && \filemtime($target) > $modified) {
            return $target;
        }

        $source = \file_get_contents($viewFile);
        if ($source === false) {
            throw new RuntimeException("Failed to read view file: {$viewFile}");
        }
        if (!\str_contains($source, '{{') && !\str_contains($source, '{!!')) {
            return $viewFile;
        }

        $hasData = \preg_match(TemplateInterpolator::PLACEHOLDER, \str_replace('{{content}}', '', $source)) === 1;
        $hasContent = \str_contains($source, '{{content}}');
        // Without a writable cache a plain layout still works, because View finds an unmarked {{content}} as well.
        if (!$hasData && (!$hasContent || !self::isWritable($cacheDir))) {
            return $viewFile;
        }

        self::write($target, self::markPlaceholders($source, $viewFile));

        return $target;
    }

    private static function markPlaceholders(string $source, string $viewFile): string
    {
        $marked = '<?=\\' . self::class . '::marker()?>$0';
        $code = '';
        foreach (PhpToken::tokenize($source) as $token) {
            $code .= match ($token->id) {
                \T_INLINE_HTML => \preg_replace(TemplateInterpolator::PLACEHOLDER, $marked, $token->text) ?? $token->text,
                // The copy lies in another directory, but the view must still see its own location.
                \T_DIR => \var_export(\dirname($viewFile), true),
                \T_FILE => \var_export($viewFile, true),
                default => $token->text,
            };
        }

        return $code;
    }

    private static function isWritable(string $directory): bool
    {
        while (!\file_exists($directory) && $directory !== \dirname($directory)) {
            $directory = \dirname($directory);
        }

        return \is_dir($directory) && \is_writable($directory);
    }

    private static function write(string $target, string $code): void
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
