<?php

declare(strict_types=1);

namespace Atom\Config;

use Atom\Atom;
use Atom\Exception\IO\Generative\FileNotFoundGenerativeException;
use InvalidArgumentException;
use RuntimeException;
use Stringable;

/**
 * Centralized configuration manager with `.env` loading, driver choice resolution,
 * and `var_export`-safe configuration caching in `runtime/cache/config/`.
 */
final class Config extends EnvironmentVariables
{
    protected const string PATH_CACHED_CONFIG = \DIRECTORY_SEPARATOR . 'runtime' . \DIRECTORY_SEPARATOR . 'cache' . \DIRECTORY_SEPARATOR . 'config' . \DIRECTORY_SEPARATOR;

    /**
     * @var array<string, array<string, mixed>>
     */
    protected static array $from = [];

    /**
     * @var list<string>
     */
    protected static array $configFileName = [
        'app',
        'database',
        'cache',
        'session',
        'mail',
        'auth',
        'filesystem',
        'modul',
        'logger',
        'cluster',
        'oauth',
        'exchange',
        'mcp',
        'profiler',
        'inspector',
        'async',
        'uid',
        'cron',
        'atpi',
        'updater',
        'http',
        'quick',
        'permission',
        'translation',
        'rotation',
    ];

    /**
     * Files added to Atom later, whose every setting has a default. Applications created before them start without them.
     *
     * @var list<string>
     */
    protected static array $optionalConfigFileName = ['http', 'quick', 'permission', 'translation', 'rotation'];

    /**
     * Files of the application found in `config/` when `APP_CONFIG_AUTOLOAD` is on.
     *
     * @var list<string>
     */
    private static array $ownFileName = [];

    public function __construct(
        string $appPath,
        bool $autoLoadConfig = true,
        bool $autoLoadConfigFromCache = true,
        ?string $environmentPath = null,
    ) {
        if ($autoLoadConfig) {
            self::autoLoad($appPath, $autoLoadConfigFromCache, $environmentPath);
        }
    }

    /**
     * Adds files of the application from the `config/` folder. They are read, cached and available through
     * `config('name.key')` like the files of Atom. Call it before `new Atom()`.
     *
     * @param string ...$fileNames Names without the `.php` extension
     */
    public static function register(string ...$fileNames): void
    {
        foreach ($fileNames as $fileName) {
            if (!self::isFileName($fileName)) {
                throw new InvalidArgumentException("'{$fileName}' is not a name of a configuration file.");
            }
            if (!\in_array($fileName, static::$configFileName, true)) {
                static::$configFileName[] = $fileName;
            }
        }
    }

    /**
     * A cache written before some file was added lacks it; the cache is then built again.
     */
    private static function isConfigCacheOutdated(string $appPath): bool
    {
        $cachedApp = $appPath . self::PATH_CACHED_CONFIG . 'app.php';
        self::$ownFileName = \is_file($cachedApp) ? self::ownFiles($appPath, Settings::of(require $cachedApp)->all()) : [];

        return \array_any(
            self::getConfigFileNames(),
            static fn(string $fileName): bool => !\is_file($appPath . self::PATH_CACHED_CONFIG . $fileName . '.php'),
        );
    }

    /**
     * Other files in `config/` than those of Atom. Names that cannot be used in `config('name.key')` are left out, such as
     * `shop.example.php`.
     *
     * @param array<string, mixed> $app Content of `config/app.php`; without `autoLoadConfig` no file is found
     * @return list<string>
     */
    public static function ownFiles(string $appPath, array $app): array
    {
        if (!Atom::resolveFlag($app['autoLoadConfig'] ?? false)) {
            return [];
        }
        $files = \array_filter(
            @\scandir(\rtrim($appPath, '/\\') . '/config') ?: [],
            static fn(string $file): bool => \str_ends_with($file, '.php'),
        );
        $names = \array_map(static fn(string $file): string => \basename($file, '.php'), $files);

        return \array_values(\array_filter(
            $names,
            static fn(string $name): bool => self::isFileName($name) && !\in_array($name, static::$configFileName, true),
        ));
    }

    private static function isFileName(string $name): bool
    {
        return \preg_match('/^[A-Za-z][\w-]*$/D', $name) === 1;
    }

    public static function autoLoad(
        string $appPath,
        bool $autoLoadConfigFromCacheIfAvailable = true,
        ?string $environmentPath = null,
    ): bool {
        $normalizedAppPath = \rtrim($appPath, '/\\');
        $environmentPathAbsolute = parent::setEnvironmentPath($environmentPath, $normalizedAppPath);
        $envFilePath = \str_ends_with($environmentPathAbsolute, '.env')
            ? $environmentPathAbsolute
            : $environmentPathAbsolute . '.env';

        if (
            $autoLoadConfigFromCacheIfAvailable
            && self::checkConfigCacheIsAvailable($normalizedAppPath)
            && !self::isConfigCacheOutdated($normalizedAppPath)
        ) {
            // The cache holds only `config/`. Code that calls `env()` during a request needs the variables too.
            if (parent::checkEnvironmentFileExists($envFilePath)) {
                parent::load($environmentPathAbsolute);
            }

            foreach (self::getConfigFileNames() as $fileName) {
                $cacheFile = $normalizedAppPath . self::PATH_CACHED_CONFIG . $fileName . '.php';
                if (!\is_file($cacheFile)) {
                    throw new FileNotFoundGenerativeException('Invalid config data in cache for file: %s', $fileName);
                }

                $configData = require $cacheFile;
                if (\is_array($configData)) {
                    static::$from[$fileName] = Settings::of($configData)->all();
                    continue;
                }

                throw new FileNotFoundGenerativeException('Invalid config data in cache for file: %s', $fileName);
            }

            return true;
        }

        if (!parent::checkEnvironmentFileExists($envFilePath)) {
            throw new FileNotFoundGenerativeException('Environment file not found at path: %s', $envFilePath);
        }

        parent::load($environmentPathAbsolute);

        self::$ownFileName = [];
        foreach (static::$configFileName as $fileName) {
            $configFile = $normalizedAppPath . \DIRECTORY_SEPARATOR . 'config' . \DIRECTORY_SEPARATOR . $fileName . '.php';
            if (!\is_file($configFile)) {
                if (\in_array($fileName, static::$optionalConfigFileName, true)) {
                    static::$from[$fileName] = [];
                    continue;
                }
                throw new FileNotFoundGenerativeException('Config file not found: %s', $configFile);
            }

            $configData = self::read($configFile, $fileName);

            // The first file read; it may switch the database off without any variable in the environment.
            if ($fileName === 'app' && !Atom::resolveFlag($configData['noDB'] ?? false) && !Atom::resolveMicroserviceMode($configData)) {
                parent::ensureRequiredEnvironmentVariables();
            }

            static::$from[$fileName] = $configData;
        }

        self::$ownFileName = self::ownFiles($normalizedAppPath, static::$from['app'] ?? []);
        foreach (self::$ownFileName as $fileName) {
            static::$from[$fileName] = self::read("{$normalizedAppPath}/config/{$fileName}.php", $fileName);
        }

        $isDebug = (bool) (static::$from['app']['debug'] ?? true);
        if (!$isDebug && $autoLoadConfigFromCacheIfAvailable && self::isExportable(static::$from)) {
            self::writeConfigCache($normalizedAppPath);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private static function read(string $file, string $name): array
    {
        $data = require $file;

        return \is_array($data) ? Settings::of($data)->all() : throw new FileNotFoundGenerativeException('Invalid config data for file: %s', $name);
    }

    /**
     * Content of a configuration file. With `$useDefaultChoice` the entry `driver` holds the settings chosen by `default`.
     *
     * @return array<string, mixed>
     */
    public static function get(string $key, bool $useDefaultChoice = true): array
    {
        $var = static::$from[$key] ?? null;
        if ($var === null) {
            throw new RuntimeException("Config key '{$key}' not found or not set config data.");
        }

        if (!$useDefaultChoice) {
            return $var;
        }

        if (isset($var['default'], $var['choices']) && \is_array($var['choices'])) {
            $defaultChoice = $var['default'];
            $choices = $var['choices'];
            $driver = \is_array($var['driver'] ?? null) ? $var['driver'] : [];

            if (\is_array($defaultChoice)) {
                foreach ($defaultChoice as $keys => $value) {
                    if (!\is_scalar($value) || !isset($choices[(string) $value])) {
                        throw new RuntimeException("Default choice '" . self::describe($value) . "' not found in choices for config key '{$key}'.");
                    }
                    $driver[$keys] = $choices[(string) $value];
                    $var['driver'] = $driver;
                }
            } else {
                $choiceKey = self::describe($defaultChoice);
                if (!isset($choices[$choiceKey])) {
                    throw new RuntimeException("Default choice '{$choiceKey}' not found in choices for config key '{$key}'.");
                }
                $var['driver'] = $choices[$choiceKey];
            }
        } elseif (isset($var['default']) && \is_array($var['default'])) {
            $driver = \is_array($var['driver'] ?? null) ? $var['driver'] : [];
            foreach ($var['default'] as $keys => $value) {
                $choices = $var[$keys] ?? null;
                if (\is_scalar($value) && \is_array($choices) && isset($choices[(string) $value])) {
                    $driver[$keys] = $choices[(string) $value];
                    $var['driver'] = $driver;
                } else {
                    throw new RuntimeException("Default choice '{$keys}' not found in configuration file for config value '" . self::describe($value) . "' or key '{$key}'.");
                }
            }
        }

        return $var;
    }

    private static function describe(mixed $choice): string
    {
        return \is_scalar($choice) || $choice instanceof Stringable ? (string) $choice : \get_debug_type($choice);
    }

    /**
     * Resolves a dot-notation configuration path (e.g. `'atom.core.version'`,
     * `'connectionInformation.extension'`, `'database.choices.mysql.host'`).
     */
    public static function dot(string $path, mixed $default = null, bool $useDefaultChoice = true): mixed
    {
        return DotConfig::get($path, $default, $useDefaultChoice);
    }

    /**
     * Checks whether a dot-notation configuration path exists.
     */
    public static function hasDot(string $path, bool $useDefaultChoice = true): bool
    {
        return DotConfig::has($path, $useDefaultChoice);
    }

    /**
     * Checks whether a top-level configuration file namespace is registered.
     */
    public static function hasNamespace(string $namespace): bool
    {
        return \in_array($namespace, static::$configFileName, true) || isset(static::$from[$namespace]);
    }

    /**
     * Checks whether a configuration namespace is currently loaded in memory.
     */
    public static function isLoaded(string $namespace): bool
    {
        return isset(static::$from[$namespace]);
    }

    /**
     * Atomically applies an in-memory configuration override (used by `ClusterSupervisor` for encrypted updates).
     *
     * @param array<string, mixed> $values
     */
    public static function applyRuntimeUpdate(string $namespace, array $values, ?string $persistCacheAppPath = null): void
    {
        $existing = static::$from[$namespace] ?? [];
        /** @var array<string, mixed> $merged */
        $merged = \array_replace_recursive($existing, $values);
        static::$from[$namespace] = $merged;

        if ($persistCacheAppPath !== null && self::isExportable(static::$from)) {
            self::writeConfigCache($persistCacheAppPath);
        }
    }

    /**
     * Writes resolved configuration arrays to `runtime/cache/config/` atomically.
     */
    public static function writeConfigCache(string $appPath): void
    {
        $cacheDir = \rtrim($appPath, '/\\') . self::PATH_CACHED_CONFIG;
        if (!\is_dir($cacheDir) && !\mkdir($cacheDir, 0750, true) && !\is_dir($cacheDir)) {
            return;
        }

        foreach (self::getConfigFileNames() as $fileName) {
            if (!isset(static::$from[$fileName])) {
                continue;
            }

            $exported = \var_export(static::$from[$fileName], true);
            $content = "<?php\n\ndeclare(strict_types=1);\n\nreturn {$exported};\n";
            $target = $cacheDir . $fileName . '.php';
            $tmp = $target . '.tmp.' . \bin2hex(\random_bytes(4));

            if (\file_put_contents($tmp, $content, \LOCK_EX) !== false) {
                \rename($tmp, $target);
            }
        }
    }

    private static function isExportable(mixed $value): bool
    {
        if (\is_scalar($value) || $value === null) {
            return true;
        }
        if (\is_array($value)) {
            return \array_all($value, self::isExportable(...));
        }

        return false;
    }

    private static function checkConfigCacheIsAvailable(string $appPath): bool
    {
        $cacheFile = \rtrim($appPath, '/\\') . self::PATH_CACHED_CONFIG . 'database.php';
        return self::checkEnvironmentFileExists($cacheFile);
    }

    /**
     * Names of the files read from `config/` with the information whether the application cannot start without one.
     *
     * @return array<string, bool>
     */
    public static function files(): array
    {
        $files = [];
        foreach (self::getConfigFileNames() as $name) {
            $files[$name] = !\in_array($name, static::$optionalConfigFileName, true);
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function getConfigFileNames(): array
    {
        return [...static::$configFileName, ...self::$ownFileName];
    }
}
