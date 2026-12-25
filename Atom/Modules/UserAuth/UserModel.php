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
}
