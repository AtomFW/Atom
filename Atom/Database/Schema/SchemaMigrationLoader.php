<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Reads migrations stored as `<name>.schema.php`.
 */
final class SchemaMigrationLoader
{
    public const string SUFFIX = '.schema.php';

    /**
     * Name of the migration kept in the file, or `null` when it is a file of another kind.
     */
    public static function nameOf(string $fileName): ?string
    {
        return \str_ends_with($fileName, self::SUFFIX) && $fileName !== self::SUFFIX
            ? \substr($fileName, 0, -\strlen(self::SUFFIX))
            : null;
    }

    public static function load(string $file): SchemaMigration
    {
        $migration = (static fn(): mixed => require $file)();
        if (!$migration instanceof SchemaMigration) {
            throw new \RuntimeException("Migration file '{$file}' must return an object that implements " . SchemaMigration::class . '.');
        }

        return $migration;
    }
}
