<?php

declare(strict_types=1);

namespace Atom\Permission;

use InvalidArgumentException;

/**
 * Names of permissions: `articles.edit`, and patterns that stand for many of them: `articles.*` and `*`.
 */
final class PermissionPattern
{
    public const int MAX_LENGTH = 120;

    private const string NAME = '[a-z][a-z0-9_-]*(?:\.[a-z0-9][a-z0-9_-]*)*';

    /**
     * @throws InvalidArgumentException When it is not a name of one permission
     */
    public static function assertName(string $name): string
    {
        if (\strlen($name) > self::MAX_LENGTH || \preg_match('/^' . self::NAME . '$/D', $name) !== 1) {
            throw new InvalidArgumentException(
                "\"{$name}\" is not a name of a permission. Use small letters, digits, _ and -, with a letter first and dots between the parts, for example articles.edit.",
            );
        }

        return $name;
    }

    /**
     * @throws InvalidArgumentException When it is neither a name nor a pattern such as `articles.*`
     */
    public static function assertPattern(string $pattern): string
    {
        if ($pattern !== '*') {
            self::assertName(\str_ends_with($pattern, '.*') ? \substr($pattern, 0, -2) : $pattern);
        }

        return $pattern;
    }

    /**
     * Tells whether everything that `$narrow` stands for is also in `$wide`.
     */
    public static function contains(string $wide, string $narrow): bool
    {
        return $wide === '*'
            || $wide === $narrow
            || (\str_ends_with($wide, '.*') && \str_starts_with($narrow, \substr($wide, 0, -1)));
    }

    /**
     * Every pattern that includes the permission, from the most exact one.
     *
     * @return non-empty-list<string> For `shop.orders.edit`: itself, `shop.orders.*`, `shop.*`, `*`
     */
    public static function including(string $name): array
    {
        $patterns = [$name];
        while (($dot = \strrpos($name, '.')) !== false) {
            $name = \substr($name, 0, $dot);
            $patterns[] = $name . '.*';
        }
        $patterns[] = '*';

        return $patterns;
    }
}
