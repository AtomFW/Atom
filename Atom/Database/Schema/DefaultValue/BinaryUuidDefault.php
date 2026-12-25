<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema\DefaultValue;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\DefaultExpression;

/**
 * New unique identifier (16 bytes) as a column default.
 */
final readonly class BinaryUuidDefault implements DefaultExpression
{
    #[\Override]
    public function toSQL(AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof MariaDBPlatform => "(UNHEX(REPLACE(UUID(), '-', '')))",
            $platform instanceof SQLitePlatform => '(RANDOMBLOB(16))',
            $platform instanceof PostgreSQLPlatform => '(uuid_send(gen_random_uuid()))',
            $platform instanceof SQLServerPlatform => '(CONVERT(BINARY(16), NEWID()))',
            $platform instanceof OraclePlatform => 'SYS_GUID()',
            default => '(UUID_TO_BIN(UUID()))',
        };
    }
}
