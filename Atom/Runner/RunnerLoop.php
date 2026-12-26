<?php

declare(strict_types=1);

namespace Atom\Runner;

use Countable;
use Generator;

/**
 * The variable `$loop` inside `@foreach` and `@forelse`.
 *
 * `$loop->last` is right also for generators, because one element is read ahead.
 */
final class RunnerLoop
{
    /** Number of the element, counted from 0. */
    public private(set) int $index = -1;

    public private(set) bool $last = false;

    /** Number of elements, or null for a list that cannot be counted. */
    public readonly ?int $count;

    /** 1 for a loop that is not inside another one. */
    public readonly int $depth;

    /** Number of the element, counted from 1. */
    public int $iteration {
        get => $this->index + 1;
    }

    public bool $first {
        get => $this->index === 0;
    }

    public bool $even {
        get => $this->iteration % 2 === 0;
    }

    public bool $odd {
        get => $this->iteration % 2 === 1;
    }

    /** How many elements are left, or null for a list that cannot be counted. */
    public ?int $remaining {
        get => $this->count === null ? null : $this->count - $this->iteration;
    }

    /**
     * @param iterable<mixed, mixed> $items
     * @param self|null $parent The loop around this one
     */
    public function __construct(private readonly iterable $items, public readonly ?self $parent = null)
    {
        $this->count = \is_array($items) || $items instanceof Countable ? \count($items) : null;
        $this->depth = ($parent->depth ?? 0) + 1;
    }

    /**
     * @return Generator<mixed, mixed>
     */
    public function items(): Generator
    {
        $waiting = null;
        foreach ($this->items as $key => $value) {
            if ($waiting !== null) {
                $this->index++;
                yield $waiting[0] => $waiting[1];
            }
            $waiting = [$key, $value];
        }
        if ($waiting !== null) {
            $this->index++;
            $this->last = true;
            yield $waiting[0] => $waiting[1];
        }
    }

    public function isEmpty(): bool
    {
        return $this->index < 0;
    }
}
