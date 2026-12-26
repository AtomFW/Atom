<?php

declare(strict_types=1);

namespace Atom\Permission;

use Atom\AllowedValue\AllowedList;
use Atom\Atom;
use Atom\Exception\ForbiddenException;
use Atom\Modules\UserAuth\UserModel;
use Closure;
use LogicException;
use WeakMap;
use WeakReference;

/**
 * Permissions of the application (`Atom::$app->permissions`). What nobody allowed is refused.
 *
 * The order of a decision: a super role may do everything; a refusal wins over any permission; then the rule of the
 * permission answers; then the roles. Data that cannot be read stops the action with an exception.
 */
final class Permissions
{
    /** Places remembered for one person during a request. */
    private const int MAX_SCOPES = 256;

    private readonly ConfigPermissionSource $configured;
    private PermissionSourceInterface $source;

    /** @var array<string, Closure> */
    private array $rules = [];

    /** @var WeakMap<object, array{sheet: PermissionSheet, grants: array<string, PermissionGrants>}> Forgotten with the request */
    private WeakMap $known;

    /**
     * @param (Closure(): ?Atom)|null $app Gives the running application, from which the current person is taken
     */
    public function __construct(
        ConfigPermissionSource $configured = new ConfigPermissionSource(),
        private readonly ?Closure $app = null,
    ) {
        $this->configured = $configured;
        $this->source = $configured;
        $this->known = self::emptyMap();
    }

    /**
     * @param array<array-key, mixed> $config Content of `config/permission.php`
     */
    public static function forApplication(Atom $app, array $config): self
    {
        $kernel = WeakReference::create($app);
        $lists = static fn(string $name): ?AllowedList => $kernel->get()?->allowedValues?->list($name);

        return new self(new ConfigPermissionSource(RoleBook::fromConfig($config), $lists), static fn(): ?Atom => $kernel->get());
    }

    /**
     * Roles and rules written in the configuration, on which other sources may build.
     */
    public function configured(): ConfigPermissionSource
    {
        return $this->configured;
    }

    /**
     * Takes roles and permissions from another place. Call it while the application starts.
     */
    public function useSource(PermissionSourceInterface $source): self
    {
        $this->source = $source;
        $this->forget();

        return $this;
    }

    public function source(): PermissionSourceInterface
    {
        return $this->source;
    }

    /**
     * Adds a rule for one permission, for example that authors may edit their own articles:
     *
     *     $app->permissions->rule('articles.edit', static fn(?UserModel $user, mixed $article): ?bool
     *         => $user !== null && $article instanceof Article && $article->authorId === $user->id ? true : null);
     *
     * True allows, false refuses and null leaves the decision to the roles. A route asks without a thing, so then
     * `$article` is null. Register rules while the application starts, because they apply to every visitor.
     *
     * @param Closure(?UserModel, mixed, string): ?bool $rule Gets the person, the thing and the place
     */
    public function rule(string $permission, Closure $rule): self
    {
        PermissionPattern::assertName($permission);
        $this->configured->book()->assertPermissionKnown($permission);
        if (isset($this->rules[$permission])) {
            throw new LogicException("The permission \"{$permission}\" already has a rule.");
        }
        $this->rules[$permission] = $rule;

        return $this;
    }

    /**
     * Names what the key or the token of the current request may be used for. Null means that the person signed in, so
     * nothing narrows their permissions.
     *
     * @return list<string>|null Permissions or groups such as `articles.*`
     */
    public function limit(): ?array
    {
        return $this->app()?->permissionLimit;
    }

    /**
     * Permissions of the person who sent the current request.
     */
    public function current(): UserPermissions
    {
        return new UserPermissions($this, $this->app()?->user);
    }

    /**
     * Permissions of any person; null means a visitor who is not signed in.
     */
    public function of(?UserModel $user): UserPermissions
    {
        return new UserPermissions($this, $user);
    }

    public function can(string $permission, mixed $about = null, string $in = ''): bool
    {
        return $this->current()->can($permission, $about, $in);
    }

    /**
     * @throws ForbiddenException When the current person does not have the permission
     */
    public function authorize(string $permission, mixed $about = null, string $in = ''): void
    {
        $this->current()->authorize($permission, $about, $in);
    }

    /**
     * Drops what was remembered during this request. Needed after roles or permissions change.
     */
    public function forget(): void
    {
        $this->known = self::emptyMap();
    }

    public function decideFor(?UserModel $user, string $permission, mixed $about = null, string $in = ''): PermissionDecision
    {
        PermissionPattern::assertName($permission);
        $this->configured->book()->assertPermissionKnown($permission);
        if ($this->isLimited($user) && !self::isWithin($permission, $this->limit() ?? [])) {
            return new PermissionDecision(false, 'the key or the token of this request was not made for it');
        }

        $grants = $this->grantsFor($user, $in);
        $decision = $grants->decide($permission);
        $isRefused = !$decision->isAllowed && \array_any(
            PermissionPattern::including($permission),
            static fn(string $pattern): bool => isset($grants->deny[$pattern]),
        );
        if ($grants->isSuper || $isRefused || !isset($this->rules[$permission])) {
            return $decision;
        }

        $answer = ($this->rules[$permission])($user, $about, $in);
        if ($answer !== null && !\is_bool($answer)) {
            throw new LogicException("The rule of the permission \"{$permission}\" must return true, false or null.");
        }

        return $answer === null ? $decision : new PermissionDecision($answer, 'the rule of this permission decided');
    }

    /**
     * Tells whether questions about this person are narrowed by the key or the token of the current request.
     */
    public function isLimited(?UserModel $user): bool
    {
        $current = $this->limit() === null ? null : $this->app()?->user;
        if ($current === null || $user === null) {
            return false;
        }

        // The same person may have been read from the database again.
        return $user === $current
            || ($user::class === $current::class && ($user->{$user::primaryKey()} ?? null) === ($current->{$current::primaryKey()} ?? null));
    }

    public function grantsFor(?UserModel $user, string $in = ''): PermissionGrants
    {
        // A guest is remembered under the request, which ends together with the visit.
        $key = $user ?? $this->app()?->request;
        if ($key === null) {
            return $this->source->sheetOf(null)->grants($in);
        }

        $known = $this->known[$key] ?? ['sheet' => $this->source->sheetOf($user), 'grants' => []];
        $grants = $known['grants'][$in] ?? null;
        if ($grants === null || ($grants->validUntil !== null && $grants->validUntil <= \time())) {
            $grants = $known['sheet']->grants($in);
            if (\count($known['grants']) >= self::MAX_SCOPES) {
                $known['grants'] = [];
            }
            $known['grants'][$in] = $grants;
            $this->known[$key] = $known;
        }

        return $grants;
    }

    public function noteRefusal(?UserModel $user, string $permission, string $in, PermissionDecision $decision): void
    {
        $app = $this->app();
        if ($app === null || !isset($app->log)) {
            return;
        }

        $app->log->notice('Access refused, because the permission is missing.', [
            'permission' => $permission,
            'place' => $in,
            'user_id' => $user === null ? null : ($user->{$user::primaryKey()} ?? null),
            'reason' => $decision->reason,
        ]);
    }

    /**
     * @param list<string> $limit
     */
    private static function isWithin(string $permission, array $limit): bool
    {
        return \array_any($limit, static fn(string $pattern): bool => PermissionPattern::contains($pattern, $permission));
    }

    private function app(): ?Atom
    {
        return $this->app !== null ? ($this->app)() : null;
    }

    /**
     * @return WeakMap<object, array{sheet: PermissionSheet, grants: array<string, PermissionGrants>}>
     */
    private static function emptyMap(): WeakMap
    {
        /** @var WeakMap<object, array{sheet: PermissionSheet, grants: array<string, PermissionGrants>}> $map */
        $map = new WeakMap();

        return $map;
    }
}
