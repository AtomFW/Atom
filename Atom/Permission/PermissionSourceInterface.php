<?php

declare(strict_types=1);

namespace Atom\Permission;

use Atom\Modules\UserAuth\UserModel;

/**
 * Knows the roles and permissions of people. Replace it with `Permissions::useSource()` to keep them in another place.
 */
interface PermissionSourceInterface
{
    /**
     * It is asked once per person and request. An exception means that access is refused, so throw it when the data
     * cannot be read; never return an empty sheet, because it would also lose the refusals.
     *
     * @param UserModel|null $user Null for a visitor who is not signed in
     */
    public function sheetOf(?UserModel $user): PermissionSheet;

    /**
     * Roles and permissions known to the application.
     */
    public function book(): RoleBook;
}
