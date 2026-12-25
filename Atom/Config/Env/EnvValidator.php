<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use Atom\Config\EnvironmentVariables;
use DateTimeZone;
use SensitiveParameter;
use Throwable;

/**
 * Compares the `.env` file with the variables the installed Atom version really reads.
 */
final readonly class EnvValidator
{
    public function __construct(
        private EnvCatalog $catalog,
    ) {
    }

    /**
     * @return list<EnvIssue>
     */
    public function check(EnvFile $file): array
    {
        $issues = $this->unreadableLines($file);
        $checked = [];

        foreach ($file->entries() as $entry) {
            if (isset($checked[$entry->key])) {
                $issues[] = new EnvIssue(EnvIssue::WARNING, 'defined again; only the last definition is used', $entry->key, $entry->line);
                continue;
            }
            $checked[$entry->key] = true;
            $issues = [...$issues, ...$this->checkVariable($file, $entry->key)];
        }

        $issues = [...$issues, ...$this->missingVariables($file), ...$this->agentAccess($file)];
        \usort($issues, static fn(EnvIssue $a, EnvIssue $b): int => ($a->line ?? \PHP_INT_MAX) <=> ($b->line ?? \PHP_INT_MAX));

        return $issues;
    }

    /**
     * Checks the effective definition of one variable.
     *
     * @return list<EnvIssue>
     */
    public function checkVariable(EnvFile $file, string $key): array
    {
        $entry = $file->find($key);
        if ($entry === null) {
            return [];
        }

        $definition = $this->catalog->find($key);
        if ($definition === null) {
            $similar = $this->catalog->suggest($key);
            $hint = $similar !== [] ? ' Did you mean ' . \implode(' or ', $similar) . '?' : '';

            return [new EnvIssue(EnvIssue::WARNING, 'no PHP file of this Atom version reads it.' . $hint, $key, $entry->line)];
        }

        $issues = [];
        $problem = $entry->interpolated ? null : $this->valueProblem($definition, $entry->value);
        if ($problem !== null) {
            $issues[] = new EnvIssue(EnvIssue::ERROR, $problem, $key, $entry->line);
        }
        if ($this->isOverridden($entry)) {
            $issues[] = new EnvIssue(EnvIssue::WARNING, 'a process variable is used instead of this line', $key, $entry->line);
        }

        return $issues;
    }

    /**
     * Explains why the PHP code would not accept the value, or returns null when it is fine.
     */
    public function valueProblem(EnvDefinition $definition, #[SensitiveParameter] string $value): ?string
    {
        if (!$definition->type->accepts($value)) {
            return match (true) {
                $definition->type === EnvType::Boolean => 'must be true or false (words such as "off" or "no" do not switch it off)',
                \trim($value) === '' => 'is empty and would be read as 0; remove the line to use the default',
                $definition->type === EnvType::Integer => 'must be a whole number',
                default => 'must be a number',
            };
        }

        return match (true) {
            $definition->choices !== [] && !\in_array($value, $definition->choices, true)
                => 'must be one of: ' . \implode(', ', $definition->choices),
            \str_ends_with($definition->key, '_TIMEZONE') && !self::isTimezone($value)
                => 'must be a time zone such as Europe/Warsaw',
            \str_ends_with($definition->key, '_LOCALE') && \preg_match('/^[a-z]{2,3}(?:[_-][A-Za-z]{4})?(?:[_-][A-Z]{2})?$/', $value) !== 1
                => 'must be a language code such as pl or en_GB',
            default => null,
        };
    }

    /**
     * Tells whether a real process variable wins over the `.env` line (phpdotenv never replaces existing variables).
     */
    public function isOverridden(EnvEntry $entry): bool
    {
        $process = \getenv($entry->key);

        return $process !== false && $process !== $entry->value;
    }

    /**
     * @return list<EnvIssue>
     */
    private function unreadableLines(EnvFile $file): array
    {
        $issues = \array_map(
            static fn(array $error): EnvIssue => new EnvIssue(
                EnvIssue::ERROR,
                'this line cannot be read, so Atom does not load the file at all; check the quotes and spaces',
                $error['key'],
                $error['line'],
            ),
            $file->errors(),
        );

        return $issues === [] && !$file->isValid()
            ? [new EnvIssue(EnvIssue::ERROR, 'the file cannot be read; check that it is saved as UTF-8')]
            : $issues;
    }

    /**
     * @return list<EnvIssue>
     */
    private function missingVariables(EnvFile $file): array
    {
        $isSet = static fn(string $key): bool => $file->find($key) !== null || \getenv($key) !== false;
        $needsDatabaseServer = EnvironmentVariables::needsDatabaseServer(
            static fn(string $key): string => $file->find($key)->value ?? (string) \getenv($key),
        );

        $issues = [];
        foreach (EnvironmentVariables::requiredKeys() as $section => $keys) {
            if ($section === 'database' && !$needsDatabaseServer) {
                continue;
            }
            foreach ($keys as $key) {
                if (!$isSet($key)) {
                    $issues[] = new EnvIssue(EnvIssue::ERROR, 'is required, but missing; Atom does not start without it', $key);
                }
            }
        }

        return $issues;
    }

    /**
     * Warns about settings that weaken the protection of `.env` when agents may use it.
     *
     * @return list<EnvIssue>
     */
    private function agentAccess(EnvFile $file): array
    {
        if (!EnvGate::fromFile($file)->on) {
            return [];
        }

        $flag = static fn(string $key): string => \strtolower(\trim($file->find($key)->value ?? ''));
        $issues = [];
        if (\in_array($flag('MCP_ALLOW_CLASS_INVOCATION'), ['true', '(true)', '1'], true)) {
            $issues[] = new EnvIssue(
                EnvIssue::WARNING,
                'lets agents run PHP methods, which can bypass the protection of .env; set it to false',
                'MCP_ALLOW_CLASS_INVOCATION',
                $file->find('MCP_ALLOW_CLASS_INVOCATION')?->line,
            );
        }
        if (\in_array($flag('MCP_AUTH_ON'), ['false', '(false)', '0'], true)) {
            $issues[] = new EnvIssue(
                EnvIssue::WARNING,
                'is off, so the atom.env.* tools refuse every call',
                'MCP_AUTH_ON',
                $file->find('MCP_AUTH_ON')?->line,
            );
        }

        return $issues;
    }

    private static function isTimezone(string $value): bool
    {
        try {
            return new DateTimeZone($value)->getName() !== '';
        } catch (Throwable) {
            return false;
        }
    }
}
