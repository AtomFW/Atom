<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Config\Settings;
use InvalidArgumentException;
use LogicException;

/**
 * One change written down as the name of a method of `PermissionAdmin` with its arguments, so it can be made later.
 */
final readonly class PermissionChange
{
    private const array METHODS = [
        'assignRole', 'removeRole', 'setMainRole', 'allow', 'deny', 'clear', 'createRole', 'updateRole', 'deleteRole',
        'switchOffRole', 'switchOnRole', 'allowRole', 'denyRole', 'clearRole',
    ];

    /**
     * @param list<mixed> $arguments Only numbers, texts, lists of texts and null
     */
    public function __construct(
        public string $method,
        public array $arguments,
    ) {
        if (!\in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException("\"{$method}\" is not a change of permissions.");
        }
    }

    public function makeWith(PermissionAdmin $admin): PermissionResult
    {
        $result = $admin->{$this->method}(...$this->arguments);

        return $result instanceof PermissionResult ? $result : throw new LogicException("\"{$this->method}\" gave no result of a change.");
    }

    /**
     * Permission without which nobody may make such a change.
     */
    public function neededPermission(): string
    {
        return \is_int($this->arguments[0] ?? null) ? 'permissions.users' : 'permissions.roles';
    }

    /**
     * Place the change concerns, such as `forum:3`; empty means everywhere.
     */
    public function place(): string
    {
        $hasPlace = \in_array($this->method, ['assignRole', 'removeRole', 'allow', 'deny', 'clear'], true);

        return $hasPlace ? Settings::text($this->arguments[2] ?? '') : '';
    }
}
