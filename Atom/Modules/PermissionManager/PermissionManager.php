<?php

declare(strict_types=1);

namespace Atom\Modules\PermissionManager;

use Atom\AllowedValue\AllowedValues;
use Atom\Atom;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\Exception\ForbiddenException;
use Atom\Exception\UnauthorizedException;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Permission\ConfigPermissionSource;
use Atom\Permission\RoleBook;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Terminal\Terminal;
use Atom\User\UserModel;
use LogicException;
use Override;

/**
 * Extends the permissions of the core with roles and rules kept in the database, roles valid in one place or for some
 * time, approval by a second person, keys for programs, the history of changes, an API and terminal commands. It has no pages, so every application makes its own:
 *
 *     $manager = Atom::$app->modul->get('PermissionManager');
 *     $manager->admin()->assignRole($userId, 'moderator', in: 'forum:3', until: strtotime('+7 days'));
 *
 * Checking permissions does not change: `Atom::$app->permissions` and `can()` also use the database now.
 */
final class PermissionManager implements AtomModuleInterface
{
    public const string VERSION = '1.0.0';

    private ?Atom $app = null;
    private PermissionParts $parts;
    private ?AccessStore $store = null;
    private ?DatabasePermissionSource $source = null;

    public function __construct()
    {
        $this->parts = new PermissionParts();
    }

    #[Override]
    public function getName(): string
    {
        return 'PermissionManager';
    }

    #[Override]
    public function getVersion(): string
    {
        return self::VERSION;
    }

    #[Override]
    public function dependencies(): array
    {
        return ['UserAuth'];
    }

    #[Override]
    public function boot(Atom $app): void
    {
        if ($app->db === null) {
            // Going on without the database would lose the refusals stored there.
            throw new LogicException('The module PermissionManager needs a database. Set MODULE_PERMISSION_MANAGER=false to work without one.');
        }

        $this->app = $app;
        $this->parts = self::configuredParts();
        $hasModel = \is_subclass_of($app->userClass, UserModel::class);
        $this->store = $hasModel
            ? new AccessStore($app->db, $app->userClass::tableName(), $app->userClass::primaryKey())
            : new AccessStore($app->db);
        $this->source = new DatabasePermissionSource($app->permissions->configured(), $this->store, $this->parts);
        $app->permissions->useSource($this->source);

        if ($this->parts->apiKeys) {
            $keys = new ApiKeys($app->db);
            $app->on(Atom::EVENT_BEFORE_REQUEST, static fn() => self::readKey($app, $keys));
        }
        if ($this->parts->api) {
            new PermissionApi($this)->register($app->atpi);
        }
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return new PermissionCommands($this)->register($terminal);
    }

    public function parts(): PermissionParts
    {
        return $this->parts;
    }

    /**
     * Tools for changing permissions on behalf of the signed-in person. What they may do depends on their own
     * permissions.
     *
     * @param PermissionActor|null $actor Another actor, for example `PermissionActor::trusted('installer')`
     * @throws ForbiddenException When nobody is signed in, or a program came with a key or a token
     */
    public function admin(?PermissionActor $actor = null): PermissionAdmin
    {
        [$app, $store, $source] = $this->started();

        return new PermissionAdmin(
            $store,
            $source,
            $this->parts,
            $this->rights($actor),
            self::approvalRules(),
            static function () use ($app): void {
                $app->permissions->forget();
                $app->allowedValues?->forget();
            },
            $app->log,
        );
    }

    /**
     * Tools for making keys, with which programs act for the signed-in person.
     *
     * @param PermissionActor|null $actor Another actor, for example `PermissionActor::trusted('installer')`
     * @throws ForbiddenException When nobody is signed in, or a program came with a key or a token
     */
    public function apiKeys(?PermissionActor $actor = null): ApiKeyAdmin
    {
        [$app, $store, $source] = $this->started();

        $database = $app->db ?? throw new LogicException('Keys of programs need a database.');

        return new ApiKeyAdmin($store, new ApiKeys($database), $source, $this->parts, $this->rights($actor), $app->log);
    }

    /**
     * The same tools for the terminal, which works without the running application.
     *
     * @return array{admin: PermissionAdmin, keys: ApiKeyAdmin, store: AccessStore, source: DatabasePermissionSource, parts: PermissionParts}
     */
    public function forTerminal(Database $database): array
    {
        $parts = self::configuredParts();
        $store = new AccessStore($database);
        $values = new AllowedValues(new SafetyDataStructureVariable($database, cacheTtl: 0));
        $source = new DatabasePermissionSource(
            new ConfigPermissionSource(RoleBook::fromConfig(self::config()), $values->list(...)),
            $store,
            $parts,
        );
        $rights = new ActorRights(PermissionActor::trusted('terminal'), $store, $source);

        return [
            'admin' => new PermissionAdmin($store, $source, $parts, $rights, self::approvalRules(), $values->forget(...)),
            'keys' => new ApiKeyAdmin($store, new ApiKeys($database), $source, $parts, $rights),
            'store' => $store,
            'source' => $source,
            'parts' => $parts,
        ];
    }

    /**
     * Signs in the owner of the key sent in `X-API-Key`, only for this request and only with what the key was made for.
     *
     * @throws UnauthorizedException When the key is wrong, so a program does not go on as a guest or as somebody else
     */
    private static function readKey(Atom $app, ApiKeys $keys): void
    {
        $key = $app->currentRequest()->getApiKey();
        if ($key === null || !\str_starts_with($key, ApiKeys::PREFIX)) {
            return;
        }

        $app->user = null;
        $app->permissionLimit = [];
        $found = $keys->read($key) ?? throw new UnauthorizedException();
        $user = self::loadUser($app, $found['user_id']);
        if ($user === null || !$user->isAllowedToSignIn()) {
            throw new UnauthorizedException();
        }
        $app->user = $user;
        $app->permissionLimit = $found['permissions'];
    }

    private function rights(?PermissionActor $actor): ActorRights
    {
        [$app, $store, $source] = $this->started();
        if ($actor === null) {
            $user = $app->user ?? throw new ForbiddenException();
            if ($app->permissionLimit !== null) {
                throw new ForbiddenException('Permissions and keys can be changed only by a person who signed in, not with a key or a token.');
            }
            $actor = PermissionActor::person($user);
        }

        return new ActorRights($actor, $store, $source, static fn(int $userId): ?UserModel => self::loadUser($app, $userId));
    }

    private static function loadUser(Atom $app, int $userId): ?UserModel
    {
        $class = $app->userClass;
        if (!\is_subclass_of($class, UserModel::class)) {
            return null;
        }
        $user = $class::findOne([$class::primaryKey() => $userId]);

        return $user instanceof UserModel ? $user : null;
    }

    /**
     * @return array{Atom, AccessStore, DatabasePermissionSource}
     */
    private function started(): array
    {
        if ($this->app === null || $this->store === null || $this->source === null) {
            throw new LogicException('The module PermissionManager has not started yet.');
        }

        return [$this->app, $this->store, $this->source];
    }

    private static function approvalRules(): ApprovalRules
    {
        $rules = self::config()['approval'] ?? [];

        return ApprovalRules::fromConfig(\is_array($rules) ? $rules : []);
    }

    private static function configuredParts(): PermissionParts
    {
        $parts = self::config()['manager'] ?? [];

        return PermissionParts::fromConfig(\is_array($parts) ? $parts : []);
    }

    /**
     * @return array<array-key, mixed> Content of `config/permission.php`
     */
    private static function config(): array
    {
        return Config::isLoaded('permission') ? Config::get('permission') : [];
    }
}
