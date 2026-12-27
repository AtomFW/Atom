<?php

declare(strict_types=1);

namespace Atom\Permission;

use Atom\AllowedValue\AllowedList;
use Atom\DataBase\Row;
use Atom\User\UserModel;
use Closure;
use LogicException;
use Override;

/**
 * Permissions from `config/permission.php`. The role of a person is in the column `role_id` of the table `users`,
 * unless the model says otherwise in `UserModel::roleNames()`. Values of other columns, such as the status of the account,
 * may give further roles (`automaticRoles`).
 */
final readonly class ConfigPermissionSource implements PermissionSourceInterface
{
    /**
     * @param (Closure(string): ?AllowedList)|null $lists Gives a list from `allowed_values`; null without a database
     */
    public function __construct(
        private RoleBook $book = new RoleBook(),
        private ?Closure $lists = null,
    ) {
    }

    #[Override]
    public function book(): RoleBook
    {
        return $this->book;
    }

    #[Override]
    public function sheetOf(?UserModel $user): PermissionSheet
    {
        return new PermissionSheet($this->book, \array_map(
            static fn(string $role): AssignedRole => new AssignedRole($role),
            $this->rolesOf($user),
        ));
    }

    /**
     * @return list<string>
     */
    public function rolesOf(?UserModel $user): array
    {
        if ($user === null) {
            return [$this->book->guestRole];
        }

        $values = \get_object_vars($user);

        return $this->withCommonRoles(
            $user->roleNames() ?? $this->mainRole($values['roleId'] ?? null),
            static function (string $column) use ($values, $user): mixed {
                $property = \lcfirst(\str_replace('_', '', \ucwords($column, '_')));

                return \array_key_exists($property, $values)
                    ? $values[$property]
                    : throw new LogicException($user::class . " has no property \${$property}, which \"automaticRoles\" in config/permission.php needs.");
            },
        );
    }

    /**
     * Adds the roles that nobody gives by hand: the one of every signed-in person and the ones from `automaticRoles`.
     *
     * @param list<string> $roles
     * @param Closure(string): mixed $read Gives the value of a column of the table `users`
     * @return list<string>
     */
    public function withCommonRoles(array $roles, Closure $read): array
    {
        foreach ($this->book->automaticRoles as $list => $byValue) {
            $id = $read(\substr($list, \strlen('users.')));
            if ($id === null) {
                continue;
            }
            $id = Row::toInt($id);
            $values = $this->list($list) ?? throw new LogicException('"automaticRoles" in config/permission.php need a database.');
            // A misspelt name and a number from outside the list throw an exception, because a refusal could be lost.
            foreach ($byValue as $name => $role) {
                if ($values->id($name) === $id) {
                    $roles[] = $role;
                }
            }
            $values->key($id);
        }

        return \array_values(\array_unique([...$roles, $this->book->signedInRole]));
    }

    /**
     * Values that give one of these roles by `automaticRoles`.
     *
     * @param array<array-key, string> $roles
     * @return array<string, list<int>> Column of the table `users` => numbers
     */
    public function automaticValues(array $roles): array
    {
        $ids = [];
        foreach ($this->book->automaticRoles as $list => $byValue) {
            foreach (\array_intersect($byValue, $roles) as $name => $role) {
                $ids[\substr($list, \strlen('users.'))][] = $this->list($list)?->id((string) $name)
                    ?? throw new LogicException('"automaticRoles" in config/permission.php need a database.');
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function mainRole(mixed $id): array
    {
        $role = \is_numeric($id) ? $this->list('users.role_id')?->find((int) $id) : null;

        return $role?->isActive === true ? [$role->key] : [];
    }

    private function list(string $name): ?AllowedList
    {
        return $this->lists === null ? null : ($this->lists)($name);
    }
}
