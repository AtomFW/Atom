<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Modules\UserAuth\UserModel;
use Atom\Permission\AssignedRole;
use Atom\Permission\AssignedRule;
use Atom\Permission\ConfigPermissionSource;
use Atom\Permission\PermissionSheet;
use Atom\Permission\PermissionSourceInterface;
use Atom\Permission\RoleBook;
use Override;

/**
 * Permissions from the configuration together with the ones from the database. Refusals from both places count.
 */
final readonly class DatabasePermissionSource implements PermissionSourceInterface
{
    public function __construct(
        private ConfigPermissionSource $configured,
        private AccessStore $store,
        private PermissionParts $parts,
    ) {
    }

    #[Override]
    public function sheetOf(?UserModel $user): PermissionSheet
    {
        return $this->sheet($this->configured->rolesOf($user), $user === null ? null : PermissionActor::idOf($user));
    }

    /**
     * Permissions of a person known only by the number, as in the terminal.
     */
    public function sheetOfId(int $userId): PermissionSheet
    {
        $mainRole = $this->store->mainRole($userId);
        $columns = \array_map(
            static fn(string $list): string => \substr($list, \strlen('users.')),
            \array_keys($this->configuredBook()->automaticRoles),
        );
        $values = $this->store->valuesOf($userId, $columns);

        return $this->sheet(
            $this->configured->withCommonRoles($mainRole === null ? [] : [$mainRole], static fn(string $column): mixed => $values[$column] ?? null),
            $userId,
        );
    }

    /**
     * @param array<array-key, string> $roles
     * @return array<string, list<int>> Column of the table of people => numbers that give one of these roles
     */
    public function automaticValues(array $roles): array
    {
        return $this->configured->automaticValues($roles);
    }

    public function configuredBook(): RoleBook
    {
        return $this->configured->book();
    }

    /**
     * Roles that exist: from the configuration, the table `allowed_values` and the ones made in the application.
     *
     * @return list<string>
     */
    public function roleNames(): array
    {
        return \array_values(\array_unique([
            ...$this->configuredBook()->names(),
            ...\array_keys($this->store->listedRoles()),
            ...($this->parts->roles ? \array_keys($this->store->roles()) : []),
        ]));
    }

    /**
     * Roles switched off in the table `allowed_values`. Nobody has them until they are switched on again.
     *
     * @return list<string>
     */
    public function switchedOffRoles(): array
    {
        return \array_keys(\array_filter($this->store->listedRoles(), static fn(array $role): bool => !$role['is_active']));
    }

    #[Override]
    public function book(): RoleBook
    {
        $book = $this->configured->book();
        if (!$this->parts->roles) {
            return $book;
        }

        $roles = $this->store->roleRules();
        foreach ($this->store->roles() as $name => $role) {
            $roles[$name]['inherits'] = $role['inherits'];
            foreach ($role['inherits'] as $parent) {
                // A role removed from the configuration gives nothing, but must not stop the application.
                $roles[$parent] ??= [];
            }
        }

        return $roles === [] ? $book : $book->with($roles);
    }

    /**
     * @param list<string> $mainRoles
     */
    private function sheet(array $mainRoles, ?int $userId): PermissionSheet
    {
        $roles = \array_map(static fn(string $role): AssignedRole => new AssignedRole($role), $mainRoles);
        $rules = [];
        if ($userId !== null && $this->parts->userRoles) {
            $given = $this->inUse($this->store->userRoles($userId));
            $off = $given === [] ? [] : $this->switchedOffRoles();
            $roles = [...$roles, ...\array_filter($given, static fn(AssignedRole $one): bool => !\in_array($one->role, $off, true))];
        }
        if ($userId !== null && $this->parts->userRules) {
            $rules = $this->inUse($this->store->userRules($userId));
        }

        return new PermissionSheet($this->book(), $roles, $rules);
    }

    /**
     * @template T of AssignedRole|AssignedRule
     * @param list<array{given: T, ...}> $rows
     * @return list<T>
     */
    private function inUse(array $rows): array
    {
        $given = \array_column($rows, 'given');

        return $this->parts->scopes
            ? $given
            : \array_values(\array_filter($given, static fn(AssignedRole|AssignedRule $one): bool => $one->scope === ''));
    }
}
