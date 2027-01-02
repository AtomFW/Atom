<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Atom\Config\Settings;
use Atom\FileSystem\FileSystem;

/**
 * Archives received in parts, kept in `runtime/temp/updater/packages/<id>` until they are installed, cancelled or too old.
 */
final readonly class PackageUploads
{
    private const int LIFETIME_SECONDS = 21_600;
    private const int MOST_OPEN = 4;

    public function __construct(
        private string $folder,
        private int $maxBytes,
        private FileSystem $files = new FileSystem(),
    ) {
    }

    /**
     * @return string Identifier that cannot be guessed, needed to send the parts
     */
    public function begin(string $name, int $size, string $sha256): string
    {
        $this->removeOld();
        if ($size < 1 || $size > $this->maxBytes) {
            throw new PackageException("The archive must have from 1 to {$this->maxBytes} bytes.");
        }
        if (\preg_match('/^[0-9a-f]{64}$/iD', $sha256) !== 1) {
            throw new PackageException("Give the SHA-256 checksum of the archive in 'sha256', as 64 hexadecimal digits.");
        }
        if (\count($this->open()) >= self::MOST_OPEN) {
            throw new PackageException('Too many archives are being sent. Install or cancel one of them (atom.update.history shows them).');
        }

        $id = \bin2hex(\random_bytes(16));
        $this->files->mkdir($this->path($id), 0750);
        $this->files->dumpFile($this->path($id) . '/archive', '');
        $this->files->dumpFile($this->path($id) . '/upload.json', \json_encode([
            'name' => self::shownName($name),
            'size' => $size,
            'sha256' => \strtolower($sha256),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));

        return $id;
    }

    /**
     * Adds the part when it starts where the previous one ended. A part sent again changes nothing, so after a broken connection
     * the sender goes on from `received`.
     *
     * @return array{accepted: bool, received: int, size: int, complete: bool}
     */
    public function append(string $id, int $offset, string $part): array
    {
        $size = $this->describe($id)['size'];
        $handle = \fopen($this->archive($id), 'r+b');
        if (!\is_resource($handle)) {
            throw new PackageException('The archive cannot be written in runtime/.');
        }

        try {
            if (!\flock($handle, \LOCK_EX)) {
                throw new PackageException('The archive is used by another request.');
            }
            \fseek($handle, 0, \SEEK_END);
            $received = (int) \ftell($handle);
            $isNext = $offset === $received && $part !== '';
            if ($isNext) {
                if ($received + \strlen($part) > $size) {
                    throw new PackageException("The archive is longer than {$size} bytes given at the beginning.");
                }
                if (\fwrite($handle, $part) !== \strlen($part) || !\fflush($handle)) {
                    \ftruncate($handle, \max(0, $received));
                    throw new PackageException('There is no space for the archive in runtime/.');
                }
                $received += \strlen($part);
            }
        } finally {
            \flock($handle, \LOCK_UN);
            \fclose($handle);
        }

        return ['accepted' => $isNext, 'received' => $received, 'size' => $size, 'complete' => $received === $size];
    }

    /**
     * Path of the complete archive with the right checksum.
     */
    public function complete(string $id): string
    {
        $upload = $this->describe($id);
        $path = $this->archive($id);
        \clearstatcache(true, $path);
        $received = (int) \filesize($path);
        if ($received !== $upload['size']) {
            throw new PackageException("The archive is not complete: {$received} of {$upload['size']} bytes were received.");
        }
        if (!\hash_equals($upload['sha256'], (string) \hash_file('sha256', $path))) {
            $this->remove($id);
            throw new PackageException('The checksum of the archive is wrong, so it was removed. Send it again.');
        }

        return $path;
    }

    /**
     * @return array{name: string, size: int, sha256: string}
     */
    public function describe(string $id): array
    {
        if (\preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 || !\is_file($this->path($id) . '/upload.json')) {
            throw new PackageException('There is no such archive. It was installed, cancelled or waited too long; begin again.');
        }
        $known = Settings::of((array) \json_decode((string) \file_get_contents($this->path($id) . '/upload.json'), true));

        return ['name' => $known->string('name'), 'size' => $known->int('size'), 'sha256' => $known->string('sha256')];
    }

    /**
     * Empty folder for the unpacked files.
     */
    public function emptyFolder(string $id): string
    {
        $folder = $this->path($id) . '/files';
        $this->files->remove($folder);
        $this->files->mkdir($folder, 0750);

        return $folder;
    }

    public function removeUnpacked(string $id): void
    {
        $this->files->remove($this->path($id) . '/files');
    }

    public function remove(string $id): void
    {
        $this->describe($id);
        $this->files->remove($this->path($id));
    }

    /**
     * @return list<string>
     */
    public function open(): array
    {
        $names = \is_dir($this->folder) ? (\scandir($this->folder) ?: []) : [];

        return \array_values(\array_filter($names, static fn(string $name): bool => \preg_match('/^[0-9a-f]{32}$/D', $name) === 1));
    }

    private function removeOld(): void
    {
        foreach ($this->open() as $id) {
            $changed = \is_file($this->archive($id)) ? \filemtime($this->archive($id)) : \filemtime($this->path($id));
            if ((int) $changed < \time() - self::LIFETIME_SECONDS) {
                $this->files->remove($this->path($id));
            }
        }
    }

    private function archive(string $id): string
    {
        return $this->path($id) . '/archive';
    }

    private function path(string $id): string
    {
        return $this->folder . '/' . $id;
    }

    /**
     * The name is only written in the log, so it cannot start a new line there.
     */
    private static function shownName(string $name): string
    {
        $base = \basename(\str_replace('\\', '/', \mb_scrub($name, 'UTF-8')));

        return \mb_substr(\preg_replace('/[^\p{L}\p{N}._ -]/u', '_', $base) ?? '', 0, 100, 'UTF-8') ?: 'archive';
    }
}
