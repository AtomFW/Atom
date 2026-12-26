<?php

declare(strict_types=1);

use Atom\AllowedValue\AllowedList;
use Atom\Async\Async;
use Atom\Async\AsyncEventQueue;
use Atom\Async\Future;
use Atom\Async\QueuedAsyncEvent;
use Atom\Async\RuntimeDetector;
use Atom\Atpi\Atpi;
use Atom\Atom;
use Atom\Component\Cache\CacheWrapper;
use Atom\Config\DotConfig;
use Atom\Config\EnvironmentVariables;
use Atom\DataBase\Database;
use Atom\LiveData\LiveData;
use Atom\Modules\AccessGuard\AccessGuard;
use Atom\Modules\AtomExchange\AtomExchange;
use Atom\Quick\Quick;
use Atom\Router;
use Atom\Runner\Runner;
use Atom\Security\RateLimiter;
use Atom\Support\AtomDataSentinel;
use Atom\Support\DataRegistry;
use Atom\Uuid\UidFactory;

if (!\function_exists('env')) {
    /**
     * Retrieves and normalizes a configuration value from `$_ENV`, falling back to `$default`.
     */
    function env(string $key, mixed $default = null): mixed
    {
        return EnvironmentVariables::getEnvironmentVariable($key, $default);
    }
}

if (!\function_exists('config')) {
    /**
     * Developer-friendly dot-notation configuration reader (`'atom.core.version'`, `'connectionInformation.extension'`).
     */
    function config(string $path, mixed $default = null, bool $useDefaultChoice = true): mixed
    {
        return DotConfig::get($path, $default, $useDefaultChoice);
    }
}

if (!\function_exists('atom_config')) {
    /**
     * Alias for `config()` providing dot-notation access to Atom and application configuration.
     */
    function atom_config(string $path, mixed $default = null, bool $useDefaultChoice = true): mixed
    {
        return DotConfig::get($path, $default, $useDefaultChoice);
    }
}

if (!\function_exists('quick')) {
    /**
     * Quick placeholders: `quick()->set('shop.open', true)` gives a value to all views, `quick()->render($text, $values)`
     * fills in a text.
     */
    function quick(): Quick
    {
        return isset(Atom::$app) && isset(Atom::$app->quick) ? Atom::$app->quick : Quick::fromConfig();
    }
}

if (!\function_exists('runner')) {
    /**
     * Own directives of Runner templates: `runner()->directive('price', ...)`, `runner()->if('premium', ...)`, and ready
     * HTML: `runner()->html('<b>new</b>')`.
     */
    function runner(): Runner
    {
        return isset(Atom::$app) && isset(Atom::$app->runner) ? Atom::$app->runner : new Runner();
    }
}

if (!\function_exists('can')) {
    /**
     * Tells whether the current person has the permission, also in views: `if (can('articles.edit', $article))`.
     *
     * @param mixed $about Thing given to the rule of the permission
     * @param string $in Place such as `forum:3`
     */
    function can(string $permission, mixed $about = null, string $in = ''): bool
    {
        return Atom::$app->permissions->can($permission, $about, $in);
    }
}

if (!\function_exists('t')) {
    /**
     * Text in the language of the visitor: `t('cart.items', ['count' => 3])`. Escape it before putting it in HTML.
     *
     * @param array<string, mixed> $values Values for the names in braces
     * @param string|null $locale Another language
     */
    function t(string $key, array $values = [], ?string $locale = null): string
    {
        $translator = Atom::$app->translator
            ?? throw new LogicException('t() needs the module Translation (MODULE_TRANSLATION=true).');

        return $translator->text($key, $values, $locale);
    }
}

if (!\function_exists('allowed')) {
    /**
     * Values allowed in a column, by name: `allowed('users.status_id')->id('active')`. A misspelt name throws an exception
     * with the correct ones.
     *
     * @param string $list Table and column from `allowed_values`
     */
    function allowed(string $list): AllowedList
    {
        $values = Atom::$app->allowedValues
            ?? throw new LogicException('allowed() needs a database, because the values are in the table allowed_values.');

        return $values->list($list);
    }
}

if (!\function_exists('atom_data')) {
    /**
     * Developer-friendly dot-notation application data registry helper (`'jakaśAplikacja.core.version'`).
     *
     * - `atom_data()` returns the active `DataRegistry` instance.
     * - `atom_data('app.core.version')` reads the value for that dot-path.
     * - `atom_data('app.core.version', '1.0.0')` assigns the value and returns it.
     * - `atom_data(['app.core.version' => '1.0.0'])` merges multiple entries and returns the registry array.
     *
     * @param string|array<string, mixed>|null $keyOrMap
     */
    function atom_data(
        string|array|null $keyOrMap = null,
        mixed $value = AtomDataSentinel::Unset,
        ?DataRegistry $registry = null,
    ): mixed {
        $bag = $registry
            ?? (isset(Atom::$app) && isset(Atom::$app->data) ? Atom::$app->data : (isset(Atom::$app) && isset(Atom::$app->view) ? Atom::$app->view->data() : new DataRegistry()));

        if ($keyOrMap === null) {
            return $bag;
        }

        if (\is_array($keyOrMap)) {
            $bag->merge($keyOrMap);
            return $bag->toArray();
        }

        if ($value !== AtomDataSentinel::Unset) {
            $bag->set($keyOrMap, $value);
            return $value;
        }

        return $bag->get($keyOrMap);
    }
}

if (!\function_exists('_atom_async_fiber_registry')) {
    /**
     * Zero-leak WeakMap binding active `\Fiber` instances to the `Async` engine that spawned them.
     *
     * @return \WeakMap<object, Async>
     */
    function _atom_async_fiber_registry(): \WeakMap
    {
        /** @var \WeakMap<object, Async>|null $map */
        static $map = null;
        if ($map === null) {
            /** @var \WeakMap<object, Async> $created */
            $created = new \WeakMap();
            $map = $created;
        }

        return $map;
    }
}

if (!\function_exists('atom_async')) {
    /**
     * Returns the active `Atom\Async\Async` Fiber & Swoole coroutine engine for Atom and client applications.
     */
    function atom_async(): Async
    {
        $currentFiber = \Fiber::getCurrent();
        if ($currentFiber !== null) {
            $registry = \_atom_async_fiber_registry();
            if (isset($registry[$currentFiber])) {
                return $registry[$currentFiber];
            }
        }

        if (isset(Atom::$app) && isset(Atom::$app->async)) {
            return Atom::$app->async;
        }

        return new Async();
    }
}

if (!\function_exists('async_all')) {
    /**
     * Executes an array of callables concurrently across PHP 8.6 Fibers or Swoole coroutines, preserving keys.
     *
     * @template TKey of array-key
     * @template TVal
     * @param array<TKey, callable(): TVal> $tasks
     * @return array<TKey, TVal>
     */
    function async_all(array $tasks, int $concurrency = 0, \Time\Duration|int|float|null $timeout = null): array
    {
        return atom_async()->all($tasks, $concurrency, $timeout);
    }
}

if (!\function_exists('async_spawn')) {
    /**
     * Spawns a callable asynchronously inside a PHP 8.6 `\Fiber` or Swoole coroutine and returns its `Future`.
     *
     * @template TVal
     * @param callable(mixed...): TVal $task
     * @return Future<TVal>
     */
    function async_spawn(callable $task, mixed ...$args): Future
    {
        return atom_async()->spawn($task, ...$args);
    }
}

if (!\function_exists('async_await')) {
    /**
     * Awaits an `Atom\Async\Future` with an optional `\Time\Duration` (or numeric seconds) deadline.
     *
     * @template TVal
     * @param Future<TVal> $future
     * @return TVal
     */
    function async_await(Future $future, \Time\Duration|int|float|null $timeout = null): mixed
    {
        return atom_async()->await($future, $timeout);
    }
}

if (!\function_exists('atom_runtime')) {
    /**
     * Returns the detected `Atom\Async\RuntimeDetector` (FPM / FastCGI / Swoole / OpenSwoole / post-response capability).
     */
    function atom_runtime(): RuntimeDetector
    {
        if (isset(Atom::$app) && isset(Atom::$app->runtime)) {
            return Atom::$app->runtime;
        }

        return RuntimeDetector::detect();
    }
}

if (!\function_exists('atom_async_queue')) {
    /**
     * Returns the active coroutine-safe `Atom\Async\AsyncEventQueue`.
     */
    function atom_async_queue(): AsyncEventQueue
    {
        if (isset(Atom::$app) && isset(Atom::$app->asyncQueue)) {
            return Atom::$app->asyncQueue;
        }

        return atom_async()->queue();
    }
}

if (!\function_exists('async_before_response')) {
    /**
     * Enqueues an asynchronous task to execute right BEFORE returning the HTTP response to the user.
     *
     * @template TVal
     * @param callable(): TVal $task
     * @return QueuedAsyncEvent<TVal>
     */
    function async_before_response(callable $task, \Time\Duration|int|float|null $delay = null, string $name = ''): QueuedAsyncEvent
    {
        return atom_async_queue()->beforeResponse($task, $delay, $name);
    }
}

if (!\function_exists('async_after_response')) {
    /**
     * Enqueues an asynchronous task to execute immediately AFTER sending the response to the user when PHP allows.
     *
     * @template TVal
     * @param callable(): TVal $task
     * @return QueuedAsyncEvent<TVal>
     */
    function async_after_response(callable $task, \Time\Duration|int|float|null $delay = null, string $name = ''): QueuedAsyncEvent
    {
        return atom_async_queue()->afterResponse($task, $delay, $name);
    }
}

if (!\function_exists('atom_uid')) {
    /**
     * Returns the active `Atom\Uuid\UidFactory` (UUID v1-v8 / ULID / TypeID / NanoID / KSUID / Snowflake).
     */
    function atom_uid(): UidFactory
    {
        if (isset(Atom::$app) && isset(Atom::$app->uid)) {
            return Atom::$app->uid;
        }

        return new UidFactory();
    }
}

if (!\function_exists('atom_atpi')) {
    /**
     * Returns the active `Atom\Atpi\Atpi` API subsystem instance.
     */
    function atom_atpi(): Atpi
    {
        if (isset(Atom::$app) && isset(Atom::$app->atpi)) {
            return Atom::$app->atpi;
        }

        return new Atpi(new Router(new \Atom\HttpFoundation\Request(), new \Atom\HttpFoundation\Response()));
    }
}

if (!\function_exists('atom_livedata')) {
    /**
     * Returns the active `Atom\LiveData\LiveData` SSE (`EventSource`) subsystem instance.
     */
    function atom_livedata(): LiveData
    {
        if (isset(Atom::$app) && isset(Atom::$app->liveData)) {
            return Atom::$app->liveData;
        }

        return new LiveData();
    }
}

if (!\function_exists('atom_ratelimiter')) {
    /**
     * Returns the active `Atom\Security\RateLimiter` instance.
     */
    function atom_ratelimiter(): RateLimiter
    {
        if (isset(Atom::$app) && isset(Atom::$app->rateLimiter)) {
            return Atom::$app->rateLimiter;
        }

        return new RateLimiter();
    }
}

if (!\function_exists('atom_cache')) {
    /**
     * Returns the active `Atom\Component\Cache\CacheWrapper` PSR-6 / PSR-16 cache pool bound to the Atom kernel.
     */
    function atom_cache(): CacheWrapper
    {
        if (isset(Atom::$app)) {
            return Atom::$app->getCache();
        }

        $wrapper = new CacheWrapper();
        $wrapper->initFilesystemAdapter('atom_atom', 1000);
        return $wrapper;
    }
}

if (!\function_exists('atom_db')) {
    /**
     * Returns the active `Atom\DataBase\Database` connection instance.
     */
    function atom_db(): Database
    {
        if (!isset(Atom::$app)) {
            throw new \RuntimeException('Atom kernel is not initialized; database connection is unavailable.');
        }

        return Atom::$app->getDatabase();
    }
}

if (!\function_exists('db_prefix')) {
    /**
     * Returns the configured database table prefix (or prefixes `$tableName` when provided).
     */
    function db_prefix(?string $tableName = null, bool $alreadyPrefixed = false): string
    {
        if (isset(Atom::$app) && Atom::$app->db !== null) {
            return Atom::$app->db->prefix($tableName, $alreadyPrefixed);
        }

        $configuredPrefix = Database::sanitizePrefix((string) DotConfig::get('database.driver.prefix', DotConfig::get('database.prefix', '')));
        if ($tableName === null || \trim($tableName) === '') {
            return $configuredPrefix;
        }

        return ($configuredPrefix !== '' && !$alreadyPrefixed)
            ? $configuredPrefix . $tableName
            : $tableName;
    }
}

if (!\function_exists('atom_exchange')) {
    /**
     * Returns the active `Atom\Modules\AtomExchange\AtomExchange` instance for encrypted inter-Atom data exchange.
     */
    function atom_exchange(): AtomExchange
    {
        if (isset(Atom::$app) && isset(Atom::$app->modul)) {
            $loaded = Atom::$app->modul->get('AtomExchange');
            if ($loaded instanceof AtomExchange) {
                return $loaded;
            }
        }

        $cfg = DotConfig::get('exchange', []);
        return new AtomExchange(\is_array($cfg) ? $cfg : []);
    }
}

if (!\function_exists('atom_access_guard')) {
    /**
     * Returns the active `Atom\Modules\AccessGuard\AccessGuard` IP/Fingerprint/Country blocker instance.
     */
    function atom_access_guard(): AccessGuard
    {
        if (isset(Atom::$app) && isset(Atom::$app->accessGuard)) {
            return Atom::$app->accessGuard;
        }

        $blockerCfg = DotConfig::get('app.security.blocker', []);
        return new AccessGuard(\is_array($blockerCfg) ? $blockerCfg : []);
    }
}

if (!\function_exists('deepclone_to_array')) {
    /**
     * Zero-copy PHP 8.6 fallback for Symfony 8.1 DeepCloner when ext-deepclone is not loaded.
     *
     * @param list<class-string>|null $allowedClasses
     * @return array<string, mixed>
     */
    function deepclone_to_array(mixed $value, ?array $allowedClasses = null, bool $allowNamedClosure = false): array
    {
        $isStatic = static function (mixed $v) use (&$isStatic): bool {
            if ($v === null || \is_scalar($v) || $v instanceof \UnitEnum) {
                return true;
            }
            if (\is_array($v)) {
                return \array_all($v, $isStatic);
            }
            return false;
        };

        if ($isStatic($value)) {
            return ['value' => $value];
        }

        if ($allowedClasses !== null) {
            $allowedMap = \array_fill_keys($allowedClasses, true);
            $seen = new \WeakMap();
            $checkGraph = static function (mixed $node) use (&$checkGraph, $allowedMap, $seen): void {
                if (\is_object($node)) {
                    if ($node instanceof \UnitEnum || isset($seen[$node])) {
                        return;
                    }
                    $seen[$node] = true;
                    if (!isset($allowedMap[$node::class])) {
                        throw new \ValueError(\sprintf('Class "%s" is not allowed in deepclone_to_array().', $node::class));
                    }
                    foreach ((array) $node as $propVal) {
                        $checkGraph($propVal);
                    }
                } elseif (\is_array($node)) {
                    foreach ($node as $item) {
                        $checkGraph($item);
                    }
                }
            };
            $checkGraph($value);
        }

        return [
            'prepared' => \is_object($value) ? 0 : -1,
            'classes' => \is_object($value) ? [$value::class] : [],
            'objectMeta' => \is_object($value) ? 1 : 0,
            'serialized' => \serialize($value),
        ];
    }
}

if (!\function_exists('deepclone_from_array')) {
    /**
     * Restores deep-cloned object graphs produced by deepclone_to_array().
     *
     * @param array<string, mixed> $payload
     * @param list<class-string>|null $allowedClasses
     */
    function deepclone_from_array(array $payload, ?array $allowedClasses = null, bool $allowNamedClosure = false): mixed
    {
        if (\array_key_exists('value', $payload)) {
            return $payload['value'];
        }

        if (!isset($payload['serialized']) || !\is_string($payload['serialized'])) {
            throw new \ValueError('Invalid deepclone payload.');
        }

        $options = ['allowed_classes' => $allowedClasses ?? true];
        $restored = \unserialize($payload['serialized'], $options);

        if ($allowedClasses !== null && $restored instanceof \__PHP_Incomplete_Class) {
            throw new \ValueError('Disallowed class encountered in deepclone_from_array().');
        }

        return $restored;
    }
}
