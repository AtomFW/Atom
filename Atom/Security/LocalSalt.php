<?php

declare(strict_types=1);

namespace Atom\Security;

use Atom\Atom;
use Atom\Config\Settings;

/**
 * Secret values drawn by this installation, for settings left empty in `.env`: a value written in the code of Atom is known to
 * everybody, so what was hidden with it could be guessed.
 *
 * They are drawn on first use and kept in `runtime/state/salts.json`, separately on every server.
 */
final class LocalSalt
{
    public const string AGENT_LOG = 'agent-log';
    public const string FINGERPRINT = 'fingerprint';

    /** Defaults of older versions, still written in many `.env` files. */
    public const array KNOWN = ['atom-agent-telemetry', 'atom-agent-log-salt', 'atom-access-guard-fp-v1'];

    private const string FILE = '/runtime/state/salts.json';
    private const int BYTES = 32;

    /** @var array<string, string> By the directory of the project and the name */
    private static array $read = [];

    /** @var array<string, string> Used until the process ends, when nothing can be saved */
    private static array $temporary = [];

    /**
     * The saved value, or one that only this process knows when it cannot be saved.
     */
    public static function of(string $name, ?string $root = null): string
    {
        return self::saved($name, $root) ?? self::$temporary[$name] ??= self::draw();
    }

    /**
     * @param string|null $root Directory of the project; null means the running application
     * @return string|null Null when it cannot be saved or the file is damaged
     */
    public static function saved(string $name, ?string $root = null): ?string
    {
        $root = \rtrim($root ?? (Atom::$ROOT_DIR !== '' ? Atom::$ROOT_DIR : \dirname(__DIR__, 2)), '/\\');
        $key = "{$root}|{$name}";
        if (isset(self::$read[$key])) {
            return self::$read[$key];
        }

        \set_error_handler(static fn(): bool => true);
        try {
            $path = $root . self::FILE;
            $salt = (\is_file($path) ? self::find((string) \file_get_contents($path), $name) : null) ?? self::create($root, $name);
        } finally {
            \restore_error_handler();
        }
        if ($salt !== null) {
            self::$read[$key] = $salt;
        }

        return $salt;
    }

    /**
     * Many processes may start at the same time, so the first one that gets the lock draws the value and the others read it.
     */
    private static function create(string $root, string $name): ?string
    {
        $path = $root . self::FILE;
        $directory = \dirname($path);
        if (!\is_dir($root) || (!\is_dir($directory) && !\mkdir($directory, 0775, true) && !\is_dir($directory))) {
            return null;
        }
        $file = \fopen($path, 'c+b');
        if ($file === false) {
            return null;
        }

        try {
            if (!\flock($file, \LOCK_EX)) {
                return null;
            }
            $contents = (string) \stream_get_contents($file);
            $found = self::find($contents, $name);
            if ($found !== null) {
                return $found;
            }
            $values = \json_decode($contents, true);
            if (\trim($contents) !== '' && !\is_array($values)) {
                // Other values may still be saved from a damaged file, so a person decides what to do with it.
                return null;
            }

            $salt = self::draw();
            $json = \json_encode([...Settings::of($values)->all(), $name => $salt], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR) . "\n";
            self::protect($path, $directory);
            \rewind($file);

            return \fwrite($file, $json) === \strlen($json) && \ftruncate($file, \strlen($json)) && \fflush($file) ? $salt : null;
        } finally {
            \fclose($file);
        }
    }

    /**
     * A command run by root must leave a file that the web server can read.
     */
    private static function protect(string $path, string $directory): void
    {
        \chmod($path, 0640);
        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            \chown($path, (int) \fileowner($directory));
            \chgrp($path, (int) \filegroup($directory));
        }
    }

    private static function find(string $json, string $name): ?string
    {
        $salt = Settings::of(\json_decode($json, true))->string($name);

        return \strlen($salt) >= self::BYTES ? $salt : null;
    }

    private static function draw(): string
    {
        return \bin2hex(\random_bytes(self::BYTES));
    }
}
