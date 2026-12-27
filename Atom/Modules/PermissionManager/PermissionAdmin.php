<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\Log\T4LOG;
use Atom\Permission\AssignedRole;
use Atom\Permission\AssignedRule;
use Atom\Permission\PermissionComparison;
use Atom\Permission\PermissionGrants;
use Atom\Permission\PermissionPattern;
use Atom\Permission\PermissionSheet;
use Atom\Permission\RoleBook;
use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * Every change of roles and permissions made on behalf of one actor. Nobody can use it to gain more than they have:
 *
 * - a change needs the permission `permissions.users` (people) or `permissions.roles` (roles), in the place it concerns;
 * - nobody changes their own permissions, nor a role they hold;
 * - nobody changes a person or a role that may do more than they may;
 * - nobody gives a permission they do not have, also indirectly: by removing a refusal, by inheritance or for longer
 *   than they have it themselves;
 * - only a person without limits changes people and roles without limits.
 *
 * Rights are compared before and after the change in one transaction, and a change that breaks a rule is undone.
 *
 * Every change returns `PermissionResult`. An important one (`approval` in `config/permission.php`) is not made at once:
 * it waits until a second person agrees with `approve()`. `preview()` shows what a change would do.
 */
final readonly class PermissionAdmin
{
    private const int MAX_NOTE = 255;

    /** Requests of one person that may wait at the same time. */
    private const int MAX_WAITING = 50;

    /** People whose permissions a preview of a changed role compares one by one. */
    private const int MAX_PREVIEWED = 100;

    /**
     * @param ActorRights $rights Who makes the changes and what they may do
     * @param (Closure(): void)|null $forget Forgets what was remembered about permissions and roles
     */
    public function __construct(
        private AccessStore $store,
        private DatabasePermissionSource $source,
        private PermissionParts $parts,
        private ActorRights $rights,
        private ApprovalRules $approval = new ApprovalRules(),
        private ?Closure $forget = null,
        private ?T4LOG $log = null,
        private ChangeMode $mode = ChangeMode::Make,
        private ?PermissionActor $approvedBy = null,
    ) {
    }

    /**
     * Gives a person a role besides the main one. Giving it again changes its end and note.
     *
     * @param string $in Place such as `forum:3`; empty means everywhere
     * @param int|null $until Unix time when the role ends by itself
     */
    public function assignRole(int $userId, string $role, string $in = '', ?int $until = null, string $note = ''): PermissionResult
    {
        $this->parts->assertOn('userRoles');
        $given = new AssignedRole($this->usableRole($role), $this->place($in), $this->end($until));
        $note = $this->note($note);

        return $this->changeUser(
            new PermissionChange(__FUNCTION__, [$userId, $role, $in, $until, $note]),
            $userId,
            $given->scope,
            fn() => $this->store->saveUserRole($userId, $given, $note, $this->rights->actor->name),
            'role.assign',
            role: $role,
            details: ['until' => $until, 'note' => $note],
        );
    }

    /**
     * Takes back a role given with `assignRole()`.
     */
    public function removeRole(int $userId, string $role, string $in = ''): PermissionResult
    {
        $in = $this->place($in);

        return $this->changeUser(new PermissionChange(__FUNCTION__, [$userId, $role, $in]), $userId, $in, function () use ($userId, $role, $in): void {
            if (!$this->store->deleteUserRole($userId, $role, $in)) {
                throw PermissionChangeException::notFound('This person has no such additional role in this place.');
            }
        }, 'role.remove', role: $role);
    }

    /**
     * Sets the role from the column `users.role_id`. It may be any role that exists and is not switched off.
     */
    public function setMainRole(int $userId, string $role): PermissionResult
    {
        $this->usableRole($role);

        return $this->changeUser(
            new PermissionChange(__FUNCTION__, [$userId, $role]),
            $userId,
            '',
            fn() => $this->store->setMainRole($userId, $role),
            'role.main',
            role: $role,
            details: ['old' => $this->store->mainRole($userId)],
        );
    }

    /**
     * Gives a person one permission or a whole group (`articles.*`), regardless of roles.
     */
    public function allow(int $userId, string $permission, string $in = '', ?int $until = null, string $note = ''): PermissionResult
    {
        return $this->saveUserRule(__FUNCTION__, $userId, new AssignedRule($permission, true, $in, $until), $note);
    }

    /**
     * Refuses a person a permission, also one that their roles give.
     */
    public function deny(int $userId, string $permission, string $in = '', ?int $until = null, string $note = ''): PermissionResult
    {
        return $this->saveUserRule(__FUNCTION__, $userId, new AssignedRule($permission, false, $in, $until), $note);
    }

    /**
     * Removes what `allow()` or `deny()` set, so roles decide again.
     */
    public function clear(int $userId, string $permission, string $in = ''): PermissionResult
    {
        $in = $this->place($in);

        return $this->changeUser(new PermissionChange(__FUNCTION__, [$userId, $permission, $in]), $userId, $in, function () use ($userId, $permission, $in): void {
            if (!$this->store->deleteUserRule($userId, $permission, $in)) {
                throw PermissionChangeException::notFound('This person has no such own permission or refusal in this place.');
            }
        }, 'user.clear', permission: $permission);
    }

    /**
     * Creates a role kept in the database. Its rules are set with `allowRole()` and `denyRole()`. It is also put on the
     * list `users.role_id`, so it can be a main role.
     *
     * @param list<string> $inherits Roles whose rules it takes over
     */
    public function createRole(string $name, string $label = '', string $description = '', array $inherits = []): PermissionResult
    {
        $this->parts->assertOn('roles');
        $this->checked(static fn(): string => RoleBook::assertRole($name));
        $inherits = $this->parents($inherits);
        $label = self::text($label === '' ? $name : $label, 120);
        $description = self::text($description, 255);

        return $this->changeRole(
            new PermissionChange(__FUNCTION__, [$name, $label, $description, $inherits]),
            $name,
            function () use ($name, $label, $description, $inherits): void {
                if (\in_array($name, $this->source->roleNames(), true)) {
                    throw PermissionChangeException::invalid("The role \"{$name}\" already exists.");
                }
                // Rows left by an old role of this name must not come back to life.
                $this->store->deleteRole($name);
                $this->store->saveRole($name, $label, $description, $inherits);
                $this->store->listRole($name, $label, $description);
            },
            'role.create',
            details: ['label' => $label, 'inherits' => $inherits],
        );
    }

    /**
     * Changes a role made with `createRole()`. Null leaves a value as it was.
     *
     * @param list<string>|null $inherits
     */
    public function updateRole(string $name, ?string $label = null, ?string $description = null, ?array $inherits = null): PermissionResult
    {
        $this->parts->assertOn('roles');
        $inherits = $inherits === null ? null : $this->parents($inherits);
        $label = $label === null ? null : self::text($label, 120);
        $description = $description === null ? null : self::text($description, 255);

        return $this->changeRole(
            new PermissionChange(__FUNCTION__, [$name, $label, $description, $inherits]),
            $name,
            function () use ($name, $label, $description, $inherits): void {
                $old = $this->storedRole($name);
                $label ??= $old['label'];
                $description ??= $old['description'];
                $this->store->saveRole($name, $label, $description, $inherits ?? $old['inherits']);
                $listed = $this->store->listedRoles()[$name] ?? null;
                if ($listed !== null) {
                    $this->store->describeListedRole($listed['id'], $label, $description);
                }
            },
            'role.update',
            details: ['label' => $label, 'description' => $description, 'inherits' => $inherits],
        );
    }

    /**
     * Deletes a role made with `createRole()` and takes it back from everybody who has it as an additional one.
     */
    public function deleteRole(string $name): PermissionResult
    {
        $this->parts->assertOn('roles');

        return $this->changeRole(new PermissionChange(__FUNCTION__, [$name]), $name, function () use ($name): void {
            $this->storedRole($name);
            $heirs = \array_keys(\array_filter($this->store->roles(), static fn(array $role): bool => \in_array($name, $role['inherits'], true)));
            if ($heirs !== []) {
                throw PermissionChangeException::invalid("Other roles inherit \"{$name}\": " . \implode(', ', $heirs) . '. Change them first.');
            }
            $listed = $this->store->listedRoles()[$name] ?? null;
            $people = $listed === null ? 0 : $this->store->countMainRole($listed['id']);
            if ($people > 0) {
                throw PermissionChangeException::invalid("The role \"{$name}\" is the main role of {$people} people. Give them another one or use switchOffRole().");
            }
            if ($listed !== null && !$listed['is_system']) {
                $this->store->removeListedRole($listed['id']);
            }
            $this->store->deleteRole($name);
        }, 'role.delete');
    }

    /**
     * Makes a role give nothing to anybody, also as a main one, without taking it back. Roles that inherit it keep its
     * rules.
     */
    public function switchOffRole(string $name): PermissionResult
    {
        return $this->switchRole(__FUNCTION__, $name, false);
    }

    /**
     * Gives back what `switchOffRole()` stopped.
     */
    public function switchOnRole(string $name): PermissionResult
    {
        return $this->switchRole(__FUNCTION__, $name, true);
    }

    /**
     * Adds a permission to any role, also one from the configuration.
     */
    public function allowRole(string $role, string $permission): PermissionResult
    {
        return $this->saveRoleRule(__FUNCTION__, $role, $permission, true);
    }

    /**
     * Adds a refusal to any role. It wins over permissions from all other roles of a person.
     */
    public function denyRole(string $role, string $permission): PermissionResult
    {
        return $this->saveRoleRule(__FUNCTION__, $role, $permission, false);
    }

    /**
     * Removes a rule made with `allowRole()` or `denyRole()`. Rules from the configuration stay.
     */
    public function clearRole(string $role, string $permission): PermissionResult
    {
        $this->parts->assertOn('roles');

        return $this->changeRole(new PermissionChange(__FUNCTION__, [$role, $permission]), $role, function () use ($role, $permission): void {
            if (!$this->store->deleteRoleRule($role, $permission)) {
                throw PermissionChangeException::notFound("The role \"{$role}\" has no such rule in the database.");
            }
        }, 'role.clear', $permission);
    }

    /**
     * Shows what a change would do, without making it. A change that is not allowed throws the same exception as when
     * it is made:
     *
     *     $effect = $admin->preview(static fn(PermissionAdmin $admin) => $admin->setMainRole($userId, 'editor'));
     *
     * @param Closure(PermissionAdmin): mixed $change One change
     */
    public function preview(Closure $change): PermissionEffect
    {
        try {
            $change(clone($this, ['mode' => ChangeMode::Preview]));
        } catch (ChangeStopped $stopped) {
            return $stopped->effect ?? throw new LogicException('A preview must not ask for approval.');
        }

        throw new LogicException('The function given to preview() must make one change with the tools it gets.');
    }

    /**
     * Changes that wait for a second person. Without the permission `permissions.view` only the own ones are given.
     *
     * @return list<array{id: int, change: string, arguments: list<mixed>, requester_id: int, requester_name: string, created_at: int, expires_at: int}>
     */
    public function requests(): array
    {
        $this->parts->assertOn('approval');
        $me = $this->rights->actor->userId;
        $rows = $this->store->waitingRequests(requesterId: $this->rights->may('permissions.view') ? null : $me);

        return \array_map(static fn(array $row): array => [
            ...$row,
            'change' => $row['change']->method,
            'arguments' => $row['change']->arguments,
        ], $rows);
    }

    /**
     * What a waiting change would do now.
     */
    public function previewRequest(int $id): PermissionEffect
    {
        $this->parts->assertOn('approval');
        $request = $this->waitingRequest($id);
        if ($request['requester_id'] !== $this->rights->actor->userId) {
            $this->rights->assertMay('permissions.view', $request['change']->place());
        }

        return $this->ofRequester($request)->preview($request['change']->makeWith(...));
    }

    /**
     * Agrees to a change somebody else asked for and makes it. The person who agrees must be able to make it themselves,
     * and the one who asked must still be able to.
     */
    public function approve(int $id): void
    {
        $this->parts->assertOn('approval');
        try {
            $this->store->change(function () use ($id): void {
                $request = $this->waitingRequest($id);
                if ($request['requester_id'] === $this->rights->actor->userId) {
                    throw PermissionChangeException::forbidden('Somebody else has to agree to this change.');
                }
                $this->preview($request['change']->makeWith(...));
                $this->store->closeRequest($id, true, $this->rights->actor);
                $request['change']->makeWith(clone($this->ofRequester($request), [
                    'mode' => ChangeMode::Approved,
                    'approvedBy' => $this->rights->actor,
                ]));
            });
        } finally {
            $this->forget();
        }
    }

    /**
     * Refuses a waiting change. The person who asked for it may also take it back this way.
     */
    public function reject(int $id, string $note = ''): void
    {
        $this->parts->assertOn('approval');
        $note = $this->note($note);
        $this->store->change(function () use ($id, $note): void {
            $request = $this->waitingRequest($id);
            $change = $request['change'];
            if ($request['requester_id'] !== $this->rights->actor->userId) {
                $this->rights->assertMay($change->neededPermission(), $change->place());
            }
            $this->store->closeRequest($id, false, $this->rights->actor, $note);
            $this->recordRequest('request.reject', $id, $change, ['note' => $note]);
        });
    }

    /**
     * All roles with what they may do.
     *
     * @return list<array{
     *     name: string, label: string, description: string, is_super: bool, is_configured: bool, is_active: bool,
     *     can_be_deleted: bool, inherits: list<string>, allow: list<string>, deny: list<string>,
     * }>
     */
    public function roles(): array
    {
        $this->rights->assertMay('permissions.view');
        $book = $this->source->book();
        $stored = $this->parts->roles ? $this->store->roles() : [];
        $listed = $this->store->listedRoles();
        $configured = $this->source->configuredBook();

        $roles = [];
        foreach ($this->source->roleNames() as $name) {
            $rules = $book->definitionOf($name);
            $roles[] = [
                'name' => $name,
                'label' => $stored[$name]['label'] ?? $listed[$name]['label'] ?? $name,
                'description' => $stored[$name]['description'] ?? $listed[$name]['description'] ?? '',
                'is_super' => $book->isSuper($name),
                'is_configured' => $configured->has($name),
                'is_active' => $listed[$name]['is_active'] ?? true,
                'can_be_deleted' => isset($stored[$name]) && !$configured->has($name),
                'inherits' => $rules['inherits'],
                'allow' => \array_keys($rules['allow']),
                'deny' => \array_keys($rules['deny']),
            ];
        }

        return $roles;
    }

    /**
     * Permissions given in `config/permission.php` with their descriptions, to choose from.
     *
     * @return array<string, string>
     */
    public function permissions(): array
    {
        $this->rights->assertMay('permissions.view');

        return $this->source->configuredBook()->permissions;
    }

    /**
     * Everything given to a person and what follows from it in the place.
     *
     * @return array{
     *     user_id: int, in: string, is_super: bool, main_role: string|null, roles: list<string>,
     *     allow: array<string, string>, deny: array<string, string>,
     *     given_roles: list<array{role: string, in: string, until: int|null, note: string, granted_by: string, created_at: int}>,
     *     given_rules: list<array{permission: string, is_allowed: bool, in: string, until: int|null, note: string, granted_by: string, created_at: int}>,
     * }
     */
    public function accessOf(int $userId, string $in = ''): array
    {
        $in = $this->place($in);
        $this->rights->assertMay('permissions.view', $in);
        $this->rights->assertUserExists($userId);
        $grants = $this->rights->sheetOf($userId)->grants($in);
        $places = ['', $in];

        return [
            'user_id' => $userId,
            'in' => $in,
            'is_super' => $grants->isSuper,
            'main_role' => $this->store->mainRole($userId),
            'roles' => $grants->roles,
            'allow' => $grants->allow,
            'deny' => $grants->deny,
            'given_roles' => \array_map(static fn(array $row): array => [
                'role' => $row['given']->role,
                'in' => $row['given']->scope,
                'until' => $row['given']->expiresAt,
                'note' => $row['note'],
                'granted_by' => $row['granted_by'],
                'created_at' => $row['created_at'],
            ], \array_values(\array_filter(
                $this->store->userRoles($userId),
                static fn(array $row): bool => \in_array($row['given']->scope, $places, true),
            ))),
            'given_rules' => \array_map(static fn(array $row): array => [
                'permission' => $row['given']->pattern,
                'is_allowed' => $row['given']->isAllowed,
                'in' => $row['given']->scope,
                'until' => $row['given']->expiresAt,
                'note' => $row['note'],
                'granted_by' => $row['granted_by'],
                'created_at' => $row['created_at'],
            ], \array_values(\array_filter(
                $this->store->userRules($userId),
                static fn(array $row): bool => \in_array($row['given']->scope, $places, true),
            ))),
        ];
    }

    /**
     * Tells whether a person has a permission and why. Rules written in the code of the application are not asked.
     *
     * @return array{is_allowed: bool, reason: string}
     */
    public function explain(int $userId, string $permission, string $in = ''): array
    {
        $in = $this->place($in);
        $this->rights->assertMay('permissions.view', $in);
        $this->rights->assertUserExists($userId);
        $this->checked(function () use ($permission): void {
            $this->source->configuredBook()->assertPermissionKnown(PermissionPattern::assertName($permission));
        });
        $decision = $this->rights->sheetOf($userId)->grants($in)->decide($permission);

        return ['is_allowed' => $decision->isAllowed, 'reason' => $decision->reason];
    }

    /**
     * @return list<array{happened_at: int, actor_id: int|null, actor_name: string, action: string, user_id: int|null, role: string, permission: string, scope: string, details: mixed}> Changes from the newest one
     */
    public function history(?int $userId = null, string $role = '', int $limit = 50, int $offset = 0): array
    {
        $this->parts->assertOn('history');
        $this->rights->assertMay('permissions.view');

        return $this->store->history($userId, $role, $limit, $offset);
    }

    /**
     * Removes rows that ended or belong to deleted people. It changes nobody's permissions.
     */
    public function removeUnused(): int
    {
        $this->rights->assertMay('permissions.users');

        return $this->store->change($this->store->removeUnused(...));
    }

    private function switchRole(string $method, string $name, bool $isOn): PermissionResult
    {
        $this->knownRole($name);
        $book = $this->source->configuredBook();
        $needed = [$book->guestRole, $book->signedInRole, ...$book->superRoles, ...\array_merge(...\array_map(\array_values(...), \array_values($book->automaticRoles)))];
        if (!$isOn && \in_array($name, $needed, true)) {
            throw PermissionChangeException::invalid("The role \"{$name}\" has a special meaning in config/permission.php, so it cannot be switched off.");
        }

        return $this->changeRole(new PermissionChange($method, [$name]), $name, function () use ($name, $isOn): void {
            $listed = $this->store->listedRoles()[$name] ?? null;
            if (($listed['is_active'] ?? true) === $isOn) {
                throw PermissionChangeException::invalid("The role \"{$name}\" is already switched " . ($isOn ? 'on.' : 'off.'));
            }
            $this->store->switchListedRole($listed['id'] ?? $this->store->listRole($name, $name), $isOn);
        }, $isOn ? 'role.on' : 'role.off', isSwitchedOn: $isOn);
    }

    private function saveUserRule(string $method, int $userId, AssignedRule $rule, string $note): PermissionResult
    {
        $this->parts->assertOn('userRules');
        $rule = new AssignedRule($this->knownPattern($rule->pattern), $rule->isAllowed, $this->place($rule->scope), $this->end($rule->expiresAt));
        $note = $this->note($note);

        return $this->changeUser(
            new PermissionChange($method, [$userId, $rule->pattern, $rule->scope, $rule->expiresAt, $note]),
            $userId,
            $rule->scope,
            fn() => $this->store->saveUserRule($userId, $rule, $note, $this->rights->actor->name),
            $rule->isAllowed ? 'user.allow' : 'user.deny',
            permission: $rule->pattern,
            details: ['until' => $rule->expiresAt, 'note' => $note],
        );
    }

    private function saveRoleRule(string $method, string $role, string $permission, bool $isAllowed): PermissionResult
    {
        $this->parts->assertOn('roles');
        $this->knownPattern($permission);
        $this->knownRole($role);

        return $this->changeRole(
            new PermissionChange($method, [$role, $permission]),
            $role,
            fn() => $this->store->saveRoleRule($role, $permission, $isAllowed),
            $isAllowed ? 'role.allow' : 'role.deny',
            $permission,
        );
    }

    /**
     * @param Closure(): mixed $write
     * @param array<string, mixed> $details
     */
    private function changeUser(
        PermissionChange $change,
        int $userId,
        string $scope,
        Closure $write,
        string $action,
        string $role = '',
        string $permission = '',
        array $details = [],
    ): PermissionResult {
        return $this->carryOut($change, function () use ($userId, $scope, $write, $action, $role, $permission, $details): void {
            $actor = $this->rights->assertMay('permissions.users', $scope);
            if ($userId === $this->rights->actor->userId) {
                throw PermissionChangeException::forbidden('Nobody can change their own permissions.');
            }
            $this->rights->assertUserExists($userId);

            $before = $this->rights->sheetOf($userId);
            $write();
            $this->forget();
            $after = $this->rights->sheetOf($userId);

            // What is given everywhere also changes what the person may do in particular places.
            $places = $scope === '' ? self::scopes($before, $after, ...($actor === null ? [] : [$actor])) : [$scope];
            $moments = self::moments($before, $after, ...($actor === null ? [] : [$actor]));
            $needsApproval = false;
            foreach ($places as $place) {
                if ($actor !== null) {
                    self::assertStronger($actor->grants($place), $before->grants($place));
                }
                foreach ($moments as $time) {
                    [$old, $new] = [$before->grants($place, $time), $after->grants($place, $time)];
                    if ($actor !== null) {
                        self::assertNothingGained($after->book, $actor->grants($place, $time), $old, $new);
                    }
                    $needsApproval = $needsApproval || $this->approval->includes($old, $new);
                }
            }
            $this->stop(
                $needsApproval,
                fn(bool $waits): PermissionEffect => $this->effect(
                    $before->grants($scope),
                    $after->grants($scope),
                    $waits,
                    changes: $this->differences($userId, $before, $after, \array_values(\array_diff($places, [$scope]))),
                ),
            );
            $this->record($action, $userId, $role, $permission, $scope, $details);
        });
    }

    /**
     * @param Closure(): mixed $write
     * @param array<string, mixed> $details
     * @param bool|null $isSwitchedOn Set when the role itself is switched on or off
     */
    private function changeRole(
        PermissionChange $change,
        string $name,
        Closure $write,
        string $action,
        string $permission = '',
        array $details = [],
        ?bool $isSwitchedOn = null,
    ): PermissionResult {
        return $this->carryOut($change, function () use ($name, $write, $action, $permission, $details, $isSwitchedOn): void {
            $actor = $this->rights->assertMay('permissions.roles');
            $bookBefore = $this->source->book();
            if ($bookBefore->isSuper($name)) {
                throw PermissionChangeException::invalid("The role \"{$name}\" has no limits, so it cannot be changed.");
            }

            $people = $this->mode === ChangeMode::Preview && $this->rights->may('permissions.view') ? $this->holders($bookBefore, $name) : null;
            $before = $isSwitchedOn === true ? new PermissionGrants() : $bookBefore->grantsOf([$name]);
            $write();
            $this->forget();
            $bookAfter = $this->checked(fn(): RoleBook => $this->source->book());
            $after = $isSwitchedOn === false ? new PermissionGrants() : $bookAfter->grantsOf([$name]);
            // A removed refusal gives back whatever other roles of a person allow.
            $gained = new PermissionGrants(
                $after->roles,
                $after->allow + \array_diff_key($before->deny, $after->deny),
                $after->deny,
                $after->isSuper,
            );

            if ($actor !== null) {
                $mine = $actor->grants();
                if (!$mine->isSuper && self::holds($actor, $name)) {
                    throw PermissionChangeException::forbidden('Nobody can change a role they have.');
                }
                self::assertStronger($mine, $before);
                foreach (self::scopes($actor) as $place) {
                    foreach (self::moments($actor) as $time) {
                        self::assertNothingGained($bookAfter, $actor->grants($place, $time), $before, $gained);
                    }
                }
            }
            $this->stop(
                $this->approval->includes($before, $gained) || $this->approval->strengthens($bookBefore, $bookAfter),
                fn(bool $waits): PermissionEffect => $this->effect(
                    $before,
                    $after,
                    $waits,
                    $people['total'] ?? 0,
                    \array_merge(...\array_map(
                        fn(int $id, PermissionSheet $sheet): array => $this->differences($id, $sheet, $this->rights->sheetOf($id)),
                        \array_keys($people['sheets'] ?? []),
                        \array_values($people['sheets'] ?? []),
                    )),
                    $people !== null && $people['total'] === \count($people['sheets']),
                ),
            );
            $this->record($action, null, $name, $permission, '', $details);
        });
    }

    /**
     * Makes the change, or writes it down for a second person when it turned out to need one.
     *
     * @param Closure(): void $work
     */
    private function carryOut(PermissionChange $change, Closure $work): PermissionResult
    {
        // Rights are compared with what the database holds now, not with what this process remembers.
        $this->forget();
        try {
            $this->store->change($work);
        } catch (ChangeStopped $stopped) {
            if ($stopped->effect !== null) {
                throw $stopped;
            }

            return new PermissionResult($this->ask($change));
        } finally {
            $this->forget();
        }

        return new PermissionResult();
    }

    /**
     * Ends a correct change that must not be kept: a preview, or one that needs a second person.
     *
     * @param Closure(bool): PermissionEffect $effect
     */
    private function stop(bool $isImportant, Closure $effect): void
    {
        $waits = $isImportant && $this->parts->approval && !$this->rights->actor->isTrusted();
        if ($this->mode === ChangeMode::Preview) {
            throw new ChangeStopped($effect($waits));
        }
        if ($waits && $this->mode === ChangeMode::Make) {
            throw new ChangeStopped();
        }
    }

    /**
     * @return int Number of the request
     */
    private function ask(PermissionChange $change): int
    {
        return $this->store->change(function () use ($change): int {
            $me = $this->rights->actor;
            $waiting = $this->store->waitingRequests(requesterId: (int) $me->userId);
            $same = \array_find($waiting, static fn(array $row): bool => $row['change'] == $change);
            if ($same !== null) {
                return $same['id'];
            }
            if (\count($waiting) >= self::MAX_WAITING) {
                throw PermissionChangeException::invalid('Too many of your changes wait for a second person. Take some of them back first.');
            }

            $id = $this->store->addRequest($change, (int) $me->userId, $me->name, \time() + $this->approval->hours * 3600);
            $this->recordRequest('request.create', $id, $change);

            return $id;
        });
    }

    /**
     * @return array{id: int, change: PermissionChange, requester_id: int, requester_name: string, created_at: int, expires_at: int}
     */
    private function waitingRequest(int $id): array
    {
        return $this->store->waitingRequest($id) ?? throw PermissionChangeException::notFound("There is no waiting request {$id}.");
    }

    /**
     * The same tools in the hands of the person who asked for a change.
     *
     * @param array{requester_id: int, requester_name: string, ...} $request
     */
    private function ofRequester(array $request): self
    {
        return clone($this, ['rights' => $this->rights->of(PermissionActor::requester($request['requester_id'], $request['requester_name']))]);
    }

    /**
     * People who have the role, also through another one that inherits it.
     *
     * @return array{total: int, sheets: array<int, PermissionSheet>}
     */
    private function holders(RoleBook $book, string $name): array
    {
        $roles = [$name, ...\array_filter(
            $this->source->roleNames(),
            static fn(string $role): bool => $role !== $name && \in_array($name, $book->grantsOf([$role])->roles, true),
        )];
        $found = $this->store->holders(
            $roles,
            $this->source->automaticValues($roles),
            \in_array($book->signedInRole, $roles, true),
            self::MAX_PREVIEWED,
        );
        $sheets = [];
        foreach ($found['ids'] as $id) {
            $sheets[$id] = $this->rights->sheetOf($id);
        }

        return ['total' => $found['total'], 'sheets' => $sheets];
    }

    /**
     * @param list<string>|null $places Null means everywhere and every place where the person has something
     * @return list<array{user_id: int, in: string, gained: list<string>, lost: list<string>}>
     */
    private function differences(int $userId, PermissionSheet $before, PermissionSheet $after, ?array $places = null): array
    {
        $changes = [];
        foreach ($places ?? self::scopes($before, $after) as $place) {
            $effect = $this->effect($before->grants($place), $after->grants($place));
            if ($effect->gained !== [] || $effect->lost !== []) {
                $changes[] = ['user_id' => $userId, 'in' => $place, 'gained' => $effect->gained, 'lost' => $effect->lost];
            }
        }

        return $changes;
    }

    /**
     * @param list<array{user_id: int, in: string, gained: list<string>, lost: list<string>}> $changes
     */
    private function effect(
        PermissionGrants $before,
        PermissionGrants $after,
        bool $needsApproval = false,
        int $people = 1,
        array $changes = [],
        bool $isComplete = true,
    ): PermissionEffect {
        $known = \array_keys($this->source->configuredBook()->permissions);

        return new PermissionEffect(
            PermissionComparison::gained($before, $after, $known),
            PermissionComparison::gained($after, $before, $known),
            \array_values(\array_diff($after->roles, $before->roles)),
            \array_values(\array_diff($before->roles, $after->roles)),
            $needsApproval,
            $people,
            $changes,
            $isComplete,
        );
    }

    private static function assertStronger(PermissionGrants $actor, PermissionGrants $target): void
    {
        if (!$actor->covers($target)) {
            throw PermissionChangeException::forbidden('Nobody can change a person or a role that may do more than they may.');
        }
    }

    private static function assertNothingGained(
        RoleBook $book,
        PermissionGrants $actor,
        PermissionGrants $before,
        PermissionGrants $after,
    ): void {
        if (!$before->covers($after) && !$actor->covers($after)) {
            throw PermissionChangeException::forbidden(
                'Nobody can give permissions they do not have, nor for longer than they have them.',
            );
        }

        foreach (\array_diff($after->roles, $before->roles, $actor->roles) as $role) {
            $rules = $book->grantsOf([$role]);
            if (!$actor->isSuper && !$rules->isSuper && $rules->allow === [] && $rules->deny === []) {
                // The application may ask about the name of such a role, so its power is unknown.
                throw PermissionChangeException::forbidden("Only a person with the role \"{$role}\" can give it, because it has no rules.");
            }
        }
    }

    /**
     * Tells whether the role is among the actor's roles in any place, now or later.
     */
    private static function holds(PermissionSheet $actor, string $role): bool
    {
        return \in_array($role, $actor->book->grantsOf(
            \array_map(static fn(AssignedRole $given): string => $given->role, $actor->roles),
        )->roles, true);
    }

    /**
     * @return list<string>
     */
    private static function scopes(PermissionSheet ...$sheets): array
    {
        $scopes = [''];
        foreach ($sheets as $sheet) {
            foreach ([...$sheet->roles, ...$sheet->rules] as $given) {
                $scopes[] = $given->scope;
            }
        }

        return \array_values(\array_unique($scopes));
    }

    /**
     * Now and every later moment when something ends. Between them permissions do not change.
     *
     * @return list<int>
     */
    private static function moments(PermissionSheet ...$sheets): array
    {
        $now = \time();
        $moments = [$now];
        foreach ($sheets as $sheet) {
            foreach ([...$sheet->roles, ...$sheet->rules] as $given) {
                if ($given->expiresAt !== null && $given->expiresAt > $now) {
                    $moments[] = $given->expiresAt;
                }
            }
        }

        return \array_values(\array_unique($moments));
    }

    /**
     * @return array{label: string, description: string, inherits: list<string>, created_at: int}
     */
    private function storedRole(string $name): array
    {
        return $this->store->roles()[$name]
            ?? throw PermissionChangeException::notFound("There is no role \"{$name}\" made in the database. Others are changed in config/permission.php.");
    }

    private function knownRole(string $role): string
    {
        if (!\in_array($role, $this->source->roleNames(), true)) {
            throw PermissionChangeException::notFound("The role \"{$role}\" does not exist.");
        }

        return $role;
    }

    private function usableRole(string $role): string
    {
        if (\in_array($this->knownRole($role), $this->source->switchedOffRoles(), true)) {
            throw PermissionChangeException::invalid("The role \"{$role}\" is switched off.");
        }

        return $role;
    }

    /**
     * @param array<array-key, mixed> $roles
     * @return list<string>
     */
    private function parents(array $roles): array
    {
        return \array_values(\array_unique(\array_map(
            fn(mixed $role): string => $this->knownRole(\is_string($role) ? $role : ''),
            $roles,
        )));
    }

    private function knownPattern(string $pattern): string
    {
        return $this->checked(function () use ($pattern): string {
            $this->source->configuredBook()->assertPermissionKnown(PermissionPattern::assertPattern($pattern));

            return $pattern;
        });
    }

    private function place(string $scope): string
    {
        if ($scope === '') {
            return '';
        }
        $this->parts->assertOn('scopes');
        if (\strlen($scope) > 120 || \preg_match('/^[a-z][a-z0-9_-]*(?::[A-Za-z0-9_-]+)+$/D', $scope) !== 1) {
            throw PermissionChangeException::invalid("\"{$scope}\" is not a place. Write what it is and its number, for example forum:3.");
        }

        return $scope;
    }

    private function end(?int $until): ?int
    {
        if ($until === null) {
            return null;
        }
        $this->parts->assertOn('temporary');
        if ($until <= \time()) {
            throw PermissionChangeException::invalid('The end must be in the future.');
        }

        return $until;
    }

    private function note(string $note): string
    {
        return self::text($note, self::MAX_NOTE);
    }

    private static function text(string $text, int $length): string
    {
        $text = \trim($text);
        if (!\mb_check_encoding($text, 'UTF-8') || \mb_strlen($text) > $length || \preg_match('/\p{Cc}/u', $text) === 1) {
            throw PermissionChangeException::invalid("A text may have up to {$length} characters, without new lines.");
        }

        return $text;
    }

    /**
     * Mistakes in names come from the person who makes the change, so they get the message.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function checked(Closure $work): mixed
    {
        try {
            return $work();
        } catch (InvalidArgumentException $e) {
            throw PermissionChangeException::invalid($e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $details
     */
    private function record(string $action, ?int $userId, string $role, string $permission, string $scope, array $details): void
    {
        if ($this->approvedBy !== null) {
            $details += ['approved_by' => $this->approvedBy->name, 'approved_by_id' => $this->approvedBy->userId];
        }
        if ($this->parts->history) {
            $this->store->addHistory($this->rights->actor, $action, $userId, $role, $permission, $scope, $details);
        }
        $this->log?->notice('Permissions changed: {action}', [
            'action' => $action,
            'actor_id' => $this->rights->actor->userId,
            'actor' => $this->rights->actor->name,
            'user_id' => $userId,
            'role' => $role,
            'permission' => $permission,
            'place' => $scope,
        ]);
    }

    /**
     * @param array<string, mixed> $details
     */
    private function recordRequest(string $action, int $id, PermissionChange $change, array $details = []): void
    {
        $first = $change->arguments[0] ?? null;
        $this->record($action, \is_int($first) ? $first : null, \is_string($first) ? $first : '', '', $change->place(), [
            'request' => $id,
            'change' => $change->method,
            'arguments' => $change->arguments,
            ...$details,
        ]);
    }

    private function forget(): void
    {
        if ($this->forget !== null) {
            ($this->forget)();
        }
    }
}
