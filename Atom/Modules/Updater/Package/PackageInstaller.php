<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Atom\FileSystem\FileSystem;
use FilesystemIterator;
use ParseError;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Puts files of an unpacked package in the main folder of the application and can take them back.
 *
 * Old files are copied to `runtime/backups/packages/<update>` before the first one is replaced. When a file cannot be written,
 * everything done so far is taken back.
 */
final readonly class PackageInstaller
{
    public function __construct(
        private string $root,
        private PackageSettings $settings,
        private PackageRecords $records,
        private FileSystem $files = new FileSystem(),
    ) {
    }

    /**
     * Compares the package with the application and refuses one that would break it. Changes nothing.
     */
    public function plan(string $folder): PackagePlan
    {
        $paths = self::filesOf($folder);
        if ($paths === []) {
            throw new PackageException('The archive is empty.');
        }
        $outer = $this->outerFolder($paths);
        $source = $outer === '' ? $folder : "{$folder}/{$outer}";
        $new = $changed = $protected = [];
        $same = 0;

        foreach ($paths as $path) {
            $path = $outer === '' ? $path : \substr($path, \strlen($outer) + 1);
            $rule = $this->settings->protection($path);
            if ($rule !== null) {
                $protected[$rule] = ($protected[$rule] ?? 0) + 1;
                continue;
            }
            $this->assertInside($path);
            $target = $this->target($path);
            if (!\is_file($target)) {
                $new[] = $path;
            } elseif (\filesize($target) === \filesize("{$source}/{$path}") && self::hash($target) === self::hash("{$source}/{$path}")) {
                $same++;
                continue;
            } else {
                $changed[] = $path;
            }
            self::assertCorrectPhp("{$source}/{$path}", $path);
        }

        return new PackagePlan($source, $new, $changed, $same, $protected, $outer);
    }

    /**
     * @param array<string, mixed> $about Written in the record of the update
     */
    public function install(string $updateId, PackagePlan $plan, array $about): void
    {
        $hashes = ['new' => [], 'changed' => []];
        foreach ($plan->changed as $path) {
            $old = self::hash($this->target($path));
            $this->copy($this->target($path), $this->records->oldFile($updateId, $path), $old);
            $hashes['changed'][$path] = ['old' => $old, 'new' => self::hash("{$plan->source}/{$path}")];
        }
        foreach ($plan->new as $path) {
            $hashes['new'][$path] = self::hash("{$plan->source}/{$path}");
        }
        $record = new PackageRecord(
            $updateId,
            PackageRecord::INSTALLING,
            \gmdate('Y-m-d H:i:s'),
            $hashes['new'],
            $hashes['changed'],
            $this->missingFolders($plan->new),
            $about,
        );
        // Saved before the first change, so also an update stopped by a power failure can be taken back.
        $this->records->save($record);

        try {
            // New files first: a changed class may need a new one.
            foreach ($hashes['new'] as $path => $hash) {
                $this->copy("{$plan->source}/{$path}", $this->target($path), $hash);
            }
            foreach ($hashes['changed'] as $path => $hash) {
                $this->copy("{$plan->source}/{$path}", $this->target($path), $hash['new']);
            }
        } catch (Throwable $e) {
            try {
                $this->takeBack($record, isForced: true);
                $this->records->save($record->withStatus(PackageRecord::FAILED));
            } catch (Throwable $second) {
                throw new PackageException("{$e->getMessage()} The old files could not be put back ({$second->getMessage()}), so the application "
                    . "may not work. A person must run: php atom.php update:undo {$updateId} --force", previous: $e);
            }
            throw new PackageException("{$e->getMessage()} The old files were put back.", previous: $e);
        }
        $this->records->save($record->withStatus(PackageRecord::INSTALLED));
    }

    /**
     * Restores the files from before the update and removes those it added.
     *
     * @param bool $isForced Also lose changes made in these files after the update
     */
    public function takeBack(PackageRecord $record, bool $isForced = false): void
    {
        if (!$isForced) {
            $edited = $this->editedSince($record);
            if ($edited !== []) {
                throw new PackageException('Some files were changed after this update, so nothing was taken back: '
                    . \implode(', ', \array_slice($edited, 0, 10)) . '. Take back the later update first, or a person can use --force.');
            }
        }

        foreach ($record->changed as $path => $hash) {
            if ($this->hashOf($path) !== $hash['old']) {
                $this->copy($this->records->oldFile($record->id, $path), $this->target($path), $hash['old']);
            }
        }
        foreach (\array_keys($record->new) as $path) {
            if (\is_file($this->target($path))) {
                $this->files->remove($this->target($path));
                FileSystem::forgetCompiled($this->target($path));
            }
        }
        foreach (\array_reverse($record->folders) as $folder) {
            $folder = $this->target($folder);
            if (\is_dir($folder) && !new FilesystemIterator($folder)->valid()) {
                $this->files->remove($folder);
            }
        }
    }

    /**
     * @return list<string> Files that are neither as before the update nor as after it
     */
    private function editedSince(PackageRecord $record): array
    {
        $edited = [];
        foreach ($record->changed as $path => $hash) {
            if (!\in_array($this->hashOf($path), [$hash['old'], $hash['new']], true)) {
                $edited[] = $path;
            }
        }
        foreach ($record->new as $path => $hash) {
            if (!\in_array($this->hashOf($path), [null, $hash], true)) {
                $edited[] = $path;
            }
        }

        return $edited;
    }

    /**
     * Name of the folder in which the whole application was packed (`shop-main/app/...`), or an empty text.
     *
     * @param non-empty-list<string> $paths
     */
    private function outerFolder(array $paths): string
    {
        $first = \explode('/', $paths[0])[0];
        if (\file_exists($this->target($first)) || !\array_all($paths, static fn(string $path): bool => \str_starts_with($path, "{$first}/"))) {
            return '';
        }
        $inside = \array_unique(\array_map(static fn(string $path): string => \explode('/', $path)[1], $paths));

        return \array_any($inside, fn(string $name): bool => \file_exists($this->target($name))) ? $first : '';
    }

    /**
     * Refuses a path that leads through a link to another place, or that cannot be written.
     */
    private function assertInside(string $path): void
    {
        $target = $this->target($path);
        if (\is_link($target) || \is_dir($target)) {
            throw new PackageException("{$path} is a folder or a link in the application, so a file cannot replace it.");
        }

        $parent = \dirname($target);
        while (!\file_exists($parent) && !\is_link($parent)) {
            $parent = \dirname($parent);
        }
        $root = \rtrim(\str_replace('\\', '/', (string) \realpath($this->root)), '/') . '/';
        $real = \str_replace('\\', '/', (string) \realpath($parent)) . '/';
        if (!\is_dir($parent) || !\str_starts_with($real, $root)) {
            throw new PackageException("{$path} leads outside the application.");
        }
        // On network shares of Windows is_writable() often says "no" about files that PHP can write, so only the read-only mark counts.
        $isWritable = \PHP_OS_FAMILY === 'Windows'
            ? !\is_file($target) || (\fileperms($target) & 0222) !== 0
            : \is_writable($parent) && (!\is_file($target) || \is_writable($target));
        if (!$isWritable) {
            throw new PackageException("PHP has no right to write {$path}.");
        }
    }

    /**
     * One mistake in a file of the application could stop it together with this server, so it is found before anything is changed.
     */
    private static function assertCorrectPhp(string $file, string $path): void
    {
        if (!\str_ends_with(\strtolower($path), '.php') || \str_starts_with(\strtolower($path), 'vendor/')) {
            return;
        }

        try {
            \token_get_all((string) \file_get_contents($file), \TOKEN_PARSE);
        } catch (ParseError $e) {
            throw new PackageException("{$path} has a mistake in line {$e->getLine()}: {$e->getMessage()}. Nothing was changed.");
        }
    }

    private function copy(string $from, string $to, string $hash): void
    {
        $source = \fopen($from, 'rb');
        if (!\is_resource($source)) {
            throw new PackageException("The file {$from} cannot be read.");
        }
        try {
            // Written under another name and then renamed, so no request sees half of the file.
            $this->files->dumpFile($to, $source);
        } finally {
            \fclose($source);
        }
        if (self::hash($to) !== $hash) {
            throw new PackageException("The file {$to} was not written correctly.");
        }
        FileSystem::forgetCompiled($to);
    }

    /**
     * @param list<string> $paths
     * @return list<string> Folders the update must create, the outer ones first
     */
    private function missingFolders(array $paths): array
    {
        $missing = [];
        foreach ($paths as $path) {
            for ($folder = \dirname($path); $folder !== '.' && !isset($missing[$folder]); $folder = \dirname($folder)) {
                if (\is_dir($this->target($folder))) {
                    break;
                }
                $missing[$folder] = true;
            }
        }
        $folders = \array_map(\strval(...), \array_keys($missing));
        \sort($folders, \SORT_STRING);

        return $folders;
    }

    private function hashOf(string $path): ?string
    {
        return \is_file($this->target($path)) ? self::hash($this->target($path)) : null;
    }

    private function target(string $path): string
    {
        return "{$this->root}/{$path}";
    }

    private static function hash(string $file): string
    {
        return \hash_file('sha256', $file) ?: throw new PackageException("The file {$file} cannot be read.");
    }

    /**
     * @return list<string>
     */
    private static function filesOf(string $folder): array
    {
        $paths = [];
        $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($all as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $paths[] = \str_replace('\\', '/', \substr($file->getPathname(), \strlen($folder) + 1));
            }
        }
        \sort($paths, \SORT_STRING);

        return $paths;
    }
}
