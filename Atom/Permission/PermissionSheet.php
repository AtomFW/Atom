<?php

declare(strict_types=1);

namespace Atom\Permission;

/**
 * Everything given to one person, from which `grants()` picks what counts in a given place and at a given time.
 */
final readonly class PermissionSheet
{
    /**
     * @param list<AssignedRole> $roles
     * @param list<AssignedRule> $rules
     */
    public function __construct(
        public RoleBook $book,
        public array $roles = [],
        public array $rules = [],
    ) {
    }

    /**
     * @param string $scope Place such as `forum:3`; what was given without a place counts everywhere
     * @param int|null $at Unix time, now by default
     */
    public function grants(string $scope = '', ?int $at = null): PermissionGrants
    {
        $at ??= \time();
        $counts = static fn(AssignedRole|AssignedRule $given): bool => ($given->scope === '' || $given->scope === $scope)
            && ($given->expiresAt === null || $given->expiresAt > $at);
        $roles = \array_filter($this->roles, $counts);
        $rules = \array_filter($this->rules, $counts);

        $fromRoles = $this->book->grantsOf(\array_values(\array_map(static fn(AssignedRole $given): string => $given->role, $roles)));
        $allow = $deny = [];
        foreach ($rules as $rule) {
            if ($rule->isAllowed) {
                $allow[$rule->pattern] = 'a rule of this person';
            } else {
                $deny[$rule->pattern] = 'a rule of this person';
            }
        }

        $ends = \array_filter(\array_map(static fn(AssignedRole|AssignedRule $given): ?int => $given->expiresAt, [...$roles, ...$rules]));

        return new PermissionGrants(
            $fromRoles->roles,
            $fromRoles->allow + $allow,
            $fromRoles->deny + $deny,
            $fromRoles->isSuper,
            $ends === [] ? null : \min($ends),
        );
    }
}
