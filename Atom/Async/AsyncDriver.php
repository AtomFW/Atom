<?php

declare(strict_types=1);

namespace Atom\Async;

/**
 * Execution backend driver for `Atom\Async\Async`.
 */
enum AsyncDriver: string
{
    case Auto = 'auto';
    case Swoole = 'swoole';
    case OpenSwoole = 'openswoole';
    case Fiber = 'fiber';

    public function isSwooleFamily(): bool
    {
        return $this === self::Swoole || $this === self::OpenSwoole;
    }
}
