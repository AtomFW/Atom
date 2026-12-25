<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use Atom\Config\DotConfig;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * The only way agents and the `env:*` commands reach `.env`: one variable per call, never the whole file.
 *
 * Every call re-reads the file and its switches ({@see EnvGate}), refuses secrets by name and by value and writes
 * changes and refused attempts to the journal.
 */
final class EnvManager
{
    private const int MAX_VALUE_LENGTH = 500;
    private const int LOCK_ATTEMPTS = 20;
    private const string OLD_CONFIGURATION = 'After changing .env restart the server or run "php atom.php config:clear"';

    private readonly string $projectRoot;
    private readonly EnvCatalog $catalog;
    private readonly EnvValidator $validator;
    private readonly EnvAccessPolicy $policy;
    private readonly EnvSecretDetector $detector;
    private readonly EnvAuditLog $journal;

    /**
     * @param array<string, mixed> $restrictions The `env` section of `config/mcp.php`; it can only tighten access
     * @param string $source Name written to the journal (`terminal` or `mcp`)
     */
    public function __construct(
        string $projectRoot,
        private readonly array $restrictions = [],
        private readonly string $source = 'terminal',
    ) {
        $this->projectRoot = \rtrim($projectRoot, '/\\');
        $this->catalog = new EnvCatalog($this->projectRoot);
        $this->validator = new EnvValidator($this->catalog);
        $this->policy = new EnvAccessPolicy();
        $this->detector = new EnvSecretDetector();
        $this->journal = new EnvAuditLog($this->projectRoot . '/runtime/log/env_changes.log');
    }

    /**
     * @throws EnvAccessDeniedException When the module is not switched on in the `.env` file
     */
    public function assertEnabled(): void
    {
        $this->openGate($this->file());
    }

    /**
     * Describes the current mode without throwing: `off`, `read-only` or `read and write`.
     */
    public function mode(): string
    {
        try {
            $gate = $this->openGate($this->file());
        } catch (RuntimeException) {
            return 'off';
        }

        return $gate->readOnly ? 'read-only' : 'read and write';
    }

    /**
     * Lists variable names with their access level, never values.
     *
     * @param bool $all Also list variables that are not in the file and use their defaults
     * @return list<array{key: string, access: string, type: string, set: bool}>
     */
    public function list(bool $all = false): array
    {
        $file = $this->file();
        $gate = $this->openGate($file);
        $inFile = \array_fill_keys(\array_map(static fn(EnvEntry $entry): string => $entry->key, $file->entries()), true);
        $keys = \array_keys($all ? [...$inFile, ...$this->catalog->all()] : $inFile);
        \sort($keys, \SORT_STRING);

        return \array_map(fn(string $key): array => [
            'key' => $key,
            'access' => $this->rule($key, $gate)->access->value,
            'type' => $this->catalog->find($key)->type->value ?? 'unknown',
            'set' => isset($inFile[$key]),
        ], $keys);
    }

    /**
     * Reads one variable exactly as written in the file.
     *
     * @return array<string, mixed>
     * @throws EnvAccessDeniedException When the name or the value looks sensitive
     */
    public function get(string $key): array
    {
        self::assertName($key);
        $file = $this->file();
        $rule = $this->rule($key, $this->openGate($file));
        $definition = $this->catalog->find($key);
        if ($rule->access === EnvAccess::Denied || $definition === null) {
            $this->refuse('get', $key, $rule->reason);
        }

        $entry = $file->find($key);
        $resembles = $this->detector->describe($entry->value ?? '') ?? $this->detector->describe((string) $definition->default);
        if ($resembles !== null) {
            $this->refuse('get', $key, "the value looks like {$resembles}");
        }

        return [
            'key' => $key,
            'set' => $entry !== null,
            'value' => $entry?->value,
            'default' => $definition->hasLiteralDefault ? $definition->default : null,
            'type' => $definition->type->value,
            'choices' => $definition->choices,
            'access' => $rule->access->value,
            'notes' => $this->notes($file, $key),
        ];
    }

    /**
     * Changes one variable. Nothing else in the file is touched.
     *
     * @return array{key: string, changed: bool, previous: string|null, value: string, notes: list<string>}
     * @throws EnvAccessDeniedException When the variable or the value is not allowed
     * @throws InvalidArgumentException When the value does not fit the setting
     */
    public function set(string $key, #[SensitiveParameter] string|int|float|bool $value): array
    {
        self::assertName($key);
        $lock = $this->lock();

        try {
            $file = $this->file();
            $gate = $this->openGate($file);
            $definition = $this->catalog->find($key);
            $rule = $this->rule($key, $gate);
            if ($rule->access !== EnvAccess::Writable || $definition === null) {
                $this->refuse('set', $key, $rule->reason);
            }
            if ($gate->readOnly) {
                $this->refuse('set', $key, EnvGate::fromFile($file)->readOnly
                    ? 'the module works in read-only mode (' . EnvGate::READ_ONLY . ')'
                    : 'config/mcp.php sets read-only mode. ' . self::OLD_CONFIGURATION);
            }

            $text = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $previous = $file->find($key)?->value;
            $resembles = $this->detector->describe($text) ?? $this->detector->describe($previous ?? '');
            if ($resembles !== null) {
                $this->refuse('set', $key, "the value looks like {$resembles}");
            }
            $text = $this->acceptedText($definition, $text);

            if ($previous !== $text) {
                $changed = $file->with($key, $text);
                $this->store($changed, ['source' => $this->source, 'action' => 'set', 'key' => $key, 'from' => $previous, 'to' => $text]);
                $file = $changed;
            }

            return [
                'key' => $key,
                'changed' => $previous !== $text,
                'previous' => $previous,
                'value' => $text,
                'notes' => $this->notes($file, $key),
            ];
        } finally {
            \flock($lock, \LOCK_UN);
            \fclose($lock);
        }
    }

    /**
     * Checks the whole file against the installed Atom version. Works also when the module is off, because no value is returned.
     *
     * @return array{atomVersion: string, valid: bool, variables: int, errors: int, warnings: int, issues: list<array<string, mixed>>}
     */
    public function validate(): array
    {
        $file = $this->file();
        $issues = $this->validator->check($file);
        if ($this->isConfigCached()) {
            $issues[] = new EnvIssue(EnvIssue::INFO, 'the configuration cache is active; changes work after "php atom.php config:clear"');
        }
        $count = static fn(string $severity): int => \count(\array_filter(
            $issues,
            static fn(EnvIssue $issue): bool => $issue->severity === $severity,
        ));

        return [
            'atomVersion' => self::atomVersion(),
            'valid' => $count(EnvIssue::ERROR) === 0,
            'variables' => \count($file->entries()),
            'errors' => $count(EnvIssue::ERROR),
            'warnings' => $count(EnvIssue::WARNING),
            'issues' => \array_map(static fn(EnvIssue $issue): array => $issue->toArray(), $issues),
        ];
    }

    /**
     * Tells whether the PHP code reads the variable, where, and whether its current value fits.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $key): array
    {
        self::assertName($key);
        $file = $this->file();
        $definition = $this->catalog->find($key);
        $rule = $this->policy->classify($key, $definition);
        $issues = $this->validator->checkVariable($file, $key);

        return [
            'key' => $key,
            'atomVersion' => self::atomVersion(),
            'existsInCode' => $definition !== null,
            'set' => $file->find($key) !== null,
            'valid' => $definition !== null
                && !\array_any($issues, static fn(EnvIssue $issue): bool => $issue->severity === EnvIssue::ERROR),
            'type' => $definition?->type->value,
            'choices' => $definition->choices ?? [],
            'configPaths' => $definition->configPaths ?? [],
            'locations' => $definition->locations ?? [],
            'similar' => $definition === null ? $this->catalog->suggest($key) : [],
            'access' => $rule->access->value,
            'issues' => \array_map(static fn(EnvIssue $issue): array => $issue->toArray(), $issues),
        ];
    }

    private function file(): EnvFile
    {
        return EnvFile::load($this->projectRoot . \DIRECTORY_SEPARATOR . '.env');
    }

    private function openGate(EnvFile $file): EnvGate
    {
        $inFile = EnvGate::fromFile($file);
        $gate = $inFile->tightenedBy($this->restrictions);
        if (!$gate->on) {
            throw new EnvAccessDeniedException($inFile->on
                ? 'Access to .env variables is switched off by config/mcp.php. ' . self::OLD_CONFIGURATION . '.'
                : 'Access to .env variables is off. Only the owner can switch it on, with ' . EnvGate::ON . '=true in the .env file.');
        }

        return $gate;
    }

    private function rule(string $key, EnvGate $gate): EnvRule
    {
        $rule = $this->policy->classify($key, $this->catalog->find($key));

        return match (true) {
            $rule->access === EnvAccess::Denied => $rule,
            $gate->denies($key) => new EnvRule(EnvAccess::Denied, 'the owner listed it in ' . EnvGate::DENY),
            $rule->access === EnvAccess::Writable && !$gate->allowsChange($key)
                => new EnvRule(EnvAccess::ReadOnly, 'it is not listed in ' . EnvGate::WRITABLE),
            default => $rule,
        };
    }

    /**
     * Checks the new text and returns it in the form written to the file.
     */
    private function acceptedText(EnvDefinition $definition, #[SensitiveParameter] string $value): string
    {
        $unsafe = match (true) {
            !\mb_check_encoding($value, 'UTF-8') || \preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value) === 1
                => 'must be a single line of plain text',
            \mb_strlen($value) > self::MAX_VALUE_LENGTH => 'is longer than ' . self::MAX_VALUE_LENGTH . ' characters',
            // "${X}" and "{{config:x}}" would copy another setting (even a password) into a visible place.
            \preg_match('/\$\{|\{\{|\{!!|</', $value) === 1 => 'must not contain "${", "{{", "{!!" or "<"',
            default => $this->validator->valueProblem($definition, $value),
        };
        if ($unsafe !== null) {
            throw new InvalidArgumentException("The value of {$definition->key} {$unsafe}.");
        }

        return $definition->type->canonical($value);
    }

    /**
     * Writes the journal first, so that every change on disk has its record, and corrects the record when saving fails.
     *
     * @param array<string, string|null> $record
     */
    private function store(EnvFile $file, #[SensitiveParameter] array $record): void
    {
        $this->journal->write($record);
        try {
            $file->save();
        } catch (RuntimeException $e) {
            $this->journal->write([...$record, 'failed' => $e->getMessage()]);

            throw $e;
        }
    }

    /**
     * @return list<string> Reasons why the running application may still use a different value
     */
    private function notes(EnvFile $file, string $key): array
    {
        $entry = $file->find($key);
        $notes = [];
        if (\count($file->findAll($key)) > 1) {
            $notes[] = 'The variable is defined more than once; the last definition is used.';
        }
        if ($entry !== null && $this->validator->isOverridden($entry)) {
            $notes[] = 'A process variable with the same name is used instead of the .env line.';
        }
        if ($this->isConfigCached()) {
            $notes[] = 'The configuration cache is active; the .env value works after "php atom.php config:clear".';
        }

        return $notes;
    }

    private function refuse(string $action, string $key, string $reason): never
    {
        try {
            $this->journal->write(['source' => $this->source, 'action' => $action, 'key' => $key, 'refused' => $reason]);
        } catch (RuntimeException) {
            // The attempt is refused anyway.
        }

        throw new EnvAccessDeniedException(($action === 'get' ? 'Reading ' : 'Changing ') . "{$key} is refused: {$reason}.");
    }

    /**
     * @return resource
     */
    private function lock(): mixed
    {
        $directory = $this->projectRoot . '/runtime/temp';
        \set_error_handler(static fn(): bool => true);
        try {
            $handle = \is_dir($directory) || \mkdir($directory, 0750, true) || \is_dir($directory)
                ? \fopen($directory . '/env.lock', 'c')
                : false;
        } finally {
            \restore_error_handler();
        }
        if ($handle === false) {
            throw new RuntimeException('The lock file in runtime/temp cannot be created, so nothing was changed.');
        }

        for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; $attempt++) {
            if (\flock($handle, \LOCK_EX | \LOCK_NB)) {
                return $handle;
            }
            \usleep(100_000);
        }
        \fclose($handle);

        throw new RuntimeException('Another change of the .env file is in progress. Try again in a moment.');
    }

    private function isConfigCached(): bool
    {
        return \is_file($this->projectRoot . '/runtime/cache/config/database.php');
    }

    private static function atomVersion(): string
    {
        return (string) DotConfig::get('atom.core.version', 'unknown');
    }

    /**
     * The rejected text is not repeated, because it may be a value pasted by mistake.
     */
    private static function assertName(string $key): void
    {
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,99}$/D', $key) !== 1) {
            throw new InvalidArgumentException('Give the name of one variable, for example APP_LOCALE.');
        }
    }
}
