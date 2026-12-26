<?php

declare(strict_types=1);

/**
 * Permissions: who may do what (`Atom\Permission\Permissions`, in code `Atom::$app->permissions` and `can()`)
 *
 * Whatever nobody allowed is refused. A name is made of parts with dots, for example `articles.edit`; in roles
 * `articles.*` means everything that starts with `articles.`, and `*` means everything.
 */

return [
    /**
     * All permissions of the application with their descriptions. Asking about a permission that is not here throws
     * an exception, which finds typing errors. An empty list turns this control off.
     *
     * Example: 'articles.edit' => 'Editing all articles'
     *
     * @var array<string, string>
     */
    'permissions' => [],

    /**
     * What each role may do. A refusal (`deny`) wins over every permission, also over one from another role.
     *
     * Roles of people come from the column `users.role_id`; their names are in the table `allowed_values`. A role switched
     * off there gives nothing.
     *
     * Example: 'editor' => ['inherits' => ['user'], 'allow' => ['articles.*'], 'deny' => ['articles.delete']]
     *
     * @var array<string, array{inherits?: list<string>, allow?: list<string>, deny?: list<string>}>
     */
    'roles' => [
        'guest' => ['allow' => []],
        'user' => ['inherits' => ['guest'], 'allow' => []],
    ],

    /**
     * Roles without limits. No refusal applies to them, so give them to as few people as possible.
     *
     * @var string|list<string>
     */
    'superRoles' => env('PERMISSION_SUPER_ROLES', 'super_admin'),

    /**
     * Role of a visitor who is not signed in, and a role that every signed-in person has besides their own.
     *
     * @var string
     */
    'guestRole' => (string) env('PERMISSION_GUEST_ROLE', 'guest'),
    'signedInRole' => (string) env('PERMISSION_SIGNED_IN_ROLE', 'user'),

    /**
     * Roles that people get by themselves from other columns of the table `users`, for example from the status or the type
     * of the account. The values are names from `allowed_values`, and every role must be in `roles` above. A role that only
     * refuses takes permissions away.
     *
     * Example:
     *     'users.status_id' => ['pending_verification' => 'unverified'],   // 'unverified' => ['deny' => ['comments.*']]
     *     'users.account_type_id' => ['premium' => 'premium_member'],
     *
     * @var array<string, array<string, string>>
     */
    'automaticRoles' => [],

    /**
     * Parts of the module `PermissionManager`, which keeps further roles and permissions in the database
     * (`MODULE_PERMISSION_MANAGER=true`, then `php atom.php module:migrate PermissionManager`).
     *
     * What a switched off part has stored does not count, refusals included. Only `temporary` differs: without it nothing
     * new can have an end, but ends set before still work.
     *
     * - `roles`: roles made in the application and rules added to any role
     * - `userRoles`: roles of a person besides the main one
     * - `userRules`: permissions and refusals of one person
     * - `scopes`: roles and permissions valid only in one place, such as `forum:3`
     * - `temporary`: roles and permissions that end by themselves
     * - `history`: record of every change in the database
     * - `approval`: changes named in `approval` below wait until a second person agrees
     * - `apiKeys`: keys for programs, sent in the header `X-API-Key`; without this part existing keys do not work
     * - `confirmPassword`: changes made through these addresses need a password typed a moment ago (`config/auth.php`,
     *   `passwordConfirmation`)
     * - `api`: addresses `/atpi/v1/permissions/...` for managing permissions over HTTP
     *
     * @var array<string, bool>
     */
    'manager' => [
        'roles' => (bool) env('PERMISSION_MANAGER_ROLES', true),
        'userRoles' => (bool) env('PERMISSION_MANAGER_USER_ROLES', true),
        'userRules' => (bool) env('PERMISSION_MANAGER_USER_RULES', true),
        'scopes' => (bool) env('PERMISSION_MANAGER_SCOPES', true),
        'temporary' => (bool) env('PERMISSION_MANAGER_TEMPORARY', true),
        'history' => (bool) env('PERMISSION_MANAGER_HISTORY', true),
        'approval' => (bool) env('PERMISSION_MANAGER_APPROVAL', true),
        'apiKeys' => (bool) env('PERMISSION_MANAGER_API_KEYS', true),
        'confirmPassword' => (bool) env('PERMISSION_MANAGER_CONFIRM_PASSWORD', true),
        'api' => (bool) env('PERMISSION_MANAGER_API', false),
    ],

    /**
     * Changes of permissions that need two people: one makes the change, another one agrees. The terminal does not need
     * anybody's consent and can give it, so an application with one administrator does not get stuck.
     *
     * - `roles`: giving one of these roles to a person, or letting it do more
     * - `permissions`: giving any of these permissions, for example `payments.*`
     * - `hours`: how long a change waits
     *
     * Taking permissions away never waits.
     *
     * @var array{roles: string|list<string>, permissions: string|list<string>, hours: int}
     */
    'approval' => [
        'roles' => env('PERMISSION_APPROVAL_ROLES', 'super_admin'),
        'permissions' => env('PERMISSION_APPROVAL_PERMISSIONS', ''),
        'hours' => (int) env('PERMISSION_APPROVAL_HOURS', 72),
    ],
];
