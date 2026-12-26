<?php

declare(strict_types=1);

namespace Atom\Permission;

/**
 * Role given to one person, perhaps only in one place (`forum:3`) or only for some time.
 */
final readonly class AssignedRole
{
    public function __construct(
        public string $role,
        public string $scope = '',
        public ?int $expiresAt = null,
    ) {
    }
}
