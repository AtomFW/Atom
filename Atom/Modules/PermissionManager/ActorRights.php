<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Modules\UserAuth\UserModel;
use Atom\Permission\PermissionSheet;
use Closure;

/**
 * What the person who makes a change may do, always read again from the database.
 */
final readonly class ActorRights
{
    /**
     * @param (Closure(int): ?UserModel)|null $loadUser Loads a person, whose model may give its own roles
     */
    public function __construct(
        public PermissionActor $actor,
        private AccessStore $store,
        private DatabasePermissionSource $source,
        private ?Closure $loadUser = null,
    ) {
    }

    public function of(PermissionActor $actor): self
    {
        return clone($this, ['actor' => $actor]);
    }

    /**
     * Rules from the code of the application do not count here.
     *
     * @return PermissionSheet|null Everything the actor has; null for a trusted one
     * @throws PermissionChangeException When the actor does not have the permission in the place
     */
    public function assertMay(string $permission, string $scope = ''): ?PermissionSheet
    {
        if ($this->actor->userId === null) {
            return null;
        }

        return $this->sheetWith($permission, $scope)
            ?? throw PermissionChangeException::forbidden("This needs the permission {$permission}" . ($scope === '' ? '.' : " in {$scope}."));
    }

    public function may(string $permission, string $scope = ''): bool
    {
        return $this->actor->userId === null || $this->sheetWith($permission, $scope) !== null;
    }

    /**
     * Everything given to any person.
     */
    public function sheetOf(int $userId): PermissionSheet
    {
        $user = $this->load($userId);

        return $user === null ? $this->source->sheetOfId($userId) : $this->source->sheetOf($user);
    }

    public function assertUserExists(int $userId): void
    {
        if ($userId <= 0 || !$this->store->userExists($userId)) {
            throw PermissionChangeException::notFound('This person does not exist.');
        }
    }

    private function sheetWith(string $permission, string $scope): ?PermissionSheet
    {
        $id = (int) $this->actor->userId;
        if (!$this->store->userExists($id) || $this->load($id)?->isAllowedToSignIn() === false) {
            return null;
        }
        $sheet = $this->sheetOf($id);

        return $sheet->grants($scope)->decide($permission)->isAllowed ? $sheet : null;
    }

    private function load(int $userId): ?UserModel
    {
        return $this->loadUser === null ? null : ($this->loadUser)($userId);
    }
}
