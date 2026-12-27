<?php

declare(strict_types=1);

namespace Atom\AllowedValue;

use Atom\Atom;
use Atom\DataBase\Row;
use Atom\Security\SafetyDataStructureVariable;
use Closure;
use WeakReference;

/**
 * Lists of values from the table `allowed_values` (`Atom::$app->allowedValues`, in short `allowed('users.status_id')`).
 */
final class AllowedValues
{
    /** @var array<string, array<string, AllowedList>> Table => column => list */
    private array $lists = [];

    private int $revision = 0;

    /**
     * @param bool $checksModels Whether models refuse to store a value that is not on the list of its column
     * @param (Closure(AllowedValue, ?string): ?string)|null $translate Gives the label in a language, or null
     */
    public function __construct(
        private readonly SafetyDataStructureVariable $source,
        public readonly bool $checksModels = true,
        private readonly ?Closure $translate = null,
    ) {
    }

    /**
     * Labels are translated when `resources/lang/<language>/allowed.php` has them, for example
     * `['users' => ['status_id' => ['active' => 'Aktywne']]]`. Values added in the application may have translations in the
     * database: `$translator->contents()->save('allowed_values', $id, 'en', ['value_label' => 'Packed'])`.
     *
     * @param array<array-key, mixed> $config Part `allowedValues` of `config/database.php`
     */
    public static function forApplication(Atom $app, SafetyDataStructureVariable $source, array $config): self
    {
        $kernel = WeakReference::create($app);

        return new self(
            $source,
            \filter_var($config['checkModels'] ?? true, \FILTER_VALIDATE_BOOL),
            static function (AllowedValue $value, ?string $locale) use ($kernel): ?string {
                $translator = $kernel->get()?->translator;
                $key = "allowed.{$value->list}.{$value->key}";

                return $translator === null ? null : $translator->template($key, $locale) ?? $translator->labelFromDatabase($value, $locale);
            },
        );
    }

    /**
     * @param string $name Table and column, such as `users.status_id`
     * @throws AllowedValueException When there is no such list
     */
    public function list(string $name): AllowedList
    {
        [$table, $column] = [...\explode('.', $name, 2), ''];

        return $this->ofTable($table)[$column]
            ?? throw new AllowedValueException("The table allowed_values has no list \"{$name}\". Lists: " . \implode(', ', $this->names()) . '.');
    }

    /**
     * @return array<string, AllowedList> Column => list
     */
    public function ofTable(string $table): array
    {
        return $this->lists()[$table] ?? [];
    }

    /**
     * Many lists for JavaScript: `new AtomAllowed({{js:lists}})` (`resources/js/AtomAllowed.js`).
     *
     * @param list<string> $names Tables and columns, such as `users.status_id`
     * @return array<string, list<array{id: int, key: string, label: string}>>
     */
    public function forScript(array $names, ?string $locale = null): array
    {
        $lists = [];
        foreach ($names as $name) {
            $lists[$name] = $this->list($name)->forScript($locale);
        }

        return $lists;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->lists() as $table => $columns) {
            foreach (\array_keys($columns) as $column) {
                $names[] = "{$table}.{$column}";
            }
        }
        \sort($names);

        return $names;
    }

    /**
     * Reads the table again on next use. Needed after a change made past the module `AllowedValueManager`.
     */
    public function forget(): void
    {
        $this->source->clearCache();
        $this->lists = [];
    }

    /**
     * @return array<string, array<string, AllowedList>>
     */
    private function lists(): array
    {
        $rows = $this->source->rows();
        if ($this->lists !== [] && $this->revision === $this->source->revision()) {
            return $this->lists;
        }

        $values = [];
        foreach ($rows as $row) {
            $values[Row::toString($row['table_name'])][Row::toString($row['column_name'])][] = AllowedValue::fromRow($row);
        }
        $lists = [];
        foreach ($values as $table => $columns) {
            foreach ($columns as $column => $ofColumn) {
                $lists[$table][$column] = new AllowedList("{$table}.{$column}", $ofColumn, $this->translate);
            }
        }
        $this->revision = $this->source->revision();

        return $this->lists = $lists;
    }
}
