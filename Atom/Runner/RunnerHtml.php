<?php

declare(strict_types=1);

namespace Atom\Runner;

use Override;
use Stringable;

/**
 * Ready HTML, which `{{ }}` does not escape between tags: the content of a component or `runner()->html('<b>new</b>')`.
 */
final readonly class RunnerHtml implements Stringable
{
    public function __construct(private string $html)
    {
    }

    /**
     * Tells whether there is nothing to show, for example `@if ($footer->isEmpty())`.
     */
    public function isEmpty(): bool
    {
        return \trim($this->html) === '';
    }

    #[Override]
    public function __toString(): string
    {
        return $this->html;
    }
}
