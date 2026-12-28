<?php

declare(strict_types=1);

namespace Atom\Modules\Shrink;

use Atom\FileSystem\ResourcesPath;
use Atom\Terminal\Terminal;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Command `minify`: makes smaller copies of CSS and JavaScript files in `storage/assets`.
 */
final readonly class MinifyCommand
{
    /**
     * @param list<string> $args
     */
    public function run(array $args, Terminal $terminal): int
    {
        $cssDir = null;
        $jsDir = null;
        $outCssDir = null;
        $outJsDir = null;
        $singleFile = false;

        foreach ($args as $arg) {
            if (\str_starts_with($arg, '--css=')) {
                $cssDir = \substr($arg, 6);
            } elseif (\str_starts_with($arg, '--js=')) {
                $jsDir = \substr($arg, 5);
            } elseif (\str_starts_with($arg, '--out-css=')) {
                $outCssDir = \substr($arg, 10);
            } elseif (\str_starts_with($arg, '--out-js=')) {
                $outJsDir = \substr($arg, 9);
            } elseif ($arg === '--single') {
                $singleFile = true;
            }
        }

        $defaultShrinkConfig = [
            'singleFile' => $singleFile,
            'on' => true,
            'onlyRootDir' => false,
            'rootCssDirName' => 'global',
            'rootJsDirName' => 'global',
            'cssSingleFileName' => 'main',
            'jsSingleFileName' => 'main',
        ];

        $resPaths = new ResourcesPath($terminal->projectRoot() . \DIRECTORY_SEPARATOR, $defaultShrinkConfig)->all();
        $sourceCssDir = $cssDir ?? $resPaths['resourcesCssDirPath'];
        $sourceJsDir = $jsDir ?? $resPaths['resourcesJsDirPath'];
        $targetCssDir = \rtrim($outCssDir ?? $resPaths['assetsCssDirPath'], '/\\');
        $targetJsDir = \rtrim($outJsDir ?? $resPaths['assetsJsDirPath'], '/\\');

        $cssFiles = self::collectFilesByExtension($sourceCssDir, '.css');
        $jsFiles = self::collectFilesByExtension($sourceJsDir, '.js');
        $totalFiles = \count($cssFiles) + \count($jsFiles);

        if ($totalFiles === 0) {
            $terminal->warn('No CSS or JS source files found to minify.');
            $terminal->returnValue(['css' => [], 'js' => []]);
            return 0;
        }

        $shrink = new AssetMinifier($terminal->logger(), [
            ...$resPaths,
            ...$defaultShrinkConfig,
            'allowedDirs' => [$sourceCssDir, $sourceJsDir, $targetCssDir, $targetJsDir],
        ]);

        $bar = $terminal->createProgressBar($totalFiles);
        $bar->start('Starting asset minification');

        $minified = ['css' => [], 'js' => []];
        $sources = [
            'css' => [$cssFiles, $sourceCssDir, $targetCssDir],
            'js' => [$jsFiles, $sourceJsDir, $targetJsDir],
        ];

        foreach ($sources as $type => [$files, $sourceDir, $targetDir]) {
            if ($files !== [] && $singleFile) {
                $rootDir = (string) $defaultShrinkConfig[$type === 'css' ? 'rootCssDirName' : 'rootJsDirName'];
                $fileName = (string) $defaultShrinkConfig[$type . 'SingleFileName'];
                $dest = $targetDir . \DIRECTORY_SEPARATOR . $rootDir . \DIRECTORY_SEPARATOR . $fileName . '.min.' . $type;
                $shrink->join($type, $files, $dest);
                $minified[$type][] = $dest;
                $bar->advance(\count($files), \strtoupper($type) . ': ' . \basename($dest));
                continue;
            }

            foreach ($files as $file) {
                $dest = self::minifiedPath($file, $sourceDir, $targetDir, $type);
                $shrink->join($type, [$file], $dest);
                $minified[$type][] = $dest;
                $bar->advance(1, \strtoupper($type) . ': ' . \basename($file));
            }
        }
        ['css' => $minifiedCss, 'js' => $minifiedJs] = $minified;

        $bar->finish('Minified ' . $totalFiles . ' file(s)');
        $terminal->success(\sprintf('Minified %d CSS and %d JS file(s).', \count($minifiedCss), \count($minifiedJs)));

        $summary = ['css' => $minifiedCss, 'js' => $minifiedJs];
        $terminal->returnValue($summary);
        return 0;
    }

    /**
     * Keeps the folder of the source file, because files of the same name in two folders are different files.
     */
    private static function minifiedPath(string $file, string $sourceDir, string $targetDir, string $extension): string
    {
        $relative = \ltrim(\substr($file, \strlen(\rtrim($sourceDir, '/\\'))), '/\\');
        $withoutExtension = \substr($relative, 0, -\strlen($extension) - 1);
        $suffix = \str_ends_with($withoutExtension, '.min') ? '.' : '.min.';

        return $targetDir . \DIRECTORY_SEPARATOR . $withoutExtension . $suffix . $extension;
    }


    /**
     * @return list<string>
     */
    private static function collectFilesByExtension(string $dir, string $extension): array
    {
        if (!\is_dir($dir)) {
            return [];
        }

        $found = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo && $item->isFile() && \str_ends_with(\strtolower($item->getFilename()), $extension)) {
                $found[] = $item->getPathname();
            }
        }

        \sort($found, \SORT_NATURAL);
        return $found;
    }
}
