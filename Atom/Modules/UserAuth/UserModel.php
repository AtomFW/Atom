<?php

declare(strict_types=1);

namespace Atom\Modules\UserAuth;

use Atom\DataBase\DbModel;

/**
 * Abstract base model for authenticated user entities managed by the `UserAuth` module.
 */
abstract class UserModel extends DbModel
{
    abstract public function getDisplayName(): string;

    /**
     * Override it to keep out suspended or banned accounts. It is checked at login and on every request of a signed-in
     * user, so a block works at once.
     */
    public function isAllowedToSignIn(): bool
    {
        return true;
    }

    /**
     * Hash of the password, needed for typing it again before sensitive operations (`PasswordConfirmation`). Override it
     * in the model that keeps the password.
     */
    public function passwordHash(): ?string
    {
        return null;
    }

    /**
     * Roles of the person. Override it when they are not in the column `role_id`.
     *
     * @return list<string>|null Null means that the role comes from `role_id` and the table `allowed_values`
     */
    public function roleNames(): ?array
    {
        return null;
    }
}
