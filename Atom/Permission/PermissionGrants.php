<?php

declare(strict_types=1);

namespace Atom\Permission;

/**
 * Everything one person or role is allowed and refused at a given moment and place.
 *
 * What is not allowed is refused, and a refusal always wins over a permission.
 */
final readonly class PermissionGrants
{
    /**
     * @param list<string> $roles Also inherited ones
     * @param array<string, string> $allow Pattern => where it comes from
     * @param array<string, string> $deny Pattern => where it comes from
     * @param bool $isSuper Allowed everything, no refusal applies
     * @param int|null $validUntil Unix time when some part of it ends
     */
    public function __construct(
        public array $roles = [],
        public array $allow = [],
        public array $deny = [],
        public bool $isSuper = false,
        public ?int $validUntil = null,
    ) {
    }

    public function decide(string $permission): PermissionDecision
    {
        if ($this->isSuper) {
            return new PermissionDecision(true, 'a role without limits');
        }

        $patterns = PermissionPattern::including($permission);
        foreach ($patterns as $pattern) {
            if (isset($this->deny[$pattern])) {
                return new PermissionDecision(false, "{$pattern} is refused by {$this->deny[$pattern]}");
            }
        }
        foreach ($patterns as $pattern) {
            if (isset($this->allow[$pattern])) {
                return new PermissionDecision(true, "{$pattern} is allowed by {$this->allow[$pattern]}");
            }
        }

        return new PermissionDecision(false, 'nothing allows it');
    }

    /**
     * Tells whether the holder of these grants can do everything that the holder of the other ones can.
     *
     * Two narrow permissions are not taken for a pattern, even when no other permission exists today: `articles.*`
     * also includes permissions added later.
     */
    public function covers(self $other): bool
    {
        if ($this->isSuper) {
            return true;
        }
        if ($other->isSuper) {
            return false;
        }

        foreach (\array_keys($other->allow) as $pattern) {
            if (self::isWithin($pattern, $other->deny)) {
                continue;
            }
            if (!self::isWithin($pattern, $this->allow)) {
                return false;
            }
            foreach (\array_keys($this->deny) as $refused) {
                $common = match (true) {
                    PermissionPattern::contains($refused, $pattern) => $pattern,
                    PermissionPattern::contains($pattern, $refused) => $refused,
                    default => null,
                };
                if ($common !== null && !self::isWithin($common, $other->deny)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, string> $patterns
     */
    private static function isWithin(string $pattern, array $patterns): bool
    {
        return \array_any($patterns, static fn(string $from, string $wide): bool => PermissionPattern::contains($wide, $pattern));
    }
}
