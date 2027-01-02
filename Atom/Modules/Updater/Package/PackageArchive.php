<?php

declare(strict_types=1);

namespace Atom\Modules\Updater\Package;

use ZipArchive;

/**
 * Unpacks `.zip` and `.rar`, recognized by content and not by name.
 *
 * PHP cannot read RAR, so `bsdtar` (libarchive) changes it into a TAR stream: it is a part of Windows, and on Debian the package
 * `libarchive-tools`. It never writes files itself, so names, links and sizes are checked here for both formats.
 */
final readonly class PackageArchive
{
    private const int TAR_BLOCK = 512;
    private const int LONGEST_HEADER = 65_536;

    public function __construct(private PackageSettings $settings)
    {
    }

    public static function format(string $archive): string
    {
        $start = (string) \file_get_contents($archive, length: 8);

        return match (true) {
            \str_starts_with($start, "PK\x03\x04") => 'zip',
            \str_starts_with($start, "Rar!\x1a\x07\x00"), $start === "Rar!\x1a\x07\x01\x00" => 'rar',
            default => throw new PackageException('The file is not a ZIP or RAR archive.'),
        };
    }

    /**
     * Whether this server can unpack the format.
     */
    public function supports(string $format): bool
    {
        return ($format === 'zip' && \class_exists(ZipArchive::class)) || $this->converter() !== null;
    }

    /**
     * @param string $folder Existing, empty folder
     * @return int Number of files
     */
    public function unpack(string $archive, string $folder): int
    {
        $writer = new PackageWriter($folder, $this->settings->maxUnpackedBytes, $this->settings->maxFiles);
        if (self::format($archive) === 'zip' && \class_exists(ZipArchive::class)) {
            $this->unpackZip($archive, $writer);
        } else {
            $this->unpackWithConverter($archive, $writer);
        }

        return $writer->count();
    }

    private function unpackZip(string $path, PackageWriter $writer): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new PackageException('The ZIP archive is damaged.');
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if ($entry === false) {
                    throw new PackageException('The ZIP archive is damaged.');
                }
                $name = $entry['name'];
                if (\str_ends_with($name, '/') || \str_ends_with($name, '\\')) {
                    continue;
                }
                if ($entry['encryption_method'] !== ZipArchive::EM_NONE) {
                    throw new PackageException('The archive has a password. Send it without one.');
                }
                $system = $attributes = 0;
                $isFromUnix = $zip->getExternalAttributesIndex($i, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX;
                if ($isFromUnix && \is_int($attributes) && (($attributes >> 16) & 0xF000) === 0xA000) {
                    throw self::linkRefused($name);
                }

                $stream = $zip->getStreamIndex($i);
                if (!\is_resource($stream)) {
                    throw new PackageException('The ZIP archive uses a compression that this server does not know.');
                }
                try {
                    $checksum = $writer->add($name, $stream, $entry['size']);
                } finally {
                    \fclose($stream);
                }
                if (\hexdec($checksum) !== ($entry['crc'] & 0xFFFFFFFF)) {
                    throw new PackageException('The ZIP archive is damaged: a checksum is wrong.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function unpackWithConverter(string $archive, PackageWriter $writer): void
    {
        $program = $this->converter() ?? throw new PackageException(
            'This server cannot unpack this archive: install bsdtar (Debian: apt install libarchive-tools) or send a ZIP.',
        );

        $errors = \tmpfile();
        if (!\is_resource($errors)) {
            throw new PackageException('The server cannot create temporary files.');
        }
        $process = \proc_open(
            [$program, '-c', '-f', '-', '--format=pax', '@' . $archive],
            [['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['pipe', 'w'], $errors],
            $pipes,
            null,
            self::environment(),
            ['bypass_shell' => true],
        );
        if (!\is_resource($process)) {
            \fclose($errors);
            throw new PackageException('The server cannot start bsdtar.');
        }

        $output = $pipes[1];
        $isRead = false;
        try {
            $this->readTar($output, $writer);
            // The rest is only padding, but bsdtar must be able to finish and give its exit code.
            while (!\feof($output) && \fread($output, 65_536) !== false) {
                continue;
            }
            $isRead = true;
        } finally {
            \fclose($output);
            if (!$isRead) {
                \proc_terminate($process);
            }
            $code = \proc_close($process);
            \fclose($errors);
        }
        if ($code !== 0) {
            throw new PackageException('The archive is damaged, has a password, or is only one part of a bigger one.');
        }
    }

    /**
     * @param resource $tar
     */
    private function readTar(mixed $tar, PackageWriter $writer): void
    {
        $extended = [];
        while (true) {
            $header = self::read($tar, self::TAR_BLOCK, isEndAllowed: true);
            if ($header === '' || \trim($header, "\0") === '') {
                return;
            }
            $size = isset($extended['size']) ? (int) $extended['size'] : self::octal(\substr($header, 124, 12));
            $type = $header[156];
            if ($type === 'x' || $type === 'g') {
                if ($size > self::LONGEST_HEADER) {
                    throw new PackageException('The archive contains a file with a too long name.');
                }
                $records = self::records(self::read($tar, $size));
                self::skipPadding($tar, $size);
                $extended = $type === 'x' ? $records : $extended;
                continue;
            }

            $prefix = \rtrim(\substr($header, 345, 155), "\0");
            $name = $extended['path'] ?? ($prefix !== '' ? $prefix . '/' : '') . \explode("\0", \substr($header, 0, 100))[0];
            $extended = [];
            if ($type === '5') {
                continue;
            }
            if ($type !== '0' && $type !== "\0") {
                throw self::linkRefused($name);
            }
            $writer->add($name, $tar, $size);
            self::skipPadding($tar, $size);
        }
    }

    /**
     * Records `<length> <name>=<value>\n` of a PAX header.
     *
     * @return array<string, string>
     */
    private static function records(string $text): array
    {
        $records = [];
        while ($text !== '') {
            $length = (int) $text;
            if ($length < 5 || $length > \strlen($text)) {
                throw new PackageException('The archive is damaged.');
            }
            $start = \strlen((string) $length) + 1;
            $record = \explode('=', \substr($text, $start, $length - $start - 1), 2);
            if (!isset($record[1])) {
                throw new PackageException('The archive is damaged.');
            }
            $records[$record[0]] = $record[1];
            $text = \substr($text, $length);
        }

        return $records;
    }

    /**
     * @param resource $stream
     */
    private static function read(mixed $stream, int $length, bool $isEndAllowed = false): string
    {
        $text = '';
        while (\strlen($text) < $length) {
            $chunk = \fread($stream, \max(1, $length - \strlen($text)));
            if ($chunk === false || $chunk === '') {
                if ($isEndAllowed && $text === '') {
                    return '';
                }
                throw new PackageException('The archive is damaged.');
            }
            $text .= $chunk;
        }

        return $text;
    }

    /**
     * @param resource $stream
     */
    private static function skipPadding(mixed $stream, int $size): void
    {
        self::read($stream, (self::TAR_BLOCK - $size % self::TAR_BLOCK) % self::TAR_BLOCK);
    }

    private static function octal(string $field): int
    {
        $digits = \trim($field, " \0");
        if (\preg_match('/^[0-7]{0,12}$/D', $digits) !== 1) {
            throw new PackageException('The archive contains a too big file.');
        }

        return (int) \octdec($digits);
    }

    private static function linkRefused(string $name): PackageException
    {
        $shown = \mb_scrub(\preg_replace('/[\x00-\x1f\x7f]/', '', $name) ?? '', 'UTF-8');

        return new PackageException("The archive may contain only files and folders, but {$shown} is a link.");
    }

    private function converter(): ?string
    {
        if (!\function_exists('proc_open')) {
            return null;
        }
        if ($this->settings->bsdtar !== '') {
            return \is_file($this->settings->bsdtar) ? $this->settings->bsdtar : null;
        }

        return \array_find(
            \PHP_OS_FAMILY === 'Windows'
                ? [self::windowsFolder() . '\\System32\\tar.exe']
                : ['/usr/bin/bsdtar', '/usr/local/bin/bsdtar', '/bin/bsdtar'],
            static fn(string $program): bool => \is_file($program),
        );
    }

    /**
     * Only what bsdtar needs, so it does not get secrets of the application.
     *
     * @return array<string, string>
     */
    private static function environment(): array
    {
        return \PHP_OS_FAMILY === 'Windows'
            ? ['SystemRoot' => self::windowsFolder()]
            : ['LC_ALL' => 'C.UTF-8', 'PATH' => '/usr/local/bin:/usr/bin:/bin'];
    }

    private static function windowsFolder(): string
    {
        return \getenv('SystemRoot') ?: 'C:\\Windows';
    }
}
