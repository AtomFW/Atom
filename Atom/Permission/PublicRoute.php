<?php

declare(strict_types=1);

namespace Atom\Permission;

use Attribute;

/**
 * Says that a route deliberately needs no permission, because everybody may use it or the action checks the visitor
 * itself. It changes nothing in access: only the command `route:review` stops asking about the route.
 *
 * Works in the same places as `#[RequirePermission]`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final readonly class PublicRoute
{
}
