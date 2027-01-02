<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use Atom\Exception\IO\Generative\IOGenerativeException;
use Atom\FileSystem\FileSystem;

/**
 * Writes files of an archive to an empty folder, whatever their names are, and stops an archive that is too big after unpacking.
 */
final class PackageWriter
{
    /** Names of devices on Windows, and short names like `ENV~1` that mean another file there. */
    private const string WINDOWS_NAMES = '/^(?:(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|$)|[^.]{1,6}~\d+(?:\.|$))/i';

    private int $bytes = 0;

    /** @var array<string, true> In lower case, because on Windows `A.php` and `a.php` are one file */
    private array $names = [];

    public function __construct(
        private readonly string $folder,
        private readonly int $maxBytes,
        private readonly int $maxFiles,
        private readonly FileSystem $files = new FileSystem(),
    ) {
    }

    public function count(): int
    {
        return \count($this->names);
    }

    /**
     * @param resource $source
     * @param int|null $size Exact number of bytes to read, or null to read to the end
     * @return string CRC-32 of the content
     */
    public function add(string $name, mixed $source, ?int $size = null): string
    {
        $path = self::cleanPath($name);
        $key = \mb_strtolower($path, 'UTF-8');
        if (isset($this->names[$key])) {
            throw new PackageException("The archive contains the file {$path} twice.");
        }
        if (\count($this->names) >= $this->maxFiles) {
            throw new PackageException("The archive has more than {$this->maxFiles} files.");
        }
        $this->names[$key] = true;

        $target = $this->folder . '/' . $path;
        try {
            $this->files->mkdir(\dirname($target), 0750);
        } catch (IOGenerativeException) {
            throw new PackageException("The folder of the file {$path} cannot be created in runtime/.");
        }
        if (\is_dir($target)) {
            throw new PackageException("The archive contains {$path} as a file and as a folder.");
        }
        $output = \fopen($target, 'xb');
        if (!\is_resource($output)) {
            throw new PackageException("The file {$path} cannot be unpacked in runtime/.");
        }

        try {
            return $this->copy($path, $source, $output, $size);
        } finally {
            \fclose($output);
        }
    }

    /**
     * Path inside the application. Names that lead outside, or mean something else on Windows, are refused.
     */
    public static function cleanPath(string $name): string
    {
        $path = \str_replace('\\', '/', $name);
        if (!\mb_check_encoding($path, 'UTF-8') || \preg_match('/[\x00-\x1f\x7f:*?"<>|]/', $path) === 1) {
            throw new PackageException('The archive contains a file with forbidden characters in its name.');
        }

        $segments = [];
        foreach (\explode('/', $path) as $segment) {
            if ($segment === '.' || ($segment === '' && $segments !== [])) {
                continue;
            }
            if (\preg_match('/^$|[. ]$/', $segment) === 1 || \preg_match(self::WINDOWS_NAMES, $segment) === 1) {
                throw new PackageException("The archive contains a forbidden path: {$path}");
            }
            $segments[] = $segment;
        }
        if ($segments === []) {
            throw new PackageException('The archive contains a file without a name.');
        }

        return \implode('/', $segments);
    }

    /**
     * @param resource $source
     * @param resource $output
     */
    private function copy(string $path, mixed $source, mixed $output, ?int $size): string
    {
        $checksum = \hash_init('crc32b');
        $left = $size ?? \PHP_INT_MAX;
        while ($left > 0) {
            $chunk = \fread($source, \clamp($left, 1, 65_536));
            if ($chunk === false || $chunk === '') {
                if ($size === null && \feof($source)) {
                    break;
                }
                throw new PackageException("The archive is damaged: {$path} cannot be read to the end.");
            }
            $left -= \strlen($chunk);
            $this->bytes += \strlen($chunk);
            if ($this->bytes > $this->maxBytes) {
                throw new PackageException("The archive has more than {$this->maxBytes} bytes after unpacking.");
            }
            \hash_update($checksum, $chunk);
            if (\fwrite($output, $chunk) !== \strlen($chunk)) {
                throw new PackageException('There is no space to unpack the archive in runtime/.');
            }
        }

        return \hash_final($checksum);
    }
}
