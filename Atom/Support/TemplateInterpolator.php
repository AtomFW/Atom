<?php

declare(strict_types=1);

namespace Atom\Support;

use Atom\Config\DotConfig;
use Atom\Config\Env\EnvAccessPolicy;
use Atom\Config\Env\EnvSecretDetector;
use BackedEnum;
use SensitiveParameter;
use Stringable;
use Time\Duration;
use UnitEnum;

/**
 * Stateless HTML template placeholder interpolator replacing `{{jakaśAplikacjia.core.version}}`
 * (UTF-8 escaped by default) and `{!! jakaśAplikacjia.core.html !!}` (explicit raw output)
 * from view parameters, `DataRegistry`, and `DotConfig`.
 *
 * `{{config:dot.key}}` never shows secrets, user names or database settings, no matter who wrote the placeholder.
 */
final readonly class TemplateInterpolator
{
    /** Matches one placeholder of either kind; the first group holds its key. */
    public const string PLACEHOLDER = '/(?|\{\{' . self::KEY . '\}\}|\{!!' . self::KEY . '!!\})/u';

    private const string KEY = '\s*(config:[\p{L}\p{N}_.\-]+|[\p{L}\p{N}_\-]+(?:\.[\p{L}\p{N}_\-]+)*)\s*';

    /** @var list<string> Last parts of configuration keys that name a user or a database. */
    private const array IDENTITY_KEYS = ['user', 'username', 'login', 'dbname'];

    /**
     * Replaces matching `{{dot.key}}` and `{!! dot.key !!}` placeholders inside an HTML string.
     * Unresolved placeholders (such as `{{content}}` before layout assembly or client-side JS tokens)
     * remain untouched. Inserted values are never searched for further placeholders.
     *
     * @param array<string, mixed> $viewParams
     * @param string $marker When given, only placeholders directly preceded by it are replaced, and it is removed from the result
     */
    public static function interpolate(
        string $html,
        array $viewParams = [],
        ?DataRegistry $primaryRegistry = null,
        ?DataRegistry $fallbackRegistry = null,
        bool $escapeByDefault = true,
        #[SensitiveParameter] string $marker = '',
    ): string {
        if ($html === '' || (!\str_contains($html, '{{') && !\str_contains($html, '{!!'))) {
            return $html;
        }

        $sentinel = new \stdClass();
        $pattern = \substr_replace(self::PLACEHOLDER, \preg_quote($marker, '/'), 1, 0);

        $filled = \preg_replace_callback(
            $pattern,
            static function (array $matches) use (
                $viewParams,
                $primaryRegistry,
                $fallbackRegistry,
                $escapeByDefault,
                $sentinel,
                $marker,
            ): string {
                [$placeholder, $token] = $matches;
                $isRaw = \str_starts_with($placeholder, $marker . '{!!');
                if ($token === 'content' && !$isRaw && !\array_key_exists('content', $viewParams)) {
                    return $placeholder;
                }

                $resolved = self::resolveValue($token, $viewParams, $primaryRegistry, $fallbackRegistry, $sentinel);
                if ($resolved === $sentinel) {
                    return $placeholder;
                }

                $str = self::stringify($resolved);
                return $escapeByDefault && !$isRaw
                    ? \htmlspecialchars($str, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8')
                    : $str;
            },
            $html,
        ) ?? $html;

        return $marker === '' ? $filled : \str_replace($marker, '', $filled);
    }

    /**
     * @param array<string, mixed> $viewParams
     */
    private static function resolveValue(
        string $token,
        array $viewParams,
        ?DataRegistry $primaryRegistry,
        ?DataRegistry $fallbackRegistry,
        object $sentinel,
    ): mixed {
        if (\str_starts_with($token, 'config:')) {
            $cfgPath = \substr($token, 7);
            $value = DotConfig::get($cfgPath, $sentinel);
            return self::isPublicConfig($cfgPath, $value) ? $value : $sentinel;
        }

        if ($viewParams !== []) {
            $fromParams = DotConfig::getFromArray($viewParams, $token, $sentinel);
            if ($fromParams !== $sentinel) {
                return $fromParams;
            }
        }

        if ($primaryRegistry !== null && $primaryRegistry->has($token)) {
            return $primaryRegistry->get($token);
        }

        if ($fallbackRegistry !== null && $fallbackRegistry !== $primaryRegistry && $fallbackRegistry->has($token)) {
            return $fallbackRegistry->get($token);
        }

        if (\str_starts_with($token, 'atom.core.') || $token === 'atom.version') {
            return DotConfig::get($token, $sentinel);
        }

        return $sentinel;
    }

    /**
     * Tells whether a configuration value may appear on a page. A section may only when all its values may.
     */
    private static function isPublicConfig(string $path, #[SensitiveParameter] mixed $value): bool
    {
        if (\is_array($value)) {
            return \array_all($value, static fn(mixed $item, int|string $key): bool => self::isPublicConfig("{$path}.{$key}", $item));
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

    private static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (\is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if ($value instanceof Duration) {
            return $value->seconds . 's';
        }
        if (\is_array($value)) {
            $encoded = \json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            return $encoded !== false ? $encoded : '';
        }

        return '';
    }
}
