<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Images;

use Atom\Modules\Images\ImageTransformer;
use Atom\Modules\Images\PixelLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PixelLimitTest extends TestCase
{
    /**
     * A PNG of about 100 bytes, whose header promises 50 000 x 50 000 pixels (10 GB after decoding).
     */
    private static function bomb(): string
    {
        $chunk = static fn(string $type, string $data): string => \pack('N', \strlen($data)) . $type . $data . \pack('N', \crc32($type . $data));

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', \pack('NNCCCCC', 50_000, 50_000, 8, 2, 0, 0, 0))
            . $chunk('IDAT', (string) \gzcompress(\str_repeat("\0", 1000)))
            . $chunk('IEND', '');
    }

    public function testImageIsRefusedBeforeItIsDecoded(): void
    {
        $before = \memory_get_peak_usage(true);

        try {
            new ImageTransformer()->loadFromString(self::bomb());
            self::fail('The image should have been refused.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('too large', $e->getMessage());
        }
        self::assertLessThan(8 * 1024 * 1024, \memory_get_peak_usage(true) - $before);
    }

    public function testFileIsCheckedToo(): void
    {
        $file = \dirname(__DIR__, 4) . '/runtime/temp/bomb_' . \bin2hex(\random_bytes(6)) . '.png';
        \file_put_contents($file, self::bomb());

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('too large');
            new PixelLimit()->checkFile($file);
        } finally {
            \unlink($file);
        }
    }

    /**
     * @return iterable<string, array{bool, int, int, 3?: int}>
     */
    public static function sizes(): iterable
    {
        yield 'exactly the limit' => [true, 100, 10];
        yield 'one row too many' => [false, 100, 11];
        yield 'one row, too wide' => [false, 1001, 1];
        yield 'frames of an animation' => [false, 100, 5, 3];
        yield 'number that does not fit in an integer' => [false, \PHP_INT_MAX, 2];
        yield 'unknown dimensions' => [true, 0, 0];
    }

    #[DataProvider('sizes')]
    public function testLimitCountsAllPixels(bool $isAllowed, int $width, int $height, int $frames = 1): void
    {
        $limit = new PixelLimit(1000);
        if (!$isAllowed) {
            $this->expectException(RuntimeException::class);
        }

        $limit->check($width, $height, $frames);
        self::assertTrue($isAllowed);
    }

    public function testEnlargingIsLimitedAsWell(): void
    {
        $image = \imagecreatetruecolor(1000, 1);
        self::assertNotFalse($image);
        \ob_start();
        \imagepng($image);
        $transformer = new ImageTransformer(limit: new PixelLimit(1_000_000));
        $transformer->loadFromString((string) \ob_get_clean());

        self::assertSame(100, $transformer->resize(100, 100, 'stretch')->getHeight());

        $this->expectException(RuntimeException::class);
        $transformer->loadFromString((string) $transformer->getBlob('png'))->resize(2000, 2000);
    }

    public function testNarrowImageCannotBecomeHugeWhenItCoversTheTarget(): void
    {
        $image = \imagecreatetruecolor(1000, 1);
        self::assertNotFalse($image);
        \ob_start();
        \imagepng($image);
        $transformer = new ImageTransformer(limit: new PixelLimit(1_000_000));
        $transformer->loadFromString((string) \ob_get_clean());

        $this->expectException(RuntimeException::class);
        $transformer->resize(500, 500, 'cover');
    }
}
