<?php

declare(strict_types=1);

namespace Atom\Runner;

/**
 * A part of a template made by `RunnerConverter`, with other ways to write it when the first one is refused in its place.
 */
final class RunnerPiece
{
    /** Set when the imported name is no longer needed. */
    public bool $isLeftOut = false;

    private int $chosen = 0;
    private string $end = '';

    /**
     * @param int $line Line of the PHP view
     * @param non-empty-list<array{string, string}> $ways Text and its note for the author of the view
     * @param string $alias Name imported by this piece
     */
    public function __construct(
        public readonly int $line,
        private readonly array $ways,
        public readonly string $alias = '',
        public readonly bool $isHtml = false,
    ) {
    }

    public function text(): string
    {
        return ($this->ways[$this->chosen][0] ?? '') . $this->end;
    }

    public function note(): string
    {
        return $this->ways[$this->chosen][1] ?? '';
    }

    public function append(string $end): void
    {
        $this->end = $end === '' ? $this->end : $end;
    }

    public function hasNext(): bool
    {
        return isset($this->ways[$this->chosen + 1]);
    }

    public function next(): void
    {
        $this->chosen++;
    }
}
