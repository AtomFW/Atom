<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

/**
 * @internal
 */
enum ChangeMode
{
    /** The change is made, or waits when it needs a second person. */
    case Make;

    /** Only shows the effect. */
    case Preview;

    /** A second person has already agreed. */
    case Approved;
}
