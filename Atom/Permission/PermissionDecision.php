<?php

declare(strict_types=1);

namespace Atom\Permission;

/**
 * Answer to a question about a permission, with the reason for logs and administrators. Do not show it to visitors.
 */
final readonly class PermissionDecision
{
    public function __construct(
        public bool $isAllowed,
        public string $reason,
    ) {
    }
}
