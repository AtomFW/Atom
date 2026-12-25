<?php

declare(strict_types=1);

namespace Atom\Config\Env;

/**
 * Access level of one variable together with the human-readable reason of the restriction.
 */
final readonly class EnvRule
{
    public function __construct(
        public EnvAccess $access,
        public string $reason = '',
    ) {
    }
}
