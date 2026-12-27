<?php

declare(strict_types=1);

namespace Atom\Terminal;

use Atom\Runner\RunnerSource;
use Atom\View;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Files of views in `resources/Views` for the commands `view:*`.
 */
final readonly class ViewFiles
{
    public function __construct(private string $projectRoot)
    {
    }

    /**
     * Turns `shop.cart` into `shop/cart` and refuses names that could lead outside the directory of views.
     */
    public static function name(string $written): string
    {
        $name = \str_replace(['\\', '.'], '/', (string) \preg_replace('/(?:\.runner)?\.php$/', '', $written));
        if (\preg_match('~^[\w\-]+(?:/[\w\-]+)*$~', $name) !== 1) {
            throw new InvalidArgumentException("\"{$written}\" is not a correct name of a view. Write it as shop/cart or shop.cart, with letters, digits, - and _.");
        }

        return $name;
    }

    /**
     * Path of a view inside the project, for messages.
     */
    public static function label(string $name, bool $isTemplate = true): string
    {
        return "resources/Views/{$name}" . ($isTemplate ? View::RUNNER_EXTENSION : '.php');
    }

    public function path(string $name, bool $isTemplate = true): string
    {
        return $this->projectRoot . '/' . self::label($name, $isTemplate);
    }

    public function isTemplate(string $name): bool
    {
        return \is_file($this->path($name));
    }

    public function exists(string $name): bool
    {
        return $this->isTemplate($name) || \is_file($this->path($name, false));
    }

    /**
     * Reads a template that is going to be shown or changed.
     */
    public function read(string $name): RunnerSource
    {
        if (!$this->isTemplate($name)) {
            throw new InvalidArgumentException($this->exists($name)
                ? self::label($name, false) . ' is a plain PHP file. This command works with templates *' . View::RUNNER_EXTENSION . '.'
                : 'There is no template ' . self::label($name) . '.');
        }

        return new RunnerSource((string) \file_get_contents($this->path($name)));
    }

    /**
     * Writes the whole file or nothing, so a page shown at this moment never gets half of it.
     */
    public function write(string $name, string $text): void
    {
        $file = $this->path($name);
        $directory = \dirname($file);
        if (!\is_dir($directory) && !@\mkdir($directory, 0775, true) && !\is_dir($directory)) {
            throw new RuntimeException("The directory {$directory} cannot be created.");
        }
        $temporary = $file . '.' . \bin2hex(\random_bytes(4)) . '.tmp';
        if (@\file_put_contents($temporary, $text) !== \strlen($text) || !@\rename($temporary, $file)) {
            @\unlink($temporary);
            throw new RuntimeException("The file {$file} cannot be written.");
        }
    }

    /**
     * @return list<string> Names of all views, or only of templates
     */
    public function all(bool $onlyTemplates = false): array
    {
        $directory = $this->projectRoot . '/resources/Views';
        if (!\is_dir($directory)) {
            return [];
        }

        $names = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $path = \str_replace('\\', '/', \substr($file->getPathname(), \strlen($directory) + 1));
            if (\str_ends_with($path, View::RUNNER_EXTENSION)) {
                $names[] = \substr($path, 0, -\strlen(View::RUNNER_EXTENSION));
            } elseif (!$onlyTemplates && \str_ends_with($path, '.php')) {
                $names[] = \substr($path, 0, -4);
            }
        }
        $names = \array_values(\array_unique($names));
        \sort($names);

        return $names;
    }
}
