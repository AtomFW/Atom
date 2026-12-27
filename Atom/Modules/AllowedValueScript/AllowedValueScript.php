<?php

declare(strict_types=1);

namespace Atom\Modules\AllowedValueScript;

use Atom\AllowedValue\AllowedValues;
use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Permission\PublicRoute;
use Atom\Terminal\Terminal;
use LogicException;
use Override;

/**
 * Gives lists from the table `allowed_values` to JavaScript (`resources/js/AtomAllowed.js`):
 *
 *     const allowed = await AtomAllowed.load(['users.account_type_id']);
 *     allowed.list('users.account_type_id').id('private');
 *
 * Only lists named in `DB_ALLOWED_VALUES_SCRIPT_LISTS` are given, and anybody can read them. With none named there is no
 * address at all. The module only reads; lists are changed by `AllowedValueManager`.
 */
final class AllowedValueScript implements AtomModuleInterface
{
    public const string VERSION = '1.0.0';

    private const string ADDRESS = '/_atom/allowed';

    #[Override]
    public function getName(): string
    {
        return 'AllowedValueScript';
    }

    #[Override]
    public function getVersion(): string
    {
        return self::VERSION;
    }

    #[Override]
    public function dependencies(): array
    {
        return [];
    }

    #[Override]
    public function boot(Atom $app): void
    {
        $public = self::publicLists();
        if ($public === []) {
            return;
        }
        $values = $app->allowedValues
            ?? throw new LogicException('DB_ALLOWED_VALUES_SCRIPT_LISTS needs a database, because the lists are in the table allowed_values.');

        $app->router->get(
            self::ADDRESS,
            #[PublicRoute] static function (Request $request, Response $response) use ($values, $public): string {
                $wanted = $request->query('lists');

                return self::send(\is_string($wanted) && $wanted !== '' ? \explode(',', $wanted) : $public, $values, $public, $request, $response);
            },
        );
        $app->router->get(
            self::ADDRESS . '/{list:\w+\.\w+}',
            #[PublicRoute] static fn(Request $request, Response $response): string
                => self::send(Settings::text($request->getRouteParam('list')), $values, $public, $request, $response),
        );
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return $terminal;
    }

    /**
     * @param string|list<string> $wanted One list, or many given together under their names
     * @param list<string> $public
     */
    private static function send(string|array $wanted, AllowedValues $values, array $public, Request $request, Response $response): string
    {
        if (\array_diff((array) $wanted, $public) !== []) {
            throw new NotFoundException();
        }

        $content = $response->json(\is_string($wanted) ? $values->list($wanted)->forScript() : $values->forScript($wanted));
        // The labels are in the language of the visitor.
        $response->setHeader('Cache-Control', 'private, no-cache');
        $response->withETag(\hash('xxh128', $content));

        return $response->isNotModified($request) ? '' : $content;
    }

    /**
     * @return list<string> Setting `allowedValues.scriptLists` of `config/database.php`
     */
    private static function publicLists(): array
    {
        $database = Config::isLoaded('database') ? Config::get('database') : [];
        $names = Settings::of($database)->section('allowedValues')->all()['scriptLists'] ?? [];
        $names = \is_array($names) ? Settings::texts($names) : \explode(',', Settings::text($names));

        return \array_values(\array_unique(\array_diff(\array_map(\trim(...), $names), [''])));
    }
}
