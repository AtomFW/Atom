<?php

declare(strict_types=1);

namespace Atom\Permission;

/**
 * Permission or refusal given directly to one person, perhaps only in one place or only for some time.
 */
final readonly class AssignedRule
{
    public function __construct(
        public string $pattern,
        public bool $isAllowed,
        public string $scope = '',
        public ?int $expiresAt = null,
    ) {
    }
}
