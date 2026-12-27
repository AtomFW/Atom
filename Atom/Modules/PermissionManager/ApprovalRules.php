<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Config\Settings;
use Atom\Permission\PermissionComparison;
use Atom\Permission\PermissionGrants;
use Atom\Permission\PermissionPattern;
use Atom\Permission\RoleBook;

/**
 * Which changes wait until a second person agrees (`approval` in `config/permission.php`).
 */
final readonly class ApprovalRules
{
    /**
     * @param list<string> $roles Giving one of these roles or changing what it may do
     * @param list<string> $permissions Giving any of these permissions, such as `payments.*`
     * @param int $hours How long a request waits
     */
    public function __construct(
        public array $roles = [],
        public array $permissions = [],
        public int $hours = 72,
    ) {
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $names = static fn(mixed $names): array => \array_values(\array_diff(
            \array_map(\trim(...), \is_array($names) ? Settings::texts($names) : \explode(',', Settings::text($names))),
            [''],
        ));

        return new self(
            \array_map(RoleBook::assertRole(...), $names($config['roles'] ?? '')),
            \array_map(PermissionPattern::assertPattern(...), $names($config['permissions'] ?? '')),
            \max(1, Settings::of($config)->int('hours', 72)),
        );
    }

    /**
     * Tells whether somebody gains one of the watched roles or permissions.
     */
    public function includes(PermissionGrants $before, PermissionGrants $after): bool
    {
        return \array_intersect($this->roles, \array_diff($after->roles, $before->roles)) !== []
            || PermissionComparison::gainsAnyOf($this->permissions, $before, $after);
    }

    /**
     * Tells whether one of the watched roles may do more than before, also through a role it inherits.
     */
    public function strengthens(RoleBook $before, RoleBook $after): bool
    {
        return \array_any($this->roles, static fn(string $role): bool => PermissionComparison::gainsAnyOf(
            ['*'],
            $before->grantsOf([$role]),
            $after->grantsOf([$role]),
        ));
    }
}
