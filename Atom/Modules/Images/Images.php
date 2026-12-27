<?php

declare(strict_types=1);

namespace Atom\Modules\Images;

use Atom\Atom;
use Atom\Modules\Contract\Module;
use Psr\Log\LoggerInterface;

/**
 * Changes images (size, format, watermark) and reads or removes their metadata. The largest accepted image is set in
 * `config/filesystem.php` (`image.maxPixels`).
 *
 *     atom_module(Images::class)->transformer()->loadFromFile($path)
 */
final class Images extends Module
{
    public function transformer(): ImageTransformer
    {
        return new ImageTransformer(self::log());
    }

    public function metadata(): MetadataManager
    {
        return new MetadataManager(self::log());
    }

    private static function log(): ?LoggerInterface
    {
        return isset(Atom::$app) && isset(Atom::$app->log) ? Atom::$app->log : null;
    }
}
