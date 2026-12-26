<?php

declare(strict_types=1);

namespace Atom\Runner;

use Closure;
use InvalidArgumentException;

/**
 * Runner: templates `resources/Views/<name>.runner.php` with directives such as `@if`, `@foreach` and `@extends`.
 *
 * The application adds its own directives before it renders the first view:
 *
 *     runner()->directive('price', static fn(float $price): string => number_format($price, 2, ',', ' ') . ' zł');
 *     runner()->if('premium', static fn(): bool => Atom::$app->user?->isPremium() === true);
 *
 * In a template `@price($product->price)` and `@premium ... @else ... @endpremium`.
 */
final class Runner
{
    /** @var array<string, Closure> */
    private array $directives = [];

    /** @var array<string, Closure> */
    private array $conditions = [];

    /**
     * Adds a directive that prints something. The result is escaped for HTML; return `runner()->html(...)` for ready HTML.
     */
    public function directive(string $name, Closure $make): self
    {
        $this->assertFree($name);
        $this->directives[$name] = $make;

        return $this;
    }

    /**
     * Adds a condition: `@name(...)`, `@else`, `@endname`.
     */
    public function if(string $name, Closure $condition): self
    {
        $this->assertFree($name);
        $this->assertFree('end' . $name);
        $this->conditions[$name] = $condition;

        return $this;
    }

    /**
     * Marks a text as ready HTML. Escape everything typed by visitors before you put it there.
     */
    public function html(string $html): RunnerHtml
    {
        return new RunnerHtml($html);
    }

    /**
     * @return list<string>
     */
    public function directives(): array
    {
        return \array_keys($this->directives);
    }

    /**
     * @return list<string>
     */
    public function conditions(): array
    {
        return \array_keys($this->conditions);
    }

    /**
     * @internal Used by prepared templates
     */
    public function call(string $name, mixed ...$arguments): mixed
    {
        return ($this->directives[$name] ?? throw new RunnerException("There is no directive @{$name}."))(...$arguments);
    }

    /**
     * @internal Used by prepared templates
     */
    public function test(string $name, mixed ...$arguments): bool
    {
        return (bool) ($this->conditions[$name] ?? throw new RunnerException("There is no condition @{$name}."))(...$arguments);
    }

    private function assertFree(string $name): void
    {
        if (\preg_match('/^[a-z][A-Za-z0-9]*$/', $name) !== 1) {
            throw new InvalidArgumentException("\"{$name}\" is not a correct name of a directive. Use letters and digits, starting with a small letter.");
        }
        $isEnd = \str_starts_with($name, 'end') && isset($this->conditions[\substr($name, 3)]);
        if ($isEnd || RunnerCompiler::isBuiltIn($name) || isset($this->directives[$name]) || isset($this->conditions[$name])) {
            throw new InvalidArgumentException("The directive @{$name} already exists.");
        }
    }
}
