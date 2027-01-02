<?php

declare(strict_types=1);

namespace Atom\Modules\McpServer;

use Atom\Config\Env\EnvAccessPolicy;
use Atom\Config\Env\EnvFile;
use Atom\Config\Env\EnvSecretDetector;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/**
 * Keeps `.env` secrets out of every MCP tool, so the protection of `atom.env.*` cannot be bypassed by another one.
 *
 * Known direct ways are blocked before the call. Every result and error message is additionally searched for
 * the secrets stored in `.env` and in process variables.
 */
final readonly class McpSecretGuard
{
    public const string REDACTED = '[REDACTED]';

    /**
     * Commands that work on `.env`, run any PHP method, print the configuration, restore an old `.env`, take back an update without
     * the token, print keys or change permissions.
     */
    private const string BLOCKED_COMMANDS = '~^(?:env:.*|salt:.*|call|config:show|backup:restore|update:undo|.+:(?:key|token)-?gen.*|permission:(?!(?:roles|user|explain|history|verify|requests|keys)$).*|allowed:(?!(?:lists|show|history)$).*)$~';

    /** `view:make --title=$_ENV['DB_PASSWORD']` would show the password on the page. */
    private const string SERVER_VARIABLES = '/\$(?:_|GLOBALS\b|this\b)/';

    /** Option of `update:downgrade` that puts back every file of a backup, `.env` included. */
    private const string RESTORE_OPTION = '--restore-files';

    /** @var list<string> */
    private const array BLOCKED_NAMESPACES = [
        'Atom\\Config\\', 'Atom\\FileSystem\\', 'Atom\\Terminal\\', 'Atom\\Modules\\Updater\\', 'Atom\\Modules\\McpServer\\',
    ];

    /** @var list<string> Classes that resolve `{{config:...}}` placeholders or return salts. */
    private const array BLOCKED_CLASSES = [
        'Atom\\Quick\\Quick', 'Atom\\Quick\\QuickAtomData', 'Atom\\View', 'Atom\\Security\\LocalSalt', 'Atom\\Security\\SaltTerminalCommand',
    ];

    /** `.env`, the compiled configuration, keys and salts in `runtime/state`, and backup archives all contain secrets. */
    private const string PROTECTED_FILES = '~\.env\b|cache[/\\\\]+config\b|state[/\\\\]+(?:salts|key-rotation)\b|[/\\\\]backups?(?:[/\\\\]|$)~i';

    /** @var list<string> Configuration keys that name a user or a database, hidden in every section. */
    private const array IDENTITY_KEYS = ['user', 'username', 'login', 'dbname', 'dsn'];

    /** @var list<string> Keys that tell which database is used, hidden only where a database is configured. */
    private const array DATABASE_KEYS = ['default', 'driver', 'version', 'path', 'unix_socket'];

    /** @var array<string, string> Parts of database errors that name the user or the database, with their replacements */
    private const array DATABASE_ERRORS = [
        '~\b(user|login|role|database|schema)(?:\s+name)?\s+([\'"`])[^\'"`]+\2(?:@([\'"`])[^\'"`]*\3)?~i' => '$1 ' . self::REDACTED,
        '~\b(table|view)\s+([\'"`])[^\'"`.\s]+(?=\.)~i' => '$1 $2' . self::REDACTED,
    ];

    public function __construct(
        private string $projectRoot,
        private EnvAccessPolicy $policy = new EnvAccessPolicy(),
        private EnvSecretDetector $detector = new EnvSecretDetector(),
    ) {
    }

    /**
     * @param list<string> $args
     */
    public function assertCommandAllowed(string $command, array $args): void
    {
        // Terminal::run() skips leading options such as --quiet, so an option must not hide the real command in "args".
        if (\preg_match('/^(?:[a-z][a-z0-9:_-]*|-v|-h|--version|--help)$/iD', $command) !== 1) {
            throw new InvalidArgumentException("Give the command name in 'command' and its arguments in 'args'.");
        }

        $name = \strtolower($command);
        $restoresFiles = \array_any(
            $args,
            static fn(string $arg): bool => \str_starts_with(\strtolower(\trim($arg)), self::RESTORE_OPTION),
        );
        if ($restoresFiles || \preg_match(self::BLOCKED_COMMANDS, $name) === 1) {
            $what = $restoresFiles ? 'option ' . self::RESTORE_OPTION : "command '{$name}'";

            throw new PermissionDeniedMcpException("Terminal {$what} can reveal or replace secrets, so MCP agents cannot use it.");
        }

        if (\str_starts_with($name, 'view:') && \array_any($args, static fn(string $arg): bool => \preg_match(self::SERVER_VARIABLES, $arg) === 1)) {
            throw new PermissionDeniedMcpException('MCP agents cannot put variables of the server in a view.');
        }

        $this->assertNoProtectedFiles($args);
        if (\str_starts_with($name, 'view:')) {
            $this->assertNoConfigPlaceholders($args);
        }
    }

    /**
     * @param array<array-key, mixed> $args
     */
    public function assertInvocationAllowed(string $class, array $args): void
    {
        $names = \class_exists($class)
            ? [new ReflectionClass($class)->getName(), ...\array_values(\class_parents($class) ?: [])]
            : [$class];

        foreach ($names as $name) {
            $isBlocked = \array_any(self::BLOCKED_NAMESPACES, static fn(string $namespace): bool => \stripos($name, $namespace) === 0)
                || \array_any(self::BLOCKED_CLASSES, static fn(string $blocked): bool => \strcasecmp($name, $blocked) === 0);
            if ($isBlocked) {
                throw new PermissionDeniedMcpException("Class '{$name}' is not permitted for MCP agent invocation.");
            }
        }

        $this->assertNoProtectedFiles($args);
    }

    /**
     * Refuses text that a rendered page would replace with a configuration value (`{{config:database...}}`).
     */
    public function assertNoConfigPlaceholders(mixed $value): void
    {
        if (\array_any(self::texts($value), static fn(string $text): bool => \preg_match('/\{(?:\{|!!)\s*config:/i', $text) === 1)) {
            throw new PermissionDeniedMcpException('Placeholders that insert configuration values are not permitted for MCP agents.');
        }
    }

    /**
     * Hides the database identity, user names and every value that looks like a secret in a configuration section.
     */
    public function redactConfig(string $path, mixed $value): mixed
    {
        $segments = \explode('.', \strtolower(\trim($path)));
        $isDatabase = \array_any($segments, static fn(string $segment): bool => \str_contains($segment, 'database'));

        return $this->redactLevel((string) \array_last($segments), $value, $isDatabase);
    }

    /**
     * Removes known secrets from a tool result. Objects are left alone unless they contain one.
     *
     * @param mixed $request What the agent sent. A secret found there stays as it is, because replacing it would confirm a guess.
     */
    public function clean(mixed $value, #[SensitiveParameter] mixed $request = null): mixed
    {
        $sent = \implode("\n", self::texts($request));
        $secrets = \array_filter($this->secrets(), static fn(string $secret): bool => !\str_contains($sent, $secret));

        return $secrets === [] ? $value : self::replace($value, self::writtenForms($secrets));
    }

    /**
     * Cleans an error or terminal output, where database drivers also mention the user and the database.
     */
    public function cleanMessage(string $message, #[SensitiveParameter] mixed $request = null): string
    {
        $text = $this->clean($message, $request);

        return \is_string($text)
            ? \preg_replace(\array_keys(self::DATABASE_ERRORS), \array_values(self::DATABASE_ERRORS), $text) ?? self::REDACTED
            : self::REDACTED;
    }

    private function redactLevel(string $key, mixed $value, bool $isDatabase): mixed
    {
        if (\is_array($value)) {
            $isDatabase = $isDatabase || isset($value['dbname']) || \str_contains(\strtolower($key), 'database');
            $redacted = [];
            foreach ($value as $name => $item) {
                $redacted[$name] = $this->redactLevel((string) $name, $item, $isDatabase);
            }

            return $redacted;
        }

        $name = \strtolower($key);
        $isHidden = $value !== null && $value !== '' && (
            \in_array($name, self::IDENTITY_KEYS, true)
            || ($isDatabase && \in_array($name, self::DATABASE_KEYS, true))
            || (\is_string($value) && $this->detector->describe($value) !== null)
        );

        return $isHidden ? self::REDACTED : $value;
    }

    private function assertNoProtectedFiles(mixed $args): void
    {
        if (\array_any(self::texts($args), static fn(string $text): bool => \preg_match(self::PROTECTED_FILES, $text) === 1)) {
            throw new PermissionDeniedMcpException('MCP agents cannot use files with secrets (.env, cached configuration, backups).');
        }
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $value): array
    {
        $texts = [];
        $items = [$value];
        \array_walk_recursive($items, static function (mixed $item, int|string $key) use (&$texts): void {
            $texts[] = (string) $key;
            if (\is_string($item)) {
                $texts[] = $item;
            }
        });

        return $texts;
    }

    /**
     * @return list<string> Values of secret variables that are safe to search for
     */
    private function secrets(): array
    {
        $variables = [];
        // $_ENV holds what this process loaded at start, which may differ from the current file.
        foreach ([\getenv(), $_ENV] as $source) {
            foreach ($source as $key => $value) {
                if (\is_scalar($value)) {
                    $variables[] = [(string) $key, (string) $value];
                }
            }
        }
        try {
            foreach (EnvFile::load($this->projectRoot . \DIRECTORY_SEPARATOR . '.env')->entries() as $entry) {
                $variables[] = [$entry->key, $entry->value];
            }
        } catch (RuntimeException) {
            // Without the file there are only process variables to protect.
        }

        $secrets = [];
        foreach ($variables as [$key, $value]) {
            if ($this->detector->isDistinctive($value) && $this->policy->holdsSecretValue($key)) {
                $secrets[] = $value;
            }
        }

        return \array_values(\array_unique($secrets));
    }

    /**
     * @param array<string> $secrets
     * @return list<string> Every secret also as it looks inside JSON, SQL, an address or HTML; the longest first
     */
    private static function writtenForms(#[SensitiveParameter] array $secrets): array
    {
        $forms = [];
        foreach ($secrets as $secret) {
            $json = \substr((string) \json_encode($secret, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE), 1, -1);
            \array_push($forms, $secret, $json, \addslashes($secret), \rawurlencode($secret), \htmlspecialchars($secret, \ENT_QUOTES));
        }
        \usort($forms, static fn(string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return \array_values(\array_unique($forms));
    }

    /**
     * @param list<string> $secrets
     */
    private static function replace(mixed $value, #[SensitiveParameter] array $secrets): mixed
    {
        if (\is_string($value)) {
            return \str_replace($secrets, self::REDACTED, $value);
        }
        if (\is_array($value)) {
            return \array_map(static fn(mixed $item): mixed => self::replace($item, $secrets), $value);
        }
        if (!\is_object($value)) {
            return $value;
        }

        $original = \json_decode((string) \json_encode($value, \JSON_PARTIAL_OUTPUT_ON_ERROR));
        $cleaned = $original instanceof stdClass
            ? (object) self::replace(\get_object_vars($original), $secrets)
            : self::replace($original, $secrets);

        // Loose comparison is intended: it compares the contents of both decoded copies.
        return $cleaned == $original ? $value : $cleaned;
    }
}
