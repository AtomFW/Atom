<?php

declare(strict_types=1);

namespace Atom\Permission;

use Attribute;

/**
 * Lets only people with all these permissions run an action: `#[RequirePermission('articles.edit')]`.
 *
 * Works on a controller, on its method and on a function given to a route. Requirements of parent controllers and of
 * an overridden method stay in force.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final readonly class RequirePermission
{
    /** @var list<string> */
    public array $permissions;

    public function __construct(string $permission, string ...$more)
    {
        $this->permissions = \array_map(PermissionPattern::assertName(...), [$permission, ...\array_values($more)]);
    }
}
