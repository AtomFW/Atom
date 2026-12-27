<?php

declare(strict_types=1);

namespace Atom\Permission;

use Atom\Config\Settings;
use InvalidArgumentException;

/**
 * What each role may do, with inheritance. It never changes; `with()` returns a new book.
 *
 * @phpstan-type RoleDefinition array{inherits: list<string>, allow: array<string, string>, deny: array<string, string>}
 */
final readonly class RoleBook
{
    /** Permissions used by the framework itself, known also when the application gives its own list. */
    public const array MANAGEMENT = [
        'permissions.view' => 'Seeing roles, permissions of people and their history',
        'permissions.users' => 'Changing roles and permissions of people',
        'permissions.roles' => 'Changing what roles may do',
        'permissions.keys' => 'Making keys with which programs act for the person who made them',
        'values.view' => 'Seeing lists of allowed values, such as statuses',
        'values.edit' => 'Changing lists of allowed values',
    ];

    /** @var array<string, RoleDefinition> */
    private array $roles;

    /**
     * @param array<array-key, mixed> $roles Role => `inherits`, `allow` and `deny`, each a list of names
     * @param list<string> $superRoles Roles allowed everything
     * @param array<string, string> $permissions Known permissions with descriptions; empty means that any name is accepted
     * @param string $guestRole Role of a visitor who is not signed in
     * @param string $signedInRole Role that every signed-in person has besides their own
     * @param array<string, array<string, string>> $automaticRoles List of `allowed_values` => value => role given with it
     */
    public function __construct(
        array $roles = [],
        public array $superRoles = [],
        public array $permissions = [],
        public string $guestRole = 'guest',
        public string $signedInRole = 'user',
        public array $automaticRoles = [],
    ) {
        $read = [];
        foreach ($roles as $name => $role) {
            $name = self::assertRole((string) $name);
            $read[$name] = self::readRole($name, $role, "role {$name}");
        }
        foreach ($superRoles as $name) {
            self::assertRole($name);
        }
        $this->roles = $read;

        foreach (\array_keys($read) as $name) {
            $this->withInherited($name);
        }
    }

    /**
     * @param array<array-key, mixed> $config Content of `config/permission.php`
     */
    public static function fromConfig(array $config): self
    {
        $permissions = [];
        foreach ((array) ($config['permissions'] ?? []) as $name => $description) {
            // Both 'articles.edit' and 'articles.edit' => 'Editing articles' are accepted.
            $isDescribed = \is_string($name);
            $description = self::text($description);
            $permissions[PermissionPattern::assertName($isDescribed ? $name : $description)] = $isDescribed ? $description : '';
        }

        $book = new self(
            (array) ($config['roles'] ?? []),
            self::readNames($config['superRoles'] ?? 'super_admin'),
            $permissions === [] ? [] : $permissions + self::MANAGEMENT,
            self::text($config['guestRole'] ?? 'guest'),
            self::text($config['signedInRole'] ?? 'user'),
            self::readAutomatic((array) ($config['automaticRoles'] ?? [])),
        );
        foreach ($book->automaticRoles as $list => $roles) {
            foreach ($roles as $value => $role) {
                if (!$book->has($role)) {
                    // Without this a misspelt role would silently refuse nothing.
                    throw new InvalidArgumentException("\"automaticRoles\" gives the role \"{$role}\" for {$list}.{$value}, but it is not in \"roles\".");
                }
            }
        }
        foreach ($book->roles as $role) {
            foreach (\array_keys([...$role['allow'], ...$role['deny']]) as $pattern) {
                $book->assertPermissionKnown($pattern);
            }
        }

        return $book;
    }

    /**
     * Adds roles and further rules to the ones that already exist. Nothing is taken away.
     *
     * @param array<array-key, mixed> $roles As in the constructor; the rules may also be `pattern => where it comes from`
     */
    public function with(array $roles): self
    {
        $merged = $this->roles;
        foreach ($roles as $name => $role) {
            $name = self::assertRole((string) $name);
            $added = self::readRole($name, $role, "role {$name}");
            $known = $merged[$name] ?? ['inherits' => [], 'allow' => [], 'deny' => []];
            $merged[$name] = [
                'inherits' => \array_values(\array_unique([...$known['inherits'], ...$added['inherits']])),
                'allow' => [...$added['allow'], ...$known['allow']],
                'deny' => [...$added['deny'], ...$known['deny']],
            ];
        }

        return new self($merged, $this->superRoles, $this->permissions, $this->guestRole, $this->signedInRole, $this->automaticRoles);
    }

    public function isSuper(string $role): bool
    {
        return \in_array($role, $this->superRoles, true);
    }

    /**
     * Written rules of one role, without the inherited ones.
     *
     * @return RoleDefinition
     */
    public function definitionOf(string $role): array
    {
        return $this->roles[$role] ?? ['inherits' => [], 'allow' => [], 'deny' => []];
    }

    public function has(string $role): bool
    {
        return isset($this->roles[$role]) || \in_array($role, $this->superRoles, true);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return \array_values(\array_unique([...\array_keys($this->roles), ...$this->superRoles]));
    }

    /**
     * Joins the rules of the roles. A role without rules gives nothing, but still belongs to the person.
     *
     * @param list<string> $roles
     */
    public function grantsOf(array $roles): PermissionGrants
    {
        $all = [];
        foreach ($roles as $role) {
            $all = [...$all, ...$this->withInherited($role)];
        }
        $all = \array_values(\array_unique($all));

        $allow = $deny = [];
        foreach ($all as $role) {
            $allow += $this->roles[$role]['allow'] ?? [];
            $deny += $this->roles[$role]['deny'] ?? [];
        }

        return new PermissionGrants($all, $allow, $deny, \array_intersect($all, $this->superRoles) !== []);
    }

    /**
     * Protects from typing errors: a permission that is not on the list from the configuration does not exist.
     *
     * @throws InvalidArgumentException
     */
    public function assertPermissionKnown(string $pattern): void
    {
        if ($this->permissions === [] || $pattern === '*' || isset($this->permissions[$pattern])) {
            return;
        }
        if (
            \str_ends_with($pattern, '.*')
            && \array_any(\array_keys($this->permissions), static fn(string $name): bool => PermissionPattern::contains($pattern, $name))
        ) {
            return;
        }

        throw new InvalidArgumentException("The permission \"{$pattern}\" is not on the list \"permissions\" in config/permission.php.");
    }

    public static function assertRole(string $name): string
    {
        if (\preg_match('/^[a-z][a-z0-9_-]{0,79}$/D', $name) !== 1) {
            throw new InvalidArgumentException("\"{$name}\" is not a name of a role. Use up to 80 small letters, digits, _ and -, with a letter first.");
        }

        return $name;
    }

    /**
     * @param list<string> $path Roles that led here
     * @return list<string> The role and everything it inherits
     */
    private function withInherited(string $role, array $path = []): array
    {
        if (\in_array($role, $path, true)) {
            throw new InvalidArgumentException('Roles inherit in a circle: ' . \implode(' > ', [...$path, $role]) . '.');
        }

        $all = [$role];
        foreach ($this->roles[$role]['inherits'] ?? [] as $parent) {
            if (!$this->has($parent)) {
                throw new InvalidArgumentException("The role \"{$role}\" inherits \"{$parent}\", which does not exist.");
            }
            $all = [...$all, ...$this->withInherited($parent, [...$path, $role])];
        }

        return $all;
    }

    /**
     * @return RoleDefinition
     */
    private static function readRole(string $name, mixed $role, string $from): array
    {
        if (!\is_array($role) || \array_diff(\array_keys($role), ['inherits', 'allow', 'deny']) !== []) {
            throw new InvalidArgumentException("The role \"{$name}\" must be an array with the keys inherits, allow and deny.");
        }

        return [
            'inherits' => \array_map(self::assertRole(...), self::readNames($role['inherits'] ?? [])),
            'allow' => self::readRules($role['allow'] ?? [], $from),
            'deny' => self::readRules($role['deny'] ?? [], $from),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function readRules(mixed $rules, string $from): array
    {
        $read = [];
        foreach (\is_array($rules) ? $rules : self::readNames($rules) as $key => $value) {
            $isSourced = \is_string($key);
            $value = self::text($value);
            $read[PermissionPattern::assertPattern($isSourced ? $key : $value)] = $isSourced ? $value : $from;
        }

        return $read;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<string, array<string, string>>
     */
    private static function readAutomatic(array $config): array
    {
        $read = [];
        foreach ($config as $list => $roles) {
            if (\preg_match('/^users\.[a-z]\w*$/D', (string) $list) !== 1 || $list === 'users.role_id' || !\is_array($roles)) {
                throw new InvalidArgumentException('"automaticRoles" must look like [\'users.status_id\' => [\'pending_verification\' => \'unverified\']].');
            }
            foreach ($roles as $value => $role) {
                $read[(string) $list][(string) $value] = self::assertRole(self::text($role));
            }
        }

        return $read;
    }

    /**
     * @return list<string>
     */
    private static function readNames(mixed $names): array
    {
        $names = \is_array($names) ? Settings::texts($names) : \explode(',', self::text($names));

        return \array_values(\array_diff(\array_map(\trim(...), $names), ['']));
    }

    /**
     * @throws InvalidArgumentException When a list was written where one text belongs
     */
    private static function text(mixed $value): string
    {
        [$text] = Settings::texts([$value]);

        return $text;
    }
}
