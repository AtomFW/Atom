<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\AllowedValue\AllowedValueWriter;
use Atom\DataBase\Database;
use Atom\Permission\AssignedRole;
use Atom\Permission\AssignedRule;
use Closure;
use Doctrine\DBAL\Exception\TableNotFoundException;
use LogicException;
use SortDirection;

/**
 * Tables of the permission manager. It only reads and writes; whether a change is allowed decides `PermissionAdmin`.
 */
final readonly class AccessStore
{
    private const string ROLES = 'permission_roles';
    private const string ROLE_RULES = 'permission_role_rules';
    private const string USER_ROLES = 'permission_user_roles';
    private const string USER_RULES = 'permission_user_rules';
    private const string HISTORY = 'permission_history';
    private const string REVISION = 'permission_revision';
    private const string REQUESTS = 'permission_requests';

    public function __construct(
        private Database $database,
        private string $usersTable = 'users',
        private string $userKey = 'id',
    ) {
    }

    /**
     * Runs a change as a whole or not at all, and never at the same time as another one: rights are compared before and
     * after the change, so nobody else may change them in the meantime.
     *
     * @template T
     * @param Closure(): T $change
     * @return T
     */
    public function change(Closure $change): mixed
    {
        return $this->withTables(fn(): mixed => $this->database->transactional(function () use ($change): mixed {
            if ($this->database->incrementColumn(self::REVISION, 'revision', ['id' => 1]) !== 1) {
                throw new LogicException('The table permission_revision has no row. ' . self::howToCreateTables());
            }

            return $change();
        }));
    }

    /**
     * @return array<string, array{label: string, description: string, inherits: list<string>, created_at: int}>
     */
    public function roles(): array
    {
        $roles = [];
        foreach ($this->read(self::ROLES, [], 'name') as $row) {
            $roles[(string) $row['name']] = [
                'label' => (string) $row['label'],
                'description' => (string) $row['description'],
                'inherits' => \array_values(\array_diff(\explode(',', (string) $row['inherits']), [''])),
                'created_at' => (int) $row['created_at'],
            ];
        }

        return $roles;
    }

    /**
     * @return array<string, array{allow: array<string, string>, deny: array<string, string>}> Role => patterns with their source
     */
    public function roleRules(): array
    {
        $rules = [];
        foreach ($this->read(self::ROLE_RULES, [], 'permission') as $row) {
            $role = (string) $row['role_name'];
            $rules[$role] ??= ['allow' => [], 'deny' => []];
            $rules[$role][self::isYes($row['is_allowed']) ? 'allow' : 'deny'][(string) $row['permission']] = "role {$role}";
        }

        return $rules;
    }

    /**
     * @return list<array{given: AssignedRole, note: string, granted_by: string, created_at: int}>
     */
    public function userRoles(int $userId): array
    {
        return \array_map(static fn(array $row): array => [
            'given' => new AssignedRole((string) $row['role_name'], (string) $row['scope'], self::time($row['expires_at'])),
            'note' => (string) $row['note'],
            'granted_by' => (string) $row['granted_by'],
            'created_at' => (int) $row['created_at'],
        ], $this->read(self::USER_ROLES, ['user_id' => $userId], 'id'));
    }

    /**
     * @return list<array{given: AssignedRule, note: string, granted_by: string, created_at: int}>
     */
    public function userRules(int $userId): array
    {
        return \array_map(static fn(array $row): array => [
            'given' => new AssignedRule(
                (string) $row['permission'],
                self::isYes($row['is_allowed']),
                (string) $row['scope'],
                self::time($row['expires_at']),
            ),
            'note' => (string) $row['note'],
            'granted_by' => (string) $row['granted_by'],
            'created_at' => (int) $row['created_at'],
        ], $this->read(self::USER_RULES, ['user_id' => $userId], 'id'));
    }

    /**
     * @param list<string> $inherits
     */
    public function saveRole(string $name, string $label, string $description, array $inherits): void
    {
        $this->database->upsertRow(self::ROLES, [
            'name' => $name,
            'label' => $label,
            'description' => $description,
            'inherits' => \implode(',', $inherits),
            'created_at' => \time(),
        ], ['name'], ['label', 'description', 'inherits']);
    }

    /**
     * Removes the role with everything that names it, so a later role of the same name does not get old holders.
     */
    public function deleteRole(string $name): void
    {
        $this->database->deleteRows(self::ROLES, ['name' => $name]);
        $this->database->deleteRows(self::ROLE_RULES, ['role_name' => $name]);
        $this->database->deleteRows(self::USER_ROLES, ['role_name' => $name]);
    }

    public function saveRoleRule(string $role, string $pattern, bool $isAllowed): void
    {
        $this->database->upsertRow(
            self::ROLE_RULES,
            ['role_name' => $role, 'permission' => $pattern, 'is_allowed' => (int) $isAllowed],
            ['role_name', 'permission'],
        );
    }

    public function deleteRoleRule(string $role, string $pattern): bool
    {
        return $this->database->deleteRows(self::ROLE_RULES, ['role_name' => $role, 'permission' => $pattern]) > 0;
    }

    public function saveUserRole(int $userId, AssignedRole $given, string $note, string $grantedBy): void
    {
        $this->database->upsertRow(self::USER_ROLES, [
            'user_id' => $userId,
            'role_name' => $given->role,
            'scope' => $given->scope,
            'expires_at' => $given->expiresAt,
            'note' => $note,
            'granted_by' => $grantedBy,
            'created_at' => \time(),
        ], ['user_id', 'role_name', 'scope']);
    }

    public function deleteUserRole(int $userId, string $role, string $scope): bool
    {
        return $this->database->deleteRows(self::USER_ROLES, ['user_id' => $userId, 'role_name' => $role, 'scope' => $scope]) > 0;
    }

    public function saveUserRule(int $userId, AssignedRule $given, string $note, string $grantedBy): void
    {
        $this->database->upsertRow(self::USER_RULES, [
            'user_id' => $userId,
            'permission' => $given->pattern,
            'is_allowed' => (int) $given->isAllowed,
            'scope' => $given->scope,
            'expires_at' => $given->expiresAt,
            'note' => $note,
            'granted_by' => $grantedBy,
            'created_at' => \time(),
        ], ['user_id', 'permission', 'scope']);
    }

    public function deleteUserRule(int $userId, string $pattern, string $scope): bool
    {
        return $this->database->deleteRows(self::USER_RULES, ['user_id' => $userId, 'permission' => $pattern, 'scope' => $scope]) > 0;
    }

    public function userExists(int $userId): bool
    {
        return $this->database->exists($this->usersTable, [$this->userKey => $userId]);
    }

    /**
     * @return int|null Id of the person with this e-mail address
     */
    public function findUserByEmail(string $email): ?int
    {
        $id = $this->database->fetchValue($this->usersTable, $this->userKey, ['email' => $email]);

        return $id === null ? null : (int) $id;
    }

    /**
     * @return string|null Name of the role from the column `role_id`
     */
    public function mainRole(int $userId): ?string
    {
        $roleId = $this->database->fetchValue($this->usersTable, 'role_id', [$this->userKey => $userId]);
        $name = $roleId === null ? null : $this->database->fetchValue('allowed_values', 'value_key', [
            'id' => (int) $roleId,
            'table_name' => 'users',
            'column_name' => 'role_id',
            'is_active' => 1,
        ]);

        return $name === null ? null : (string) $name;
    }

    /**
     * Values of other columns of a person, for `automaticRoles`.
     *
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    public function valuesOf(int $userId, array $columns): array
    {
        return $columns === [] ? [] : $this->database->fetchRow($this->usersTable, [$this->userKey => $userId], $columns) ?? [];
    }

    /**
     * Gives the main role. A role that is not on the list `users.role_id` yet, such as one from the configuration, is added.
     */
    public function setMainRole(int $userId, string $role): void
    {
        $roleId = $this->listedRoles()[$role]['id'] ?? $this->listRole($role, $role);
        $this->database->updateRows($this->usersTable, ['role_id' => $roleId], [$this->userKey => $userId]);
    }

    /**
     * Roles from the list `users.role_id` of the table `allowed_values`, also the ones that were switched off.
     *
     * @return array<string, array{id: int, is_active: bool, is_system: bool, label: string, description: string}>
     */
    public function listedRoles(): array
    {
        $roles = [];
        $criteria = ['table_name' => 'users', 'column_name' => 'role_id'];
        foreach ($this->database->fetchRows('allowed_values', $criteria, orderBy: 'sort_order', limit: 0) as $row) {
            $roles[(string) $row['value_key']] = [
                'id' => (int) $row['id'],
                'is_active' => self::isYes($row['is_active']),
                'is_system' => self::isYes($row['is_system']),
                'label' => (string) $row['value_label'],
                'description' => (string) $row['description'],
            ];
        }

        return $roles;
    }

    /**
     * Adds a role to the list `users.role_id`, so it can also be a main role.
     *
     * @return int Its number
     */
    public function listRole(string $name, string $label, string $description = ''): int
    {
        return new AllowedValueWriter($this->database)->add('users.role_id', $name, $label, $description);
    }

    public function describeListedRole(int $id, string $label, string $description): void
    {
        $this->database->updateRows('allowed_values', ['value_label' => $label, 'description' => $description], ['id' => $id]);
    }

    public function switchListedRole(int $id, bool $isActive): void
    {
        $this->database->updateRows('allowed_values', ['is_active' => (int) $isActive], ['id' => $id]);
    }

    public function removeListedRole(int $id): void
    {
        $this->database->deleteRows('allowed_values', ['id' => $id]);
    }

    /**
     * @return int Number of people whose main role has this number
     */
    public function countMainRole(int $id): int
    {
        return $this->database->countRows($this->usersTable, ['role_id' => $id]);
    }

    /**
     * People who have one of the roles in any place, now.
     *
     * @param list<string> $roles
     * @param array<string, list<int>> $values Column of the table of people => numbers that also give one of the roles
     * @param bool $isEverybody Whether every person has one of the roles
     * @return array{ids: list<int>, total: int}
     */
    public function holders(array $roles, array $values, bool $isEverybody, int $limit): array
    {
        $key = $this->database->quoteIdentifier($this->userKey);
        $from = " FROM {$this->database->quotedTable($this->usersTable)}";
        $given = [];
        if (!$isEverybody) {
            $marks = static fn(array $list): string => \implode(', ', \array_fill(0, \count($list), '?'));
            $values['role_id'] = [
                ...$values['role_id'] ?? [],
                ...\array_column(\array_intersect_key($this->listedRoles(), \array_flip($roles)), 'id'),
            ];
            $conditions = [];
            foreach (\array_filter($values) as $column => $ids) {
                $conditions[] = "{$this->database->quoteIdentifier($column)} IN ({$marks($ids)})";
                $given = [...$given, ...$ids];
            }
            $conditions[] = "{$key} IN (SELECT user_id FROM {$this->database->quotedTable(self::USER_ROLES)}"
                . " WHERE role_name IN ({$marks($roles)}) AND (expires_at IS NULL OR expires_at > ?))";
            $given = [...$given, ...$roles, \time()];
            $from .= ' WHERE ' . \implode(' OR ', $conditions);
        }
        $list = $this->database->getDatabasePlatform()->modifyLimitQuery("SELECT {$key} AS id{$from} ORDER BY {$key}", $limit);

        return [
            'ids' => \array_map(\intval(...), \array_column($this->database->rawQuery($list, $given), 'id')),
            'total' => (int) ($this->database->rawQuery("SELECT COUNT(*) AS people{$from}", $given)[0]['people'] ?? 0),
        ];
    }

    public function addRequest(PermissionChange $change, int $requesterId, string $requesterName, int $expiresAt): int
    {
        return (int) $this->database->insertRow(self::REQUESTS, [
            'change_name' => $change->method,
            'arguments' => \json_encode($change->arguments, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            'requester_id' => $requesterId,
            'requester_name' => $requesterName,
            'created_at' => \time(),
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * @return array{id: int, change: PermissionChange, requester_id: int, requester_name: string, created_at: int, expires_at: int}|null
     *         Null when the request does not wait any more
     */
    public function waitingRequest(int $id): ?array
    {
        return $this->waitingRequests($id)[0] ?? null;
    }

    /**
     * @return list<array{id: int, change: PermissionChange, requester_id: int, requester_name: string, created_at: int, expires_at: int}>
     */
    public function waitingRequests(?int $id = null, ?int $requesterId = null): array
    {
        $criteria = \array_filter(['id' => $id, 'requester_id' => $requesterId], static fn(?int $value): bool => $value !== null);
        $rows = $this->read(self::REQUESTS, ['state' => 'waiting', ...$criteria], 'id');

        return \array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'change' => new PermissionChange((string) $row['change_name'], \json_decode((string) $row['arguments'], true, 8, \JSON_THROW_ON_ERROR)),
            'requester_id' => (int) $row['requester_id'],
            'requester_name' => (string) $row['requester_name'],
            'created_at' => (int) $row['created_at'],
            'expires_at' => (int) $row['expires_at'],
        ], \array_values(\array_filter($rows, static fn(array $row): bool => (int) $row['expires_at'] > \time())));
    }

    public function closeRequest(int $id, bool $isApproved, PermissionActor $by, string $note = ''): void
    {
        $this->database->updateRows(self::REQUESTS, [
            'state' => $isApproved ? 'approved' : 'rejected',
            'decided_at' => \time(),
            'decided_by' => $by->userId,
            'decided_name' => $by->name,
            'note' => $note,
        ], ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $details
     */
    public function addHistory(
        PermissionActor $actor,
        string $action,
        ?int $userId,
        string $role,
        string $permission,
        string $scope,
        array $details,
    ): void {
        $this->database->insertRow(self::HISTORY, [
            'happened_at' => \time(),
            'actor_id' => $actor->userId,
            'actor_name' => $actor->name,
            'action' => $action,
            'user_id' => $userId,
            'role_name' => $role,
            'permission' => $permission,
            'scope' => $scope,
            'details' => \json_encode($details, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * @return list<array<string, mixed>> From the newest change
     */
    public function history(?int $userId = null, string $role = '', int $limit = 50, int $offset = 0): array
    {
        $criteria = \array_filter(['user_id' => $userId, 'role_name' => $role === '' ? null : $role], static fn(mixed $value): bool => $value !== null);

        return \array_map(static fn(array $row): array => [
            'happened_at' => (int) $row['happened_at'],
            'actor_id' => self::time($row['actor_id']),
            'actor_name' => (string) $row['actor_name'],
            'action' => (string) $row['action'],
            'user_id' => self::time($row['user_id']),
            'role' => (string) $row['role_name'],
            'permission' => (string) $row['permission'],
            'scope' => (string) $row['scope'],
            'details' => \json_decode((string) $row['details'], true, 16, \JSON_THROW_ON_ERROR),
        ], $this->withTables(fn(): array => $this->database->fetchRows(
            self::HISTORY,
            $criteria,
            orderBy: 'id',
            direction: SortDirection::Descending,
            limit: \clamp($limit, 1, 200),
            offset: \max(0, $offset),
        )));
    }

    /**
     * Rows that give nothing any more: ended, or of people who no longer exist.
     *
     * @return int Number of removed rows
     */
    public function removeUnused(): int
    {
        $removed = 0;
        foreach ([self::USER_ROLES, self::USER_RULES, ApiKeys::TABLE] as $table) {
            $quoted = $this->database->quotedTable($table);
            $users = $this->database->quotedTable($this->usersTable);
            $key = $this->database->quoteIdentifier($this->userKey);
            $removed += $this->database->rawExecute("DELETE FROM {$quoted} WHERE expires_at IS NOT NULL AND expires_at <= ?", [\time()]);
            $removed += $this->database->rawExecute("DELETE FROM {$quoted} WHERE user_id NOT IN (SELECT {$key} FROM {$users})");
        }
        $removed += $this->database->rawExecute(
            "DELETE FROM {$this->database->quotedTable(self::REQUESTS)} WHERE state = 'waiting' AND expires_at <= ?",
            [\time()],
        );

        return $removed;
    }

    /**
     * @param list<string> $roles
     * @return int Number of people who have one of these roles everywhere and without an end
     */
    public function countHolders(array $roles): int
    {
        $people = [];
        foreach (\array_intersect_key($this->listedRoles(), \array_flip($roles)) as $role) {
            if ($role['is_active']) {
                $people = [...$people, ...$this->database->pluck($this->usersTable, $this->userKey, ['role_id' => $role['id']], limit: 0)];
            }
        }
        foreach ($roles as $name) {
            foreach ($this->read(self::USER_ROLES, ['role_name' => $name, 'scope' => ''], 'id') as $row) {
                if ($row['expires_at'] === null) {
                    $people[] = $row['user_id'];
                }
            }
        }

        return \count(\array_unique(\array_map(\intval(...), $people)));
    }

    /**
     * Names used in the database, to find ones that no longer mean anything.
     *
     * @return array{roles: list<string>, permissions: list<string>}
     */
    public function usedNames(): array
    {
        $distinct = fn(string $table, string $column): array => \array_column(
            $this->database->rawQuery("SELECT DISTINCT {$column} FROM {$this->database->quotedTable($table)}"),
            $column,
        );

        return $this->withTables(static fn(): array => [
            'roles' => \array_values(\array_unique([...$distinct(self::ROLE_RULES, 'role_name'), ...$distinct(self::USER_ROLES, 'role_name')])),
            'permissions' => \array_values(\array_unique([
                ...$distinct(self::ROLE_RULES, 'permission'),
                ...$distinct(self::USER_RULES, 'permission'),
            ])),
        ]);
    }

    /**
     * @param array<string, mixed> $criteria
     * @return list<array<string, mixed>> All rows, because a cut list could lose a refusal
     */
    private function read(string $table, array $criteria, string $orderBy): array
    {
        return $this->withTables(fn(): array => $this->database->fetchRows($table, $criteria, orderBy: $orderBy, limit: 0));
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function withTables(Closure $work): mixed
    {
        try {
            return $work();
        } catch (TableNotFoundException $e) {
            throw new LogicException('The permission manager has no tables in the database. ' . self::howToCreateTables(), previous: $e);
        }
    }

    private static function howToCreateTables(): string
    {
        return 'Run: php atom.php module:migrate PermissionManager';
    }

    private static function isYes(mixed $value): bool
    {
        return $value === true || (int) $value === 1;
    }

    private static function time(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
