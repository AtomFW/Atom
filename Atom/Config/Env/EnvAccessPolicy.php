<?php

declare(strict_types=1);

namespace Atom\Config\Env;

/**
 * Decides, from the variable name, what agents and the `env:*` commands may do with it.
 *
 * Secrets, user names and the database identity are refused completely. Addresses, security switches and
 * settings that could damage data are read-only. Everything else read by the installed PHP code may be changed.
 */
final readonly class EnvAccessPolicy
{
    /** @var list<string> Whole words that mark a secret. */
    private const array SECRET_WORDS = [
        'PASS', 'PWD', 'KEY', 'KEYS', 'SALT', 'PEPPER', 'PRIVATE', 'DSN', 'JWT', 'HMAC', 'OTP', 'TOTP', 'PIN',
        'CERT', 'CERTIFICATE', 'PEM', 'PFX', 'SIGNATURE', 'WEBHOOK', 'BEARER', 'NONCE', 'SEED', 'LICENSE', 'LICENCE',
        'KLUCZ', 'TAJNE', 'TAJNY',
    ];

    /** @var list<string> Fragments that mark a secret even when glued to other words (`DBPASSWORD`). */
    private const array SECRET_FRAGMENTS = [
        'PASSWORD', 'PASSWD', 'PASSPHRASE', 'SECRET', 'TOKEN', 'CREDENTIAL', 'APIKEY', 'ACCESSKEY', 'PRIVATEKEY',
        'HASLO', 'SEKRET',
    ];

    /** @var list<string> Last words of names that mention a secret but only describe how it is used. */
    private const array SECRET_METADATA = ['HEADER', 'BROKER', 'TABLE', 'TTL', 'TIMEOUT', 'THROTTLE', 'SKEW', 'ON', 'ID', 'TOKENS'];

    /** @var list<string> */
    private const array DATABASE_WORDS = [
        'DB', 'DATABASE', 'MYSQL', 'MARIADB', 'PGSQL', 'POSTGRES', 'SQLITE', 'SQLSRV', 'MONGO', 'MONGODB',
    ];

    /** @var list<string> */
    private const array DATABASE_IDENTITY = [
        'DATABASE', 'NAME', 'DRIVER', 'CONNECTION', 'TYPE', 'ENGINE', 'DIALECT', 'VERSION', 'SCHEMA', 'URL', 'URI', 'PATH', 'SOCKET',
    ];

    /** @var list<string> Areas that are never changed by agents. */
    private const array PROTECTED_PREFIXES = [
        'MCP_', 'SECURITY_', 'SESSION_', 'AUTH_', 'OAUTH_', 'EXCHANGE_', 'CLUSTER_', 'UPDATER_', 'LOG_STREAM_',
        'TRAFFIC_INSPECTOR_', 'TIMONIX_CLOUD_', 'UID_',
    ];

    /** @var list<string> */
    private const array PROTECTED_WORDS = [
        // Network addresses and storage locations
        'HOST', 'HOSTS', 'HOSTNAME', 'PORT', 'URL', 'URI', 'DOMAIN', 'DOMAINS', 'ENDPOINT', 'ADDRESS', 'IP', 'IPS',
        'PROXY', 'PROXIES', 'SERVER', 'SERVERS', 'SOCKET', 'BUCKET', 'REGION', 'DB', 'DATABASE', 'CLUSTER', 'REPLICATION',
        // Security switches
        'SECURITY', 'SECURE', 'AUTH', 'OAUTH', 'CSRF', 'CORS', 'CSP', 'HSTS', 'SSL', 'TLS', 'HTTPS', 'DKIM', 'HASH',
        'ENCRYPT', 'ENCRYPTED', 'ENCRYPTION', 'CRYPTO', 'VERIFY', 'VALIDATE', 'STRICT', 'ENFORCE', 'REQUIRE', 'REQUIRED',
        'TRUST', 'TRUSTED', 'ALLOW', 'ALLOWED', 'BLOCK', 'BLOCKED', 'BLOCKER', 'DENY', 'DENIED', 'EXEMPT', 'BYPASS',
        'GUARD', 'FIREWALL', 'LIMIT', 'LIMITER', 'LOCKOUT', 'THROTTLE', 'BAN', 'BANS', 'CAPTCHA', 'PERMISSION',
        'PERMISSIONS', 'ROLE', 'ROLES', 'ADMIN', 'SAFETY', 'SANITIZE', 'ESCAPE', 'ANONYMIZE', 'CAPTURE', 'TEMPLATE',
        'ENV', 'DEBUG', 'DEBUGGER', 'DASHBOARD', 'INSPECTOR', 'EXCHANGE', 'MCP',
        // Operating mode, schema changes and copies of data
        'MICROSERVICE', 'STATELESS', 'ENGINE', 'MIGRATE', 'MIGRATION', 'MIGRATIONS', 'BACKUP',
    ];

    /** @var list<string> Words protected only in text settings, where they carry a path, class or identifier. */
    private const array PROTECTED_TEXT_WORDS = [
        'PATH', 'PATHS', 'ROOT', 'DIR', 'DIRECTORY', 'FILE', 'FILES', 'FOLDER', 'CLASS', 'MODEL', 'TABLE', 'PREFIX',
        'NAMESPACE', 'HEADER', 'HANDLER', 'COMMAND', 'SCRIPT', 'BIN', 'BINARY', 'VIEW',
    ];

    /** @var list<string> Single settings whose name does not reveal that they protect the application or its data. */
    private const array PROTECTED_KEYS = [
        'APP_MAX_BODY_BYTES', 'APP_CONNECTION_SAVING', 'APP_ACTION_EVENT_SAVING', 'FILESYSTEM_DRIVER', 'LOG_DRIVER',
        'LOG_MAX_FILES', 'LOG_MAX_FILE_SIZE_BYTES', 'LOG_AGENT_RELATIVE_PATHS', 'MAIL_DRIVER', 'MAIL_SCHEME',
        'MODULE_LOG_STREAM', 'SWOOLE_ON', 'OPENSWOOLE_ON',
    ];

    /** @var list<string> Database tuning that is safe to change although it belongs to the database. */
    private const array ORDINARY_PREFIXES = ['DB_POOL_', 'DB_TIMEOUT', 'DB_PERSISTENT'];

    /**
     * @param EnvDefinition|null $definition Usage in the PHP code or null when no file reads the variable
     */
    public function classify(string $key, ?EnvDefinition $definition): EnvRule
    {
        $words = self::words($key);
        $isSwitch = $definition?->type === EnvType::Boolean;

        $refusal = match (true) {
            $this->isSecretName($key) => 'the name looks like a password, token or key',
            !$isSwitch && self::namesUser($words) => 'it holds a user name',
            self::identifiesDatabase($words) => 'it tells which database is used',
            self::holdsPersonalData($words) => 'it holds personal data',
            $definition === null => 'no PHP file of this Atom version reads it',
            default => null,
        };
        if ($refusal !== null) {
            return new EnvRule(EnvAccess::Denied, $refusal);
        }

        if (self::startsWithAny($key, self::ORDINARY_PREFIXES)) {
            return new EnvRule(EnvAccess::Writable);
        }

        $isProtected = self::startsWithAny($key, self::PROTECTED_PREFIXES)
            || \in_array($key, self::PROTECTED_KEYS, true)
            || \array_intersect($words, self::PROTECTED_WORDS) !== []
            || ($definition->type === EnvType::Text && \array_intersect($words, self::PROTECTED_TEXT_WORDS) !== []);

        return $isProtected
            ? new EnvRule(EnvAccess::ReadOnly, 'it is an address, a path, a security switch or a setting that protects data')
            : new EnvRule(EnvAccess::Writable);
    }

    /**
     * Tells whether the name itself announces a password, token, key or similar secret.
     */
    public function isSecretName(string $key): bool
    {
        $words = self::words($key);
        $joined = \implode('', $words);

        return \array_intersect($words, self::SECRET_WORDS) !== []
            || \array_any(self::SECRET_FRAGMENTS, static fn(string $fragment): bool => \str_contains($joined, $fragment));
    }

    /**
     * Tells whether the variable holds the secret itself, not a setting about it (`AUTH_TOKEN_HEADER`).
     */
    public function holdsSecretValue(string $key): bool
    {
        $words = self::words($key);

        return $this->isSecretName($key) && !\in_array(\array_last($words), self::SECRET_METADATA, true);
    }

    /**
     * @return list<string> Upper-case words of a `SNAKE_CASE` or `camelCase` name
     */
    private static function words(string $key): array
    {
        $parts = \preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $key, -1, \PREG_SPLIT_NO_EMPTY);

        return \array_map(\strtoupper(...), $parts !== false ? $parts : [$key]);
    }

    /**
     * @param list<string> $words
     */
    private static function namesUser(array $words): bool
    {
        return \array_last($words) === 'USER' || \array_intersect($words, ['USERNAME', 'LOGIN', 'UZYTKOWNIK']) !== [];
    }

    /**
     * @param list<string> $words
     */
    private static function identifiesDatabase(array $words): bool
    {
        return \array_intersect($words, self::DATABASE_WORDS) !== []
            && !\in_array('REDIS', $words, true)
            && \in_array(\array_last($words), self::DATABASE_IDENTITY, true);
    }

    /**
     * @param list<string> $words
     */
    private static function holdsPersonalData(array $words): bool
    {
        return \array_intersect($words, ['EMAIL', 'EMAILS', 'PHONE']) !== []
            || (\in_array('MAIL', $words, true) && \array_last($words) === 'ADDRESS');
    }

    /**
     * @param list<string> $prefixes
     */
    private static function startsWithAny(string $key, array $prefixes): bool
    {
        return \array_any($prefixes, static fn(string $prefix): bool => \str_starts_with($key, $prefix));
    }
}
