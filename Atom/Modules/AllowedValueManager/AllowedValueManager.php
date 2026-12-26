<?php

declare(strict_types=1);

namespace Atom\Modules\AllowedValueManager;

use Atom\AllowedValue\AllowedValues;
use Atom\Atom;
use Atom\Config\Config;
use Atom\DataBase\Database;
use Atom\Exception\ForbiddenException;
use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Modules\PermissionManager\PermissionActor;
use Atom\Permission\PublicRoute;
use Atom\Security\SafetyDataStructureVariable;
use Atom\Terminal\Terminal;
use LogicException;
use Override;

/**
 * Safe changes of the table `allowed_values`: with permissions, a history, an API and terminal commands. Reading the
 * lists with `allowed('users.status_id')` works without this module.
 *
 *     Atom::$app->modul->get('AllowedValueManager')->admin()->add('orders.status_id', 'packed', 'Packed');
 */
final class AllowedValueManager implements AtomModuleInterface
{
    public const string VERSION = '1.0.0';

    private ?Atom $app = null;

    #[Override]
    public function getName(): string
    {
        return 'AllowedValueManager';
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
        if ($app->db === null || $app->allowedValues === null) {
            throw new LogicException('The module AllowedValueManager needs a database. Set MODULE_ALLOWED_VALUE_MANAGER=false to work without one.');
        }

        $this->app = $app;
        $config = self::config();
        if (\filter_var($config['api'] ?? false, \FILTER_VALIDATE_BOOL)) {
            new AllowedValueApi($this)->register($app->atpi);
        }
        $public = self::names($config['scriptLists'] ?? '');
        if ($public !== []) {
            $app->router->get(
                '/_atom/allowed/{list:\w+\.\w+}',
                #[PublicRoute] static fn(Request $request, Response $response): string => self::sendToScript($app->allowedValues, $public, $request, $response),
            );
        }
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return new AllowedValueCommands($this)->register($terminal);
    }

    /**
     * Tools for changing values on behalf of the signed-in person, who needs the permission `values.edit`.
     *
     * @param PermissionActor|null $actor Another actor, for example `PermissionActor::trusted('installer')`
     * @throws ForbiddenException When nobody is signed in
     */
    public function admin(?PermissionActor $actor = null): AllowedValueAdmin
    {
        $app = $this->app;
        if ($app?->db === null || $app->allowedValues === null) {
            throw new LogicException('The module AllowedValueManager has not started yet.');
        }
        $can = null;
        if ($actor === null) {
            $user = $app->user ?? throw new ForbiddenException();
            $actor = PermissionActor::person($user);
            $can = $app->permissions->of($user)->can(...);
        }

        return self::tools($app->db, $app->allowedValues, $actor, $can);
    }

    /**
     * The same tools for the terminal, which works without the running application.
     */
    public function forTerminal(Database $database): AllowedValueAdmin
    {
        return self::tools(
            $database,
            // The cache of the application belongs to other processes, so they see a change after `cacheSeconds`.
            new AllowedValues(new SafetyDataStructureVariable($database, cacheTtl: 0)),
            PermissionActor::trusted('terminal'),
        );
    }

    private static function tools(Database $database, AllowedValues $values, PermissionActor $actor, ?\Closure $can = null): AllowedValueAdmin
    {
        $permission = Config::isLoaded('permission') ? Config::get('permission') : [];
        $needed = [];
        foreach ((array) ($permission['automaticRoles'] ?? []) as $list => $roles) {
            foreach (\array_keys((array) $roles) as $key) {
                $needed[] = "{$list}.{$key}";
            }
        }

        return new AllowedValueAdmin($database, $values, $actor, (array) (self::config()['usedIn'] ?? []), $needed, $can);
    }

    /**
     * @param list<string> $public
     */
    private static function sendToScript(AllowedValues $values, array $public, Request $request, Response $response): string
    {
        $list = (string) $request->getRouteParam('list');
        if (!\in_array($list, $public, true)) {
            throw new NotFoundException();
        }

        $content = $response->json($values->list($list)->forScript());
        $response->setHeader('Cache-Control', 'private, no-cache');
        $response->withETag(\hash('xxh128', $content));

        return $response->isNotModified($request) ? '' : $content;
    }

    /**
     * @return array<array-key, mixed> Part `allowedValues` of `config/database.php`
     */
    private static function config(): array
    {
        $database = Config::isLoaded('database') ? Config::get('database') : [];
        $config = \is_array($database) ? $database['allowedValues'] ?? [] : [];

        return \is_array($config) ? $config : [];
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $names): array
    {
        $names = \is_array($names) ? $names : \explode(',', (string) $names);

        return \array_values(\array_diff(\array_map(static fn(mixed $name): string => \trim((string) $name), $names), ['']));
    }
}
