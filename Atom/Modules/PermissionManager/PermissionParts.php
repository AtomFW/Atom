<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use InvalidArgumentException;

/**
 * Parts of the module that are switched on in `config/permission.php` (`manager`).
 */
final readonly class PermissionParts
{
    /**
     * @param bool $roles Roles and their rules kept in the database
     * @param bool $userRoles Additional roles of people
     * @param bool $userRules Permissions and refusals given directly to people
     * @param bool $scopes Roles and permissions valid only in one place, such as `forum:3`
     * @param bool $temporary Roles and permissions that end by themselves
     * @param bool $history Record of every change in the database
     * @param bool $approval Important changes wait until a second person agrees
     * @param bool $apiKeys Keys with which programs act for a person
     * @param bool $confirmPassword Changes over HTTP need a password typed a moment ago
     * @param bool $api Addresses for managing permissions over HTTP
     */
    public function __construct(
        public bool $roles = true,
        public bool $userRoles = true,
        public bool $userRules = true,
        public bool $scopes = true,
        public bool $temporary = true,
        public bool $history = true,
        public bool $approval = true,
        public bool $apiKeys = true,
        public bool $confirmPassword = true,
        public bool $api = false,
    ) {
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $known = \get_class_vars(self::class);
        $unknown = \array_diff_key($config, $known);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown parts of the permission manager: ' . \implode(', ', \array_keys($unknown)) . '.');
        }

        return new self(...\array_map(static fn(mixed $isOn): bool => \filter_var($isOn, \FILTER_VALIDATE_BOOL), $config));
    }

    /**
     * @throws PermissionChangeException When the part is switched off
     */
    public function assertOn(string $part): void
    {
        if (!$this->{$part}) {
            throw PermissionChangeException::invalid("The part \"{$part}\" of the permission manager is switched off in config/permission.php.");
        }
    }
}
