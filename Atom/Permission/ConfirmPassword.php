<?php

declare(strict_types=1);

namespace Atom\Permission;

use Attribute;

/**
 * Lets a person run an action only when they typed their password a moment ago (`passwordConfirmation` in
 * `config/auth.php`), so a computer left unlocked or a stolen session is not enough.
 *
 * Works in the same places as `#[RequirePermission]`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final readonly class ConfirmPassword
{
}
