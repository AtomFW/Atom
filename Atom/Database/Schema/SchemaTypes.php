<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

use Atom\DataBase\Schema\Type\MySqlIntegerType;
use Atom\DataBase\Schema\Type\PointType;
use Atom\DataBase\Schema\Type\PreciseDateTimeType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Doctrine types added by Atom.
 */
final class SchemaTypes
{
    public const string POINT = 'atom_point';
    public const string TINYINT = 'atom_tinyint';
    public const string FLAG = 'atom_flag';
    public const string MEDIUMINT = 'atom_mediumint';

    /**
     * Name of the date and time type with `$precision` digits after the second.
     */
    public static function dateTime(int $precision = 3, bool $refreshesOnUpdate = false): string
    {
        return 'atom_datetime_' . $precision . ($refreshesOnUpdate ? '_refresh' : '');
    }

    /**
     * Makes the types available to Doctrine. Safe to call many times.
     */
    public static function register(): void
    {
        $registry = Type::getTypeRegistry();
        if ($registry->has(self::POINT)) {
            return;
        }

        $registry->register(self::TINYINT, new MySqlIntegerType('TINYINT'));
        $registry->register(self::FLAG, new MySqlIntegerType('TINYINT(1)'));
        $registry->register(self::MEDIUMINT, new MySqlIntegerType('MEDIUMINT'));
        foreach (\range(0, 6) as $precision) {
            $registry->register(self::dateTime($precision), new PreciseDateTimeType($precision));
            $registry->register(self::dateTime($precision, true), new PreciseDateTimeType($precision, true));
        }
        $registry->register(self::POINT, new PointType());
    }

    /**
     * Lets Doctrine read tables that contain spatial columns, which it does not know by itself.
     */
    public static function teach(AbstractPlatform $platform): void
    {
        self::register();

        foreach (['point', 'geometry', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection'] as $databaseType) {
            if (!$platform->hasDoctrineTypeMappingFor($databaseType)) {
                $platform->registerDoctrineTypeMapping($databaseType, self::POINT);
            }
        }
    }
}
