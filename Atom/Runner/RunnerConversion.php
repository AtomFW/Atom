<?php

declare(strict_types=1);

namespace Atom\Runner;

/**
 * A template made of a PHP view.
 */
final readonly class RunnerConversion
{
    /**
     * @param list<array{line: int, note: string}> $notes What the author should look at, with lines of the PHP view
     */
    public function __construct(
        public string $text,
        public array $notes,
    ) {
    }
}
