<?php

declare(strict_types=1);

namespace Atom\Modules\Contract;

use Atom\Atom;
use Atom\Terminal\Terminal;
use Override;

/**
 * Base of a module that needs only some of the hooks. The name of the class is the name of its folder in `Atom/Modules`.
 *
 * A module is created with every request, so its constructor must be cheap: create services on first use.
 */
abstract class Module implements AtomModuleInterface
{
    public const string VERSION = '1.0.0';

    #[Override]
    public function getName(): string
    {
        return \basename(\strtr(static::class, '\\', '/'));
    }

    #[Override]
    public function getVersion(): string
    {
        return static::VERSION;
    }

    #[Override]
    public function dependencies(): array
    {
        return [];
    }

    #[Override]
    public function boot(Atom $app): void
    {
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return $terminal;
    }
}
