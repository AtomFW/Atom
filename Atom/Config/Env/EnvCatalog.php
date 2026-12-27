<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use FilesystemIterator;
use PhpToken;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Index of every environment variable read by the PHP code of this installation.
 *
 * Files are only tokenized, never executed, so the index is available even when `.env` is broken
 * and always describes the Atom version that is actually installed.
 */
final class EnvCatalog
{
    /** @var list<string> */
    private const array SOURCE_DIRECTORIES = ['config', 'Atom', 'app', 'public', 'resources', 'routes', 'src'];

    /** @var list<string> */
    private const array SKIPPED_DIRECTORIES = ['tests', 'vendor', 'node_modules', 'runtime', 'storage'];

    /** @var array<string, EnvDefinition>|null */
    private ?array $definitions = null;

    public function __construct(
        private readonly string $projectRoot,
    ) {
    }

    /**
     * @return array<string, EnvDefinition>
     */
    public function all(): array
    {
        return $this->definitions ??= $this->build();
    }

    public function find(string $key): ?EnvDefinition
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * Returns existing variable names closest to a misspelled one.
     *
     * @return list<string>
     */
    public function suggest(string $key, int $limit = 3): array
    {
        $needle = \strtoupper(\substr($key, 0, 100));
        $threshold = \max(2, \intdiv(\strlen($needle), 5));

        $scored = [];
        foreach (\array_keys($this->all()) as $known) {
            $distance = \levenshtein($needle, $known);
            if ($distance <= $threshold) {
                $scored[$known] = $distance;
            }
        }
        \asort($scored);

        return \array_slice(\array_keys($scored), 0, $limit);
    }

    /**
     * @return array<string, EnvDefinition>
     */
    private function build(): array
    {
        $definitions = [];
        foreach ($this->sourceFiles() as $relative => $absolute) {
            $code = \file_get_contents($absolute);
            if ($code === false || \preg_match('/env\s*\(|getEnvironmentVariable\s*\(|\$_ENV\b/i', $code) !== 1) {
                continue;
            }

            $section = \str_starts_with($relative, 'config/') ? \basename($relative, '.php') : null;
            foreach (new EnvUsageScanner($relative, $section)->scan(PhpToken::tokenize($code)) as $usage) {
                $known = $definitions[$usage->key] ?? null;
                $definitions[$usage->key] = $known === null ? $usage : $this->merge($known, $usage);
            }
        }
        \ksort($definitions, \SORT_STRING);

        return $definitions;
    }

    /**
     * Combines two places reading the same variable; the first typed one (configuration files go first) decides.
     */
    private function merge(EnvDefinition $known, EnvDefinition $usage): EnvDefinition
    {
        $typed = $known->type === EnvType::Text && $usage->type !== EnvType::Text ? $usage : $known;

        return new EnvDefinition(
            key: $known->key,
            type: $typed->type,
            hasLiteralDefault: $typed->hasLiteralDefault,
            default: $typed->default,
            choices: $known->choices !== [] ? $known->choices : $usage->choices,
            configPaths: \array_values(\array_unique([...$known->configPaths, ...$usage->configPaths])),
            locations: \array_values(\array_unique([...$known->locations, ...$usage->locations])),
        );
    }

    /**
     * @return array<string, string> Relative path (with `/`) => absolute path
     */
    private function sourceFiles(): array
    {
        $root = \rtrim($this->projectRoot, '/\\');
        $files = [];

        foreach (self::SOURCE_DIRECTORIES as $directory) {
            if (!\is_dir($root . '/' . $directory)) {
                continue;
            }

            $found = [];
            $tree = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS),
                static fn(SplFileInfo $file): bool => $file->isDir()
                    ? !$file->isLink() && !\in_array(\strtolower($file->getFilename()), self::SKIPPED_DIRECTORIES, true)
                    : $file->getExtension() === 'php',
            );
            foreach (new RecursiveIteratorIterator($tree) as $file) {
                if ($file instanceof SplFileInfo) {
                    $found[] = \str_replace('\\', '/', \substr($file->getPathname(), \strlen($root) + 1));
                }
            }
            \sort($found, \SORT_STRING);

            foreach ($found as $relative) {
                $files[$relative] = $root . '/' . $relative;
            }
        }

        foreach (\glob($root . '/*.php') ?: [] as $absolute) {
            $files[\basename($absolute)] = $absolute;
        }

        return $files;
    }
}
