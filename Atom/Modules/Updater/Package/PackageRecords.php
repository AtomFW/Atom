<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Atom\FileSystem\FileSystem;

/**
 * Updates made from packages, with the files they replaced: `runtime/backups/packages/<update>/update.json` and `files/`.
 */
final readonly class PackageRecords
{
    private const string NAME = '/^pkg_\d{8}_\d{6}_[0-9a-f]{8}$/D';

    public function __construct(
        private string $folder,
        private FileSystem $files = new FileSystem(),
    ) {
    }

    public static function newId(): string
    {
        return 'pkg_' . \gmdate('Ymd_His') . '_' . \bin2hex(\random_bytes(4));
    }

    public function save(PackageRecord $record): void
    {
        $this->files->dumpFile(
            "{$this->folder}/{$record->id}/update.json",
            \json_encode($record->toArray(), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        );
    }

    public function get(string $id): PackageRecord
    {
        $file = "{$this->folder}/{$id}/update.json";
        $data = \preg_match(self::NAME, $id) === 1 && \is_file($file) ? \json_decode((string) \file_get_contents($file), true) : null;

        return \is_array($data) ? PackageRecord::fromArray($data) : throw new PackageException("There is no update {$id}.");
    }

    public function oldFile(string $id, string $path): string
    {
        return "{$this->folder}/{$id}/files/{$path}";
    }

    /**
     * @return list<string> The newest first
     */
    public function ids(): array
    {
        $names = \is_dir($this->folder) ? (\scandir($this->folder, \SCANDIR_SORT_DESCENDING) ?: []) : [];

        return \array_values(\array_filter(
            $names,
            fn(string $name): bool => \preg_match(self::NAME, $name) === 1 && \is_file("{$this->folder}/{$name}/update.json"),
        ));
    }

    public function removeOlderThan(int $kept): void
    {
        foreach (\array_slice($this->ids(), $kept) as $id) {
            $this->files->remove("{$this->folder}/{$id}");
        }
    }
}
