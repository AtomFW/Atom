<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema\DefaultValue;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\DefaultExpression;

/**
 * Current UTC time as a column default.
 *
 * MySQL uses the time zone of the connection, which Atom sets to UTC.
 */
final readonly class CurrentTimestampDefault implements DefaultExpression
{
    public function __construct(private int $precision = 3)
    {
    }

    #[\Override]
    public function toSQL(AbstractPlatform $platform): string
    {
        $fraction = $this->precision > 0 ? "({$this->precision})" : '';

        return match (true) {
            $platform instanceof AbstractMySQLPlatform => 'CURRENT_TIMESTAMP' . $fraction,
            $platform instanceof SQLitePlatform => $this->precision > 0
                ? "(STRFTIME('%Y-%m-%d %H:%M:%f', 'now'))"
                : 'CURRENT_TIMESTAMP',
            $platform instanceof PostgreSQLPlatform => "(CURRENT_TIMESTAMP({$this->precision}) AT TIME ZONE 'UTC')",
            $platform instanceof SQLServerPlatform => 'SYSUTCDATETIME()',
            $platform instanceof OraclePlatform => 'SYS_EXTRACT_UTC(SYSTIMESTAMP)',
            default => $platform->getCurrentTimestampSQL(),
        };
    }
}
