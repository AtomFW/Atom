<?php

declare(strict_types=1);

namespace Atom\Modules\Queue\Tasks;

use Atom\Modules\Queue\TaskInterface;

/**
 * Immutable image resize task DTO.
 */
final readonly class ImageResizeTask implements TaskInterface
{
    public function __construct(
        public string $sourcePath,
        public string $destPath,
        public int $width,
        public int $height,
        public int $quality = 90,
    ) {
    }
}
