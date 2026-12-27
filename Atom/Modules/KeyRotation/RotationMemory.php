<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Atom\Config\Settings;
use RuntimeException;
use SensitiveParameter;

/**
 * Notes kept between requests in `runtime/state/key-rotation.json`: the last change and, for a minute, the key that decrypts
 * the next one. The file never contains keys from `.env`.
 */
final readonly class RotationMemory
{
    private string $file;

    public function __construct(string $root)
    {
        $this->file = \rtrim($root, '/\\') . '/runtime/state/key-rotation.json';
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $data = \is_file($this->file) ? \json_decode((string) \file_get_contents($this->file), true) : null;

        return Settings::of($data)->all();
    }

    /**
     * @param array<string, mixed> $values Null removes an entry
     */
    public function save(#[SensitiveParameter] array $values): void
    {
        $directory = \dirname($this->file);
        $temporary = $this->file . '.' . \bin2hex(\random_bytes(4));
        $content = \json_encode(\array_filter([...$this->read(), ...$values], static fn(mixed $value): bool => $value !== null), \JSON_THROW_ON_ERROR);

        \set_error_handler(static fn(): bool => true);
        try {
            $isSaved = (\is_dir($directory) || \mkdir($directory, 0750, true) || \is_dir($directory))
                && \touch($temporary)
                && \chmod($temporary, 0600)
                && \file_put_contents($temporary, $content) === \strlen($content)
                && \rename($temporary, $this->file);
            if (!$isSaved && \is_file($temporary)) {
                \unlink($temporary);
            }
        } finally {
            \restore_error_handler();
        }

        if (!$isSaved) {
            throw new RuntimeException('The file runtime/state/key-rotation.json cannot be written.');
        }
    }
}
