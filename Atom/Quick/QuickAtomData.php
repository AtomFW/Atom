<?php

declare(strict_types=1);

namespace Atom\Quick;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\DotConfig;
use Atom\Config\Env\EnvAccessPolicy;
use Atom\Config\Env\EnvSecretDetector;
use Atom\Config\Settings;
use SensitiveParameter;
use Stringable;

/**
 * Data of Atom itself: `{{atom.version}}` and settings `{{config:app.name}}`.
 *
 * Only names listed in `config/quick.php` may be used, `*` at the end allows a whole branch. Secrets, user names and
 * database settings are never shown, even when they are listed.
 */
final readonly class QuickAtomData
{
    /** @var list<string> */
    public const array DEFAULT_ATOM = ['name', 'version', 'core.version', 'url', 'locale', 'language', 'date', 'year'];

    /** @var list<string> */
    public const array DEFAULT_CONFIG = ['app.name', 'app.locale', 'app.uri'];

    /** @var list<string> Everything this class can give under `atom.`, apart from `core.*` (`Atom/AboutAtom.php`). */
    private const array NAMES = [
        'name', 'version', 'url', 'locale', 'language', 'date', 'datetime', 'year', 'request.path', 'request.method',
        'user.id', 'user.name',
    ];

    /** @var list<string> Last parts of configuration keys that name a user or a database. */
    private const array IDENTITY_KEYS = ['user', 'username', 'login', 'dbname'];

    /**
     * @param list<string> $allowedAtom
     * @param list<string> $allowedConfig
     */
    public function __construct(
        private array $allowedAtom = self::DEFAULT_ATOM,
        private array $allowedConfig = self::DEFAULT_CONFIG,
    ) {
    }

    /**
     * @param string $name Name without `atom.`
     */
    public function atom(string $name): QuickMatch
    {
        if (!\in_array($name, self::NAMES, true) && !\str_starts_with($name, 'core.')) {
            return QuickMatch::missing("Atom has no \"{$name}\". It has: " . \implode(', ', self::NAMES) . ', core.*.');
        }
        if (!self::isListed($name, $this->allowedAtom)) {
            return QuickMatch::forbidden("\"{$name}\" is not allowed. Add it to \"atom\" in config/quick.php (QUICK_ATOM) to use it.");
        }

        $app = isset(Atom::$app) ? Atom::$app : null;
        $missing = new \stdClass();
        $value = match ($name) {
            'name' => DotConfig::get('app.name', $missing),
            'version' => DotConfig::get('atom.core.version', $missing),
            'url' => DotConfig::get('app.uri', $missing),
            'locale' => DotConfig::get('app.locale', $missing),
            'language' => $app?->translator?->locale() ?? DotConfig::get('app.locale', $missing),
            'date' => \date(Settings::text(DotConfig::get('app.dateFormat', 'Y-m-d'))),
            'datetime' => \date(Settings::text(DotConfig::get('app.datetimeFormat', 'Y-m-d H:i'))),
            'year' => \date('Y'),
            'request.path' => isset($app->request) ? $app->request->getPath() : $missing,
            'request.method' => isset($app->request) ? $app->request->getMethod() : $missing,
            'user.id' => isset($app->user) ? $app->user->{$app->user::primaryKey()} ?? $missing : $missing,
            'user.name' => isset($app->user) ? $app->user->getDisplayName() : $missing,
            default => DotConfig::get('atom.' . $name, $missing),
        };

        if ($value !== $missing) {
            return QuickMatch::found($value);
        }

        return QuickMatch::missing(\str_starts_with($name, 'user.') ? 'nobody is signed in.' : "Atom does not know \"{$name}\" now.");
    }

    /**
     * @param string $path Setting without `config:`, for example `app.name` or in short `name`
     */
    public function config(string $path): QuickMatch
    {
        $fullPath = Config::hasNamespace(\explode('.', $path)[0]) ? $path : 'app.' . $path;
        $missing = new \stdClass();
        $value = DotConfig::get($fullPath, $missing);

        return match (true) {
            !self::isListed($fullPath, $this->allowedConfig) => QuickMatch::forbidden(
                "the setting \"{$fullPath}\" is not allowed. Add it to \"config\" in config/quick.php (QUICK_CONFIG) to use it.",
            ),
            $value === $missing => QuickMatch::missing("there is no setting \"{$fullPath}\"."),
            !self::isPublic($fullPath, $value) => QuickMatch::forbidden(
                "the setting \"{$fullPath}\" may hold a secret, a user name or a database setting, which are never shown.",
            ),
            default => QuickMatch::found($value),
        };
    }

    /**
     * @param list<string> $allowed
     */
    private static function isListed(string $name, array $allowed): bool
    {
        return \array_any($allowed, static fn(string $pattern): bool => $pattern === $name
            || $pattern === '*'
            || (\str_ends_with($pattern, '.*') && \str_starts_with($name, \substr($pattern, 0, -1))));
    }

    /**
     * Tells whether a configuration value may appear on a page. A section may only when all its values may.
     */
    private static function isPublic(string $path, #[SensitiveParameter] mixed $value): bool
    {
        if (\is_array($value)) {
            return \array_all($value, static fn(mixed $item, int|string $key): bool => self::isPublic("{$path}.{$key}", $item));
        }

        $names = \explode('.', $path);
        $policy = new EnvAccessPolicy();
        $isPrivate = \in_array(\strtolower((string) \array_last($names)), self::IDENTITY_KEYS, true)
            || \array_any($names, static fn(string $name): bool => \stripos($name, 'database') !== false || $policy->isSecretName($name));
        if ($isPrivate) {
            return false;
        }

        $text = \is_string($value) || $value instanceof Stringable ? (string) $value : '';

        // A contact address is meant to be read by visitors, unlike anything else the detector recognizes.
        return \filter_var($text, \FILTER_VALIDATE_EMAIL) !== false || new EnvSecretDetector()->describe($text) === null;
    }
}
