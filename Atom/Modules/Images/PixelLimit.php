<?php

declare(strict_types=1);

namespace Atom\Modules\Images;

use Atom\Atom;
use Atom\Config\Config;
use Imagick;
use RuntimeException;

/**
 * Refuses images that would need too much memory after decoding.
 *
 * A file of a few kilobytes may describe an image of billions of pixels, and every pixel takes at least 4 bytes.
 * The dimensions are read from the header, before the image is decoded.
 */
final readonly class PixelLimit
{
    public const int DEFAULT_PIXELS = 64_000_000;

    private int $maxPixels;

    public function __construct(int $maxPixels = self::DEFAULT_PIXELS)
    {
        $this->maxPixels = \max(1, $maxPixels);
    }

    /**
     * Limit from `image.maxPixels` in `config/filesystem.php`.
     */
    public static function fromConfig(): self
    {
        if (!isset(Atom::$app) || !isset(Atom::$app->config) || !Config::isLoaded('filesystem')) {
            return new self();
        }

        $image = Atom::$app->config->get('filesystem')['image'] ?? [];

        return new self((int) (\is_array($image) ? $image['maxPixels'] ?? self::DEFAULT_PIXELS : self::DEFAULT_PIXELS));
    }

    /**
     * @throws RuntimeException
     */
    public function check(int $width, int $height, int $frames = 1): void
    {
        if ($width > 0 && $height > 0 && $height * \max(1, $frames) > \intdiv($this->maxPixels, $width)) {
            throw new RuntimeException("The image is too large: {$width} x {$height} pixels, frames: {$frames}.");
        }
    }

    /**
     * @throws RuntimeException
     */
    public function checkBlob(string $blob): void
    {
        $size = self::quietly(static fn(): array|false => \getimagesizefromstring($blob));
        if (\is_array($size)) {
            $this->check($size[0], $size[1]);
        }
    }

    /**
     * @throws RuntimeException
     */
    public function checkFile(string $path): void
    {
        $size = self::quietly(static fn(): array|false => \getimagesize($path));
        if (\is_array($size)) {
            $this->check($size[0], $size[1]);
        }
    }

    /**
     * Imagick decodes all frames of an animation and knows more formats than GD.
     *
     * @throws RuntimeException
     */
    public function checkImagickBlob(string $blob): void
    {
        $this->checkBlob($blob);

        $header = new Imagick();
        try {
            $header->pingImageBlob($blob);
            $this->check($header->getImageWidth(), $header->getImageHeight(), $header->getNumberImages());
        } finally {
            $header->clear();
        }
    }

    /**
     * @param callable(): (array<int|string, mixed>|false) $read
     * @return array<int|string, mixed>|false
     */
    private static function quietly(callable $read): array|false
    {
        \set_error_handler(static fn(): bool => true);
        try {
            return $read();
        } finally {
            \restore_error_handler();
        }
    }
}
