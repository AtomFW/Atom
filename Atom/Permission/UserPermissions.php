<?php

declare(strict_types=1);

namespace Atom\Permission;

use Atom\Exception\ForbiddenException;
use Atom\Modules\UserAuth\UserModel;
use InvalidArgumentException;

/**
 * Questions about the permissions of one person or of a guest.
 *
 * `$about` is the thing the question concerns, given to the rule of the permission. `$in` is a place such as `forum:3`,
 * where roles may differ.
 */
final readonly class UserPermissions
{
    public function __construct(
        private Permissions $permissions,
        public ?UserModel $user,
    ) {
    }

    public function can(string $permission, mixed $about = null, string $in = ''): bool
    {
        return $this->decide($permission, $about, $in)->isAllowed;
    }

    public function cannot(string $permission, mixed $about = null, string $in = ''): bool
    {
        return !$this->can($permission, $about, $in);
    }

    /**
     * @param non-empty-list<string> $permissions
     */
    public function canAny(array $permissions, mixed $about = null, string $in = ''): bool
    {
        self::assertNotEmpty($permissions);

        return \array_any($permissions, fn(string $permission): bool => $this->can($permission, $about, $in));
    }

    /**
     * @param non-empty-list<string> $permissions
     */
    public function canAll(array $permissions, mixed $about = null, string $in = ''): bool
    {
        self::assertNotEmpty($permissions);

        return \array_all($permissions, fn(string $permission): bool => $this->can($permission, $about, $in));
    }

    /**
     * Stops the action with the status 403 when the permission is missing. The reason goes only to the log.
     *
     * @throws ForbiddenException
     */
    public function authorize(string $permission, mixed $about = null, string $in = ''): void
    {
        $decision = $this->decide($permission, $about, $in);
        if (!$decision->isAllowed) {
            $this->permissions->noteRefusal($this->user, $permission, $in, $decision);
            throw new ForbiddenException();
        }
    }

    /**
     * The answer with its reason, for administrators and logs.
     */
    public function decide(string $permission, mixed $about = null, string $in = ''): PermissionDecision
    {
        return $this->permissions->decideFor($this->user, $permission, $about, $in);
    }

    public function hasRole(string $role, string $in = ''): bool
    {
        return \in_array($role, $this->roles($in), true);
    }

    /**
     * With a key or a token there are no roles, because a question about a role would go around its limits.
     *
     * @return list<string> Roles of the person, also inherited ones
     */
    public function roles(string $in = ''): array
    {
        return $this->permissions->isLimited($this->user) ? [] : $this->permissions->grantsFor($this->user, $in)->roles;
    }

    /**
     * Answers for JavaScript, which may only hide buttons with them. The server must check every action itself.
     *
     * @param list<string> $permissions
     * @return array<string, bool>
     */
    public function answers(array $permissions, string $in = ''): array
    {
        $answers = [];
        foreach ($permissions as $permission) {
            $answers[$permission] = $this->can($permission, in: $in);
        }

        return $answers;
    }

    /**
     * @param array<array-key, string> $permissions
     */
    private static function assertNotEmpty(array $permissions): void
    {
        if ($permissions === []) {
            throw new InvalidArgumentException('Give at least one permission to check.');
        }
    }
}
