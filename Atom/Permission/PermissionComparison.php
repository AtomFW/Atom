<?php

declare(strict_types=1);

namespace Atom\Permission;

/**
 * What somebody gains when their grants change.
 */
final class PermissionComparison
{
    /**
     * @param list<string> $known All permissions of the application; when empty, patterns such as `articles.*` are given
     * @return list<string> Permissions that `$after` allows and `$before` does not; `*` for a role without limits
     */
    public static function gained(PermissionGrants $before, PermissionGrants $after, array $known = []): array
    {
        if ($before->isSuper) {
            return [];
        }
        if ($after->isSuper) {
            return ['*'];
        }

        $names = $known !== [] ? $known : \array_filter(
            // A pattern allowed before may gain only what is no longer refused.
            [...\array_keys($after->allow), ...\array_keys(\array_diff_key($before->deny, $after->deny))],
            static fn(string $pattern): bool => self::isWithin($pattern, $after->allow)
                && (!self::isWithin($pattern, $before->allow) || self::isWithin($pattern, $before->deny)),
        );
        $gained = \array_values(\array_unique(\array_filter(
            $names,
            static fn(string $name): bool => self::allows($after, $name) && !self::allows($before, $name),
        )));
        \sort($gained);

        return $gained;
    }

    /**
     * Tells whether the change gives anything out of the given patterns.
     *
     * @param list<string> $patterns
     */
    public static function gainsAnyOf(array $patterns, PermissionGrants $before, PermissionGrants $after): bool
    {
        if ($patterns === [] || $before->isSuper) {
            return false;
        }
        if ($after->isSuper) {
            return true;
        }

        foreach (\array_keys($after->allow) as $allowed) {
            foreach ($patterns as $pattern) {
                $common = match (true) {
                    PermissionPattern::contains($pattern, $allowed) => $allowed,
                    PermissionPattern::contains($allowed, $pattern) => $pattern,
                    default => null,
                };
                if ($common !== null && !$before->covers(new PermissionGrants(allow: [$common => ''], deny: $after->deny))) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function allows(PermissionGrants $grants, string $pattern): bool
    {
        return self::isWithin($pattern, $grants->allow) && !self::isWithin($pattern, $grants->deny);
    }

    /**
     * @param array<string, string> $patterns
     */
    private static function isWithin(string $pattern, array $patterns): bool
    {
        return \array_any($patterns, static fn(string $from, string $wide): bool => PermissionPattern::contains($wide, $pattern));
    }
}
