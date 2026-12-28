<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema\Type;

use Atom\DataBase\Row;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;

/**
 * UTC date and time with a chosen number of digits after the second.
 *
 * The number of digits is a part of the type itself, because Doctrine describes date columns without it.
 */
final class PreciseDateTimeType extends Type
{
    public function __construct(
        private readonly int $precision,
        private readonly bool $refreshesOnUpdate = false,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $fraction = $this->precision > 0 ? "({$this->precision})" : '';

        return match (true) {
            $platform instanceof AbstractMySQLPlatform => 'DATETIME' . $fraction
                . ($this->refreshesOnUpdate ? ' ON UPDATE CURRENT_TIMESTAMP' . $fraction : ''),
            $platform instanceof PostgreSQLPlatform => "TIMESTAMP({$this->precision}) WITHOUT TIME ZONE",
            $platform instanceof SQLServerPlatform => "DATETIME2({$this->precision})",
            $platform instanceof OraclePlatform => "TIMESTAMP({$this->precision})",
            default => $platform->getDateTimeTypeDeclarationSQL($column),
        };
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null || \is_string($value)) {
            return $value;
        }

        if (!$value instanceof \DateTimeInterface) {
            throw InvalidType::new($value, self::class, ['null', 'string', \DateTimeInterface::class]);
        }

        $text = \DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.u');

        return \substr($text, 0, $this->precision > 0 ? 20 + $this->precision : 19);
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if ($value === null || $value instanceof \DateTimeImmutable) {
            return $value;
        }

        $text = Row::toString($value);
        try {
            return new \DateTimeImmutable($text, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            throw InvalidFormat::new($text, self::class, 'Y-m-d H:i:s.u', $e);
        }
    }
}
