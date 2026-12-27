<?php

declare(strict_types=1);

namespace Atom\Config;

use RuntimeException;

/**
 * Environment variable accessor, type normalizer, and required-key validator.
 */
class EnvironmentVariables extends LoadEnvironmentVariables
{
    /**
     * Flags that make the database settings optional when one of them is true.
     *
     * @var list<string>
     */
    public const array DATABASE_OPTIONAL_FLAGS = ['APP_NO_DB', 'DB_NO_DB', 'APP_MICROSERVICE'];

    /**
     * @var array<string, list<string>>
     */
    protected static array $environmentEnsuredKeys = [
        'database' => ['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'],
    ];

    /**
     * Returns the variables that must exist, grouped by the configuration section that needs them.
     *
     * @return array<string, list<string>>
     */
    public static function requiredKeys(): array
    {
        return static::$environmentEnsuredKeys;
    }

    /**
     * Tells whether the address and the login of a database server are needed: not without a database and not
     * with SQLite, which keeps the data in a file.
     *
     * @param callable(string): mixed $read returns the value of a variable or null
     */
    public static function needsDatabaseServer(callable $read): bool
    {
        return \strtolower(\trim(Settings::text($read('DB_DRIVER')))) !== 'sqlite'
            && !\array_any(
                self::DATABASE_OPTIONAL_FLAGS,
                static fn(string $flag): bool => static::normalizeEnvValue($read($flag)) === true,
            );
    }

    public static function getEnvironmentVariable(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? null;
        if ($value === null) {
            return $default;
        }

        return static::normalizeEnvValue($value);
    }

    protected static function normalizeEnvValue(mixed $value): mixed
    {
        if (!\is_string($value)) {
            return $value;
        }

        return match (\strtolower(\trim($value))) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'empty', '(empty)' => '',
            'null', '(null)' => null,
            default => $value,
        };
    }

    /**
     * @throws RuntimeException If any required environment variable is missing.
     */
    protected static function ensureRequiredEnvironmentVariables(): void
    {
        $needsDatabaseServer = self::needsDatabaseServer(self::getEnvironmentVariable(...));

        foreach (static::$environmentEnsuredKeys as $envKey => $envKeys) {
            if ($envKey === 'database' && !$needsDatabaseServer) {
                continue;
            }

            foreach ($envKeys as $envKeyVariable) {
                if (!isset($_ENV[$envKeyVariable])) {
                    throw new RuntimeException(
                        "Required environment variable '{$envKeyVariable}' is not set for config '{$envKey}'."
                    );
                }
            }
        }
    }
}
