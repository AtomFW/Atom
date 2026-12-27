<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema\Type;

use Atom\DataBase\Row;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;

/**
 * Point with two coordinates, written and read in PHP as `[x, y]`.
 *
 * MySQL, MariaDB, PostgreSQL and SQL Server use their own point types, other databases store the text `POINT(x y)`.
 */
final class PointType extends Type
{
    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof AbstractMySQLPlatform, $platform instanceof PostgreSQLPlatform => 'POINT',
            $platform instanceof SQLServerPlatform => 'GEOMETRY',
            default => $platform->getStringTypeDeclarationSQL(['length' => 64]),
        };
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!\is_array($value) || !\is_numeric($value[0] ?? null) || !\is_numeric($value[1] ?? null)) {
            throw InvalidType::new($value, self::class, ['null', 'array{float, float}']);
        }

        $x = self::number((float) $value[0]);
        $y = self::number((float) $value[1]);

        return $platform instanceof PostgreSQLPlatform ? "({$x},{$y})" : "POINT({$x} {$y})";
    }

    #[\Override]
    public function convertToDatabaseValueSQL(string $sqlExpr, AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof AbstractMySQLPlatform => "ST_PointFromText({$sqlExpr})",
            $platform instanceof PostgreSQLPlatform => "CAST({$sqlExpr} AS POINT)",
            $platform instanceof SQLServerPlatform => "geometry::STGeomFromText({$sqlExpr}, 0)",
            default => $sqlExpr,
        };
    }

    #[\Override]
    public function convertToPHPValueSQL(string $sqlExpr, AbstractPlatform $platform): string
    {
        return $platform instanceof SQLServerPlatform ? "{$sqlExpr}.STAsText()" : $sqlExpr;
    }

    /**
     * @return array{float, float}|null
     */
    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        if ($value === null) {
            return null;
        }

        return self::coordinates(Row::toString($value)) ?? throw InvalidType::new($value, self::class, ['POINT(x y)', '(x,y)']);
    }

    /**
     * Reads the text forms and the internal form of MySQL (4 bytes of the coordinate system, then WKB).
     *
     * @return array{float, float}|null
     */
    public static function coordinates(string $text): ?array
    {
        if (\preg_match('/^\s*(?:POINT\s*)?\(\s*([-+0-9.eE]+)[\s,]+([-+0-9.eE]+)\s*\)\s*$/i', $text, $m) === 1) {
            return [(float) $m[1], (float) $m[2]];
        }

        if (\strlen($text) === 25 && \in_array($text[4], ["\x00", "\x01"], true)) {
            $format = $text[4] === "\x01" ? 'e2' : 'E2';
            /** @var array{1: float, 2: float} $pair */
            $pair = \unpack($format, $text, 9);

            return [$pair[1], $pair[2]];
        }

        return null;
    }

    private static function number(float $value): string
    {
        if (!\is_finite($value)) {
            throw new \InvalidArgumentException('A point needs finite coordinates.');
        }

        return (string) \json_encode($value, \JSON_THROW_ON_ERROR);
    }
}
