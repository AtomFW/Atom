<?php

declare(strict_types=1);

namespace Atom\Runner;

use Atom\Quick\QuickContext;

/**
 * An open directive of a template, such as `@if` without its `@endif` yet.
 */
final class RunnerBlock
{
    /** Whether `@empty` or `@default` has already been used. */
    public bool $hasElse = false;

    /**
     * @param string $name Name of the directive, or `x-name` for a tag of a component
     * @param list<string> $ends Directives that close it
     * @param QuickContext $context Place in HTML in which it starts
     * @param string $value Argument needed at its end
     */
    public function __construct(
        public readonly string $name,
        public readonly array $ends,
        public readonly int $line,
        public readonly QuickContext $context,
        public readonly string $value = '',
    ) {
    }

    public function isLoop(): bool
    {
        return \in_array($this->name, ['foreach', 'forelse', 'for', 'while'], true);
    }
}
