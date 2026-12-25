<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Logical column types that `SchemaCompiler` turns into the types of a given database.
 */
enum ColumnKind
{
    case TinyInteger;
    case SmallInteger;
    case MediumInteger;
    case Integer;
    case BigInteger;

    /** Number 0 or 1. A number on every database, so `column = 1` always works. */
    case Flag;
    case Decimal;
    case Double;
    case Char;
    case String;
    case Text;
    case Binary;
    case VarBinary;
    case DateTime;
    case Json;
    case Point;

    public function isInteger(): bool
    {
        return match ($this) {
            self::TinyInteger, self::SmallInteger, self::MediumInteger, self::Integer, self::BigInteger, self::Flag => true,
            default => false,
        };
    }

    public function isText(): bool
    {
        return match ($this) {
            self::Char, self::String, self::Text => true,
            default => false,
        };
    }
}
