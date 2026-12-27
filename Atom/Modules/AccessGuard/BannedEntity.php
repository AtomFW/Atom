<?php

declare(strict_types=1);

namespace Atom\Modules\AccessGuard;

/**
 * What a row of `connections_banned` bans. The numbers are the ones that `at0012_insert_allowed_values` gives to the list
 * `connections_banned.entity_type_id`; they are written here, because bans are checked before anything else is ready.
 */
enum BannedEntity: int
{
    case Ip = 1;
    case Fingerprint = 2;
    case IpRange = 4;
    case UserAgent = 5;
}
