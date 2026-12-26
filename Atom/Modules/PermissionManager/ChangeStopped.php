<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use RuntimeException;

/**
 * Undoes a correct change that was only a preview or has to wait for a second person.
 *
 * @internal
 */
final class ChangeStopped extends RuntimeException
{
    public function __construct(public readonly ?PermissionEffect $effect = null)
    {
        parent::__construct('The change was not kept.');
    }
}
