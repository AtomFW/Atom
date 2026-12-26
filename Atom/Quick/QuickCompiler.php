<?php

declare(strict_types=1);

namespace Atom\Quick;

use PhpToken;
use RuntimeException;

/**
 * Prepares view files so that only placeholders written in the file itself are replaced.
 *
 * A finished page also contains text typed by visitors, and such text may look like a placeholder. Every placeholder
 * of the view file is therefore preceded by a random marker, and only marked placeholders are filled in.
 */
final class QuickCompiler
{
    /** Raise it when prepared copies of views change, so that old ones are not used. */
    private const string FORMAT = '2';

    /** The place for the view in a layout. */
    private const string CONTENT = '\{\{\s*content\s*\}\}';

    private static ?string $marker = null;

    /**
     * Returns the text that precedes trusted placeholders. It is random for every process and never sent to a browser.
     */
    public static function marker(): string
    {
        return self::$marker ??= '%' . \bin2hex(\random_bytes(16)) . '%';
    }

    /**
     * Splits a rendered layout at every place for the view, `{{content}}`.
     *
     * @return non-empty-list<string>
     */
    public static function splitLayout(string $html): array
    {
        $parts = \preg_split('/' . self::marker() . self::CONTENT . '/', $html) ?: [$html];

        // Without a writable cache a plain layout is used directly, so its place has no marker.
        return isset($parts[1]) ? $parts : (\preg_split('/' . self::CONTENT . '/', $html) ?: [$html]);
    }

    /**
     * Returns the file to include: the view itself, or its prepared copy when the view contains placeholders.
     */
    public static function compile(string $viewFile, string $cacheDir): string
    {
        $modified = \filemtime($viewFile);
        $version = \implode("\0", [self::class, self::FORMAT, $viewFile, $modified, \filesize($viewFile)]);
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

        $withoutContent = \preg_replace('/' . self::CONTENT . '/', '', $source, -1, $contentCount) ?? $source;
        $hasData = \preg_match(Quick::PLACEHOLDER, $withoutContent) === 1;
        $hasContent = $contentCount > 0;
        // Without a writable cache a plain layout still works, because an unmarked {{content}} is found as well.
        if (!$hasData && (!$hasContent || !self::isWritable($cacheDir))) {
            return $viewFile;
        }

        self::write($target, self::markPlaceholders($source, $viewFile));

        return $target;
    }

    /**
     * Puts the marker before every placeholder of a text and checks that the values will be safe there.
     *
     * @param QuickContext|null $context Null for plain text, which needs no check
     * @param string $marker The marker, or code that prints it
     * @param int $line Line of the file in which the text starts
     * @throws QuickException When a placeholder stands in a place that needs another prefix
     */
    public static function mark(string $text, ?QuickContext $context, string $marker, string $file = '', int $line = 1): string
    {
        $marked = '';
        $end = 0;
        \preg_match_all(Quick::PLACEHOLDER, $text, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        foreach ($all as $found) {
            [$placeholder, $start] = $found[0];
            $before = \substr($text, $end, $start - $end);
            $context?->read($before);
            $marked .= $before;
            $end = $start + \strlen($placeholder);
            if ($found[1][0] === '@') {
                // It gets no marker, so it reaches the browser as {{key}}.
                $marked .= \substr($placeholder, 1);
            } else {
                [$prefix, $key] = Quick::splitPrefix($found[2][0]);
                $isChecked = $context !== null && $found[2][0] !== '' && $key !== 'content';
                $problem = $isChecked ? $context->problem($prefix, $key) : null;
                if ($problem !== null) {
                    $error = QuickException::because($placeholder, $problem);
                    throw $file === '' ? $error : $error->inFile($file, $line + \substr_count($text, "\n", 0, $start));
                }
                $isEscapedScript = $isChecked && $prefix === 'js' && $context->isInAttribute();
                $marked .= $marker . ($isEscapedScript ? Quick::ATTRIBUTE_FLAG : '') . $placeholder;
            }
            $context?->insertValue();
        }

        $rest = \substr($text, $end);
        $context?->read($rest);

        return $marked . $rest;
    }

    private static function markPlaceholders(string $source, string $viewFile): string
    {
        $marker = '<?=\\' . self::class . '::marker()?>';
        $context = new QuickContext();
        $code = '';
        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->id === \T_OPEN_TAG_WITH_ECHO) {
                $context->insertValue();
            }
            $code .= match ($token->id) {
                \T_INLINE_HTML => self::mark($token->text, $context, $marker, $viewFile, $token->line),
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
