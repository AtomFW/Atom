<?php

declare(strict_types=1);

namespace App\Atpi;

use Atom\Config\DotConfig;
use Atom\Config\Settings;

/**
 * Główny punkt wejścia konsoli ATPI obsługujący połączenia i komendy API.
 */
final readonly class ConsoleKernel
{
    public function version(): string
    {
        return 'Atom ATPI ' . Settings::text(DotConfig::get('atom.core.version', 'unknown')) . ' (PHP 8.6.0+)';
    }
}
