<?php

declare(strict_types=1);

namespace Atom\Modules\Shrink;

use Atom\Config\Settings;
use Atom\Exception\IO\FileNotFoundException;
use Atom\Log\T4LOG;
use FilesystemIterator;
use MatthiasMullie\Minify;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Stateless CSS & JS asset minifier without shared static minifier state (Swoole-safe)
 * and SMB/Samba-safe stream I/O.
 *
 * Reads and writes only `.css` and `.js` files in the folders of resources and assets, and in `allowedDirs` of the options.
 */
final class AssetMinifier
{
    /** @var list<string> */
    private array $cssPaths = [];

    /** @var list<string> */
    private array $jsPaths = [];

    private readonly Settings $option;

    /**
     * @param array<string, mixed> $option
     */
    public function __construct(
        private readonly T4LOG $logger,
        array $option,
    ) {
        $this->option = Settings::of($option);
    }

    public function addCss(string $path): void
    {
        $this->assertSource('css', $path);

        $this->cssPaths[] = $path;
    }

    public function css(string $path): string
    {
        $this->assertSource('css', $path);

        $css = self::minifier('css');
        $css->add($this->readAsset($path));
        return $css->minify();
    }

    public function cssWithSave(string $path, string $targetPath): string
    {
        $this->assertSource('css', $path);
        $this->assertSource('css', $targetPath);

        $css = self::minifier('css');
        $css->add($this->readAsset($path));
        $minified = $css->minify();
        $this->writeAsset($targetPath, $minified);

        return $minified;
    }

    public function autoScanCssDir(string $dirPath): void
    {
        if (!\file_exists($dirPath)) {
            $this->logger->error(
                \sprintf('File css dir not found: %s', $dirPath),
                ['path' => $dirPath, 'type' => 'FileNotFoundException'],
            );
            throw new FileNotFoundException();
        }

        $this->assertInside($dirPath);

        $scanDir = $this->option->bool('onlyRootDir')
            ? $dirPath . $this->option->string('rootCssDir', $this->option->string('rootCssDirName'))
            : $dirPath;

        $this->scanByExtension($scanDir, 'css', $this->cssPaths);
    }

    public function addJs(string $path): void
    {
        $this->assertSource('js', $path);

        $this->jsPaths[] = $path;
    }

    public function js(string $path): string
    {
        $this->assertSource('js', $path);

        $js = self::minifier('js');
        $js->add($this->readAsset($path));
        return $js->minify();
    }

    public function jsWithSave(string $path, string $targetPath): string
    {
        $this->assertSource('js', $path);
        $this->assertSource('js', $targetPath);

        $js = self::minifier('js');
        $js->add($this->readAsset($path));
        $minified = $js->minify();
        $this->writeAsset($targetPath, $minified);

        return $minified;
    }

    public function autoScanJsDir(string $dirPath): void
    {
        if (!\file_exists($dirPath)) {
            $this->logger->error(
                \sprintf('File js dir not found: %s', $dirPath),
                ['path' => $dirPath, 'type' => 'FileNotFoundException'],
            );
            throw new FileNotFoundException();
        }

        $this->assertInside($dirPath);

        $scanDir = $this->option->bool('onlyRootDir')
            ? $dirPath . $this->option->string('rootDir', $this->option->string('rootJsDirName'))
            : $dirPath;

        $this->scanByExtension($scanDir, 'js', $this->jsPaths);
    }

    /**
     * @param list<string> $collector
     */
    private function scanByExtension(string $scanDir, string $extension, array &$collector): void
    {
        $directory = new RecursiveDirectoryIterator($scanDir, FilesystemIterator::SKIP_DOTS);
        $iterator = new RecursiveIteratorIterator($directory);

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile() && \strtolower($file->getExtension()) === $extension) {
                $collector[] = \str_replace(['\\', '/'], \DIRECTORY_SEPARATOR, $file->getPathname());
            }
        }
    }

    public function save(): void
    {
        $assetsCssDir = $this->option->string('assetsCssDirPath');
        $assetsJsDir = $this->option->string('assetsJsDirPath');

        if ($assetsCssDir === '' || !\file_exists($assetsCssDir)) {
            $this->logger->error(
                \sprintf('Directory not found: %s', $assetsCssDir),
                ['path' => $assetsCssDir, 'type' => 'FileNotFoundException'],
            );
            throw new FileNotFoundException();
        }

        if ($assetsJsDir === '' || !\file_exists($assetsJsDir)) {
            $this->logger->error(
                \sprintf('Directory not found: %s', $assetsJsDir),
                ['path' => $assetsJsDir, 'type' => 'FileNotFoundException'],
            );
            throw new FileNotFoundException();
        }

        if ($this->option->bool('singleFile')) {
            $cssMinifier = self::minifier('css');
            foreach ($this->cssPaths as $path) {
                $cssMinifier->add($this->readAsset($path));
            }

            $cssOut = $this->option->string('assetsCssRootMainPath') . $this->option->string('cssSingleFileName') . '.min.css';
            $this->writeAsset($cssOut, $cssMinifier->minify());

            $jsMinifier = self::minifier('js');
            foreach ($this->jsPaths as $path) {
                $jsMinifier->add($this->readAsset($path));
            }

            $jsOut = $this->option->string('assetsJsRootMainPath') . $this->option->string('jsSingleFileName') . '.min.js';
            $this->writeAsset($jsOut, $jsMinifier->minify());

            $this->logger->info('Save single shrink complete');
            return;
        }

        foreach ($this->cssPaths as $path) {
            $css = self::minifier('css');
            $css->add($this->readAsset($path));

            $outPath = \str_replace(
                [$this->option->string('resourcesCssDirPath'), '.css'],
                [$assetsCssDir, ''],
                $path,
            ) . '.min.css';

            $this->writeAsset($outPath, $css->minify());
        }

        foreach ($this->jsPaths as $path) {
            $js = self::minifier('js');
            $js->add($this->readAsset($path));

            $outPath = \str_replace(
                [$this->option->string('resourcesJsDirPath'), '.js'],
                [$assetsJsDir, ''],
                $path,
            ) . '.min.js';

            $this->writeAsset($outPath, $js->minify());
        }

        $this->logger->info('Save shrink complete');
    }

    /**
     * Minifies the files into one, in the given order.
     *
     * @param 'css'|'js' $type
     * @param list<string> $paths
     */
    public function join(string $type, array $paths, string $targetPath): void
    {
        $minifier = self::minifier($type);
        foreach ($paths as $path) {
            $this->assertSource($type, $path);
            $minifier->add($this->readAsset($path));
        }

        $this->assertType($type, $targetPath);
        $this->assertInside($targetPath);
        $this->writeAsset($targetPath, $minifier->minify());
    }

    /**
     * Reads and writes only stylesheets and scripts in the folders of the application, whatever path the caller gives.
     *
     * @param 'css'|'js' $type
     */
    private function assertSource(string $type, string $path): void
    {
        if (!\is_file($path)) {
            $this->refuse($path, "File {$type} not found: {$path}");
        }
        $this->assertType($type, (string) \realpath($path));
        $this->assertInside($path);
    }

    private function assertType(string $type, string $path): void
    {
        if (\strtolower(\pathinfo($path, \PATHINFO_EXTENSION)) !== $type) {
            $this->refuse($path, "It is not a {$type} file: {$path}");
        }
    }

    private function assertInside(string $path): void
    {
        $canonical = self::canonical($path);
        foreach ($canonical === null ? [] : $this->allowedDirs() as $directory) {
            if (\str_starts_with($canonical . \DIRECTORY_SEPARATOR, $directory . \DIRECTORY_SEPARATOR)) {
                return;
            }
        }
        $this->refuse($path, "The path leads outside the folders of assets: {$path}");
    }

    /**
     * @return list<string>
     */
    private function allowedDirs(): array
    {
        $directories = $this->option->all()['allowedDirs'] ?? [];
        $directories = \is_array($directories) ? \array_filter($directories, \is_string(...)) : [];
        foreach (['resources', 'assets', 'resourcesCssDirPath', 'resourcesJsDirPath', 'assetsCssDirPath', 'assetsJsDirPath'] as $name) {
            $directories[] = $this->option->string($name);
        }

        $found = [];
        foreach ($directories as $directory) {
            $canonical = $directory === '' ? null : self::canonical($directory);
            // The root of a disk would allow everything.
            if ($canonical !== null && \dirname($canonical) !== $canonical) {
                $found[] = $canonical;
            }
        }

        return $found;
    }

    /**
     * Real path without symbolic links. A part that does not exist yet stays as written, but must not have `..`.
     */
    private static function canonical(string $path): ?string
    {
        $missing = '';
        $existing = \rtrim($path, '/\\');
        while ($existing !== '' && !\file_exists($existing) && \dirname($existing) !== $existing) {
            $name = \basename($existing);
            if ($name === '..') {
                return null;
            }
            $missing = \DIRECTORY_SEPARATOR . $name . $missing;
            $existing = \rtrim(\dirname($existing), '/\\');
        }
        $real = \realpath($existing === '' ? \DIRECTORY_SEPARATOR : $existing);

        return $real === false ? null : \rtrim($real, '/\\') . $missing;
    }

    private function refuse(string $path, string $message): never
    {
        $this->logger->error($message, ['path' => $path, 'type' => 'FileNotFoundException']);

        throw new FileNotFoundException();
    }

    /**
     * The library would also read every file named in `@import` or given as the content, so it may not open files at all.
     *
     * @param 'css'|'js' $type
     */
    private static function minifier(string $type): Minify\Minify
    {
        return $type === 'css'
            ? new class extends Minify\CSS {
                #[\Override]
                protected function canImportFile($path): bool
                {
                    return false;
                }
            }
            : new class extends Minify\JS {
                #[\Override]
                protected function canImportFile($path): bool
                {
                    return false;
                }
            };
    }

    private function readAsset(string $path): string
    {
        \set_error_handler(static fn(): bool => true);
        try {
            $content = \file_get_contents($path);
        } finally {
            \restore_error_handler();
        }

        if ($content === false) {
            throw new FileNotFoundException();
        }

        return $content;
    }

    private function writeAsset(string $targetPath, string $content): void
    {
        $dir = \dirname($targetPath);
        if (!\is_dir($dir) && !\mkdir($dir, 0755, true) && !\is_dir($dir)) {
            throw new FileNotFoundException();
        }

        if (\file_put_contents($targetPath, $content) === false) {
            throw new FileNotFoundException();
        }
    }

    public function __destruct()
    {
        $this->cssPaths = [];
        $this->jsPaths = [];
    }
}
