<?php

declare(strict_types=1);

namespace Atom\Modules\Audit\Check;

use Atom\Config\Config;
use Atom\Modules\Audit\AuditCheckInterface;
use Atom\Modules\Audit\AuditContext;
use Atom\Modules\Audit\Finding;
use Override;
use ParseError;
use Throwable;

/**
 * Files in `config/`: missing or broken ones, a choice that does not exist, and a cached copy that no longer agrees with them.
 */
final readonly class ConfigCheck implements AuditCheckInterface
{
    #[Override]
    public function area(): string
    {
        return 'config';
    }

    #[Override]
    public function check(AuditContext $context): iterable
    {
        foreach (self::files($context) as $name => $isRequired) {
            $place = "config/{$name}.php";
            $values = $context->configFile($name);
            if ($values === null) {
                yield $isRequired
                    ? Finding::error('The file is missing, so the application does not start.', 'Copy it from this version of Atom.', $place)
                    : Finding::info('The file is missing, so the settings built into Atom are used.', 'Copy it from this version of Atom to change them.', $place);
            } elseif ($values instanceof Throwable) {
                yield Finding::error(self::describe($values), 'Correct this line.', "{$place}:{$values->getLine()}");
            } elseif (\is_string($values)) {
                yield Finding::error("The file must return an array, but returns {$values}.", 'End it with return [...];', $place);
            } else {
                foreach (self::wrongChoices($values) as $choice) {
                    yield Finding::error("The default \"{$choice}\" is not in the list of choices.", 'Use a name from this list, or add it there.', $place);
                }
            }
        }
        yield from $this->cache($context);
    }

    /**
     * Files of Atom, and those of the application when it reads them all.
     *
     * @return array<string, bool> Whether the application needs the file, by its name
     */
    private static function files(AuditContext $context): array
    {
        return [...Config::files(), ...\array_fill_keys(Config::ownFiles($context->root, $context->config('app')->all()), true)];
    }

    /**
     * The text of another error may contain a value from `.env`.
     */
    private static function describe(Throwable $e): string
    {
        return $e instanceof ParseError ? "PHP cannot read the file: {$e->getMessage()}." : 'Reading the file ends with ' . $e::class . '.';
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private static function wrongChoices(array $config): array
    {
        if (!isset($config['default'])) {
            return [];
        }
        $wrong = [];
        foreach ((array) $config['default'] as $part => $choice) {
            // `'default' => ['provider' => 'user']` without `choices` points at the section `provider`.
            $choices = $config['choices'] ?? (\is_array($config['default']) ? $config[$part] ?? [] : null);
            if ($choices === null) {
                continue;
            }
            if (!\is_scalar($choice) || !\is_array($choices) || !isset($choices[(string) $choice])) {
                $wrong[] = \is_scalar($choice) ? (string) $choice : \get_debug_type($choice);
            }
        }

        return $wrong;
    }

    /**
     * @return iterable<Finding>
     */
    private function cache(AuditContext $context): iterable
    {
        $directory = 'runtime/cache/config';
        $cached = [];
        foreach (\array_keys(self::files($context)) as $name) {
            $file = $context->path("{$directory}/{$name}.php");
            if (!\is_file($file)) {
                // Atom does not use an incomplete copy.
                return;
            }
            try {
                $cached[$name] = (static fn(): mixed => require $file)();
            } catch (Throwable) {
                yield Finding::error('The cached configuration is broken.', 'Run: php atom.php config:clear', "{$directory}/{$name}.php");

                return;
            }
        }

        $changed = [];
        foreach ($cached as $name => $values) {
            $current = $context->configFile($name);
            if (!$current instanceof Throwable && !\is_string($current) && self::flat($current ?? []) !== self::flat($values)) {
                $changed[] = $name;
            }
        }
        if ($changed !== []) {
            yield Finding::error(
                'The application still uses older settings than those in .env and config/. Files with differences: ' . \implode(', ', $changed) . '.',
                'Run: php atom.php config:clear',
                $directory,
            );
        }
    }

    private static function flat(mixed $values): string
    {
        return \var_export($values, true);
    }
}
