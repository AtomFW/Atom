<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;

/**
 * How text is compared, independent of the names each database uses for it.
 */
enum Collation
{
    /** Every character counts, UTF-8. */
    case Binary;

    /** Ignores letter case and accents, UTF-8. */
    case Insensitive;

    /** Letter case and accents count, UTF-8. */
    case Sensitive;

    /** Ignores letter case, accents count, UTF-8. */
    case CaseInsensitive;

    /** Every character counts, ASCII only: hashes, keys, codes. */
    case Ascii;

    /**
     * Name used by the database, or `null` for its default comparison.
     *
     * PostgreSQL has no built-in comparison that ignores letter case, and Oracle needs a server setting for it,
     * so there the text is compared exactly.
     *
     * @return non-empty-string|null
     */
    public function nameFor(AbstractPlatform $platform): ?string
    {
        return match (true) {
            $platform instanceof MariaDBPlatform => match ($this) {
                self::Binary, self::Sensitive => 'utf8mb4_bin',
                self::Insensitive, self::CaseInsensitive => 'utf8mb4_unicode_ci',
                self::Ascii => 'ascii_bin',
            },
            $platform instanceof AbstractMySQLPlatform => match ($this) {
                self::Binary => 'utf8mb4_0900_bin',
                self::Insensitive => 'utf8mb4_0900_ai_ci',
                self::Sensitive => 'utf8mb4_0900_as_cs',
                self::CaseInsensitive => 'utf8mb4_0900_as_ci',
                self::Ascii => 'ascii_bin',
            },
            $platform instanceof SQLitePlatform => match ($this) {
                self::Insensitive, self::CaseInsensitive => 'NOCASE',
                default => null,
            },
            $platform instanceof PostgreSQLPlatform => match ($this) {
                self::Binary, self::Ascii => 'C',
                default => null,
            },
            $platform instanceof SQLServerPlatform => match ($this) {
                self::Binary, self::Ascii => 'Latin1_General_100_BIN2',
                self::Insensitive => 'Latin1_General_100_CI_AI',
                self::Sensitive => 'Latin1_General_100_CS_AS',
                self::CaseInsensitive => 'Latin1_General_100_CI_AS',
            },
            default => null,
        };
    }
}
