<?php

declare(strict_types=1);

namespace Atom\Log;

/**
 * Ephemeral, zero-retention log/error trace event streamed inline by `T4LOG` to subscribed tools
 * (`ErrorDebugger`, `PerformanceProfiler`, `TrafficInspector`, `McpServer`, external monitors)
 * without buffering history in RAM.
 */
final readonly class LogTraceEvent
{
    /**
     * @param array<string, mixed> $context Sanitized, size-bounded context snapshot
     */
    public function __construct(
        public int $priority,
        public string $level,
        public string $message,
        public string $occurredAt,
        public array $context = [],
        public ?GlobalErrorEvent $error = null,
    ) {
    }

    /**
     * Only the level decides: `$error` also describes warnings, deprecations and refused addresses.
     */
    public function isError(): bool
    {
        return $this->priority >= T4LOG::PRIORITY_ERR;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'priority' => $this->priority,
            'level' => $this->level,
            'message' => $this->message,
            'occurred_at' => $this->occurredAt,
            'context' => $this->context,
            'error' => $this->error?->toArray(),
        ];
    }
}
