<?php

declare(strict_types=1);

namespace Atom\AllowedValue;

use Closure;

/**
 * Values allowed in one column, for example `allowed('users.status_id')`.
 *
 * Names are checked everywhere: a misspelt one throws an exception with the correct ones. Values that were switched off
 * are still known, because older rows may have them, but forms do not offer them and models do not accept them.
 */
final readonly class AllowedList
{
    private const int MAX_NAMED = 40;

    /** @var array<int, AllowedValue> In the order for people */
    private array $byId;

    /** @var array<string, AllowedValue> */
    private array $byKey;

    /**
     * @param list<AllowedValue> $values
     * @param (Closure(AllowedValue, ?string): ?string)|null $translate Gives the label in a language, or null
     */
    public function __construct(
        public string $name,
        array $values,
        private ?Closure $translate = null,
    ) {
        \usort($values, static fn(AllowedValue $one, AllowedValue $two): int => [$one->sortOrder, $one->id] <=> [$two->sortOrder, $two->id]);
        $this->byId = \array_column($values, null, 'id');
        $this->byKey = \array_column($values, null, 'key');
    }

    /**
     * Number of the value, for example `allowed('users.status_id')->id('active')`.
     */
    public function id(string $key): int
    {
        return $this->byKey($key)->id;
    }

    /**
     * Numbers of many values, for example for a query.
     *
     * @return list<int>
     */
    public function ids(string ...$keys): array
    {
        return \array_map($this->id(...), \array_values($keys));
    }

    /**
     * Name of the value with this number.
     */
    public function key(int $id): string
    {
        return $this->get($id)->key;
    }

    /**
     * Tells whether the value is one of the given names, for example `->is($user->statusId, 'suspended')`.
     *
     * A number that is not on the list is none of them.
     */
    public function is(int|string|null $value, string $key, string ...$keys): bool
    {
        $wanted = \array_map($this->byKey(...), [$key, ...\array_values($keys)]);
        $found = $value === null ? null : $this->find($value);

        return $found !== null && \in_array($found, $wanted, true);
    }

    public function get(int|string $value): AllowedValue
    {
        return $this->find($value) ?? throw $this->unknown($value);
    }

    /**
     * @param int|string $value Number, or the name for tables that keep names
     */
    public function find(int|string $value): ?AllowedValue
    {
        $isNumber = \is_int($value) || (\ctype_digit($value) && \strlen($value) < 19);

        return ($isNumber ? $this->byId[(int) $value] ?? null : null) ?? $this->byKey[(string) $value] ?? null;
    }

    /**
     * Tells whether the value may be chosen now.
     */
    public function accepts(int|string $value): bool
    {
        return $this->find($value)?->isActive === true;
    }

    /**
     * Name of the value for people, in the language of the visitor when there is a translation. Not escaped for HTML.
     */
    public function label(int|string $value, ?string $locale = null): string
    {
        return $this->labelOf($this->get($value), $locale);
    }

    /**
     * Number => name for people of the values that may be chosen, for a select field.
     *
     * @param int|string|null $current Value of the edited row; it stays on the list even when it was switched off
     * @return array<int, string>
     */
    public function options(int|string|null $current = null, ?string $locale = null): array
    {
        $kept = $current === null ? null : $this->find($current);

        return \array_map(
            fn(AllowedValue $value): string => $this->labelOf($value, $locale),
            \array_filter($this->byId, static fn(AllowedValue $value): bool => $value->isActive || $value === $kept),
        );
    }

    /**
     * The same values for JavaScript.
     *
     * @return list<array{id: int, key: string, label: string}>
     */
    public function forScript(?string $locale = null): array
    {
        return \array_map(
            fn(AllowedValue $value): array => ['id' => $value->id, 'key' => $value->key, 'label' => $this->labelOf($value, $locale)],
            \array_values(\array_filter($this->byId, static fn(AllowedValue $value): bool => $value->isActive)),
        );
    }

    /**
     * @return list<AllowedValue> Also the ones that were switched off
     */
    public function all(): array
    {
        return \array_values($this->byId);
    }

    public function unknown(int|string $value): AllowedValueException
    {
        $known = \array_keys(\array_filter($this->byKey, static fn(AllowedValue $one): bool => $one->isActive));
        $more = \count($known) > self::MAX_NAMED ? ', ...' : '';

        return new AllowedValueException(
            "\"{$value}\" is not allowed in {$this->name}. Allowed values: " . \implode(', ', \array_slice($known, 0, self::MAX_NAMED)) . "{$more}.",
        );
    }

    /**
     * Unlike `get()` it does not take a number: `id('70')` would be a mistake in the code.
     */
    private function byKey(string $key): AllowedValue
    {
        return $this->byKey[$key] ?? throw $this->unknown($key);
    }

    private function labelOf(AllowedValue $value, ?string $locale): string
    {
        return ($this->translate === null ? null : ($this->translate)($value, $locale)) ?? $value->label;
    }
}
