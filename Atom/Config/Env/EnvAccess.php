<?php

declare(strict_types=1);

namespace Atom\Config\Env;

/**
 * What agents and the `env:*` commands may do with one environment variable.
 */
enum EnvAccess: string
{
    case Denied = 'denied';
    case ReadOnly = 'read-only';
    case Writable = 'writable';
}
