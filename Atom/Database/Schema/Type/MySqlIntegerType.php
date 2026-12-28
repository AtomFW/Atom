<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema\Type;

use Atom\DataBase\Row;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\PhpIntegerMappingType;
use Doctrine\DBAL\Types\Type;

/**
 * Integer sizes known only to MySQL and MariaDB (`TINYINT`, `TINYINT(1)`, `MEDIUMINT`).
 */
final class MySqlIntegerType extends Type implements PhpIntegerMappingType
{
    public function __construct(private readonly string $declaration)
    {
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $this->declaration
            . (($column['unsigned'] ?? false) === true ? ' UNSIGNED' : '')
            . (($column['autoincrement'] ?? false) === true ? ' AUTO_INCREMENT' : '');
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?int
    {
        return $value === null ? null : Row::toInt($value);
    }

    #[\Override]
    public function getBindingType(): ParameterType
    {
        return ParameterType::INTEGER;
    }
}
