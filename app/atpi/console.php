<?php

declare(strict_types=1);

namespace App\Atpi;

use Atom\Config\DotConfig;

/**
 * Główny punkt wejścia konsoli ATPI obsługujący połączenia i komendy API.
 */
final readonly class ConsoleKernel
{
    public function version(): string
    {
        return 'Atom ATPI ' . (string) DotConfig::get('atom.core.version', 'unknown') . ' (PHP 8.6.0+)';
    }
}
