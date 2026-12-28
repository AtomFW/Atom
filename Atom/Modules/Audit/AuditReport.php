<?php

declare(strict_types=1);

namespace Atom\Modules\Audit;

/**
 * Findings of the audit by area, the most serious first.
 */
final readonly class AuditReport
{
    /**
     * @param array<string, list<Finding>> $findings
     */
    public function __construct(public array $findings)
    {
    }

    public function atLeast(Severity $lowest): self
    {
        return new self(\array_map(
            static fn(array $findings): array => \array_values(
                \array_filter($findings, static fn(Finding $finding): bool => $finding->severity->isAtLeast($lowest)),
            ),
            $this->findings,
        ));
    }

    public function count(Severity $severity): int
    {
        return \count(\array_filter($this->all(), static fn(Finding $finding): bool => $finding->severity === $severity));
    }

    /**
     * @return list<Finding>
     */
    public function all(): array
    {
        return \array_merge(...\array_values($this->findings));
    }

    /**
     * @return array{errors: int, warnings: int, infos: int, areas: array<string, list<array{severity: string, place: string, message: string, advice: string}>>}
     */
    public function toArray(): array
    {
        return [
            'errors' => $this->count(Severity::Error),
            'warnings' => $this->count(Severity::Warning),
            'infos' => $this->count(Severity::Info),
            'areas' => \array_map(
                static fn(array $findings): array => \array_map(static fn(Finding $finding): array => $finding->toArray(), $findings),
                $this->findings,
            ),
        ];
    }
}
