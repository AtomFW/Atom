<?php

declare(strict_types=1);

namespace Atom\DataBase\Schema;

/**
 * Index of a table.
 *
 * `$columns` is a list of names, or a map from a name to `\SortDirection` or to the number of leading characters
 * that MySQL should index (other databases index the whole value).
 */
final readonly class IndexDefinition
{
    /** @var array<string, \SortDirection|int> */
    public array $columns;

    /**
     * @param array<int|string, string|int|\SortDirection> $columns
     */
    public function __construct(
        array $columns,
        public ?string $name = null,
        public bool $isUnique = false,
        public bool $isSpatial = false,
    ) {
        $normalized = [];
        foreach ($columns as $key => $value) {
            if (\is_string($key)) {
                if (\is_string($value)) {
                    throw new \InvalidArgumentException("Index option of column '{$key}' must be a sort direction or a length.");
                }
                $normalized[$key] = $value;
                continue;
            }
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('A column of an index must be given by its name.');
            }
            $normalized[$value] = \SortDirection::Ascending;
        }

        if ($normalized === []) {
            throw new \InvalidArgumentException('An index needs at least one column.');
        }

        $this->columns = $normalized;
    }

    /**
     * @return list<string>
     */
    public function columnNames(): array
    {
        return \array_keys($this->columns);
    }
}
