<?php

declare(strict_types=1);

namespace Atom\Security;

/**
 * Immutable outcome of a `RateLimiter` check (`final readonly`).
 */
final readonly class RateLimitDecision
{
    public function __construct(
        public bool $allowed,
        public string $policy,
        public string $bucketKey,
        public int $limit,
        public int $remaining,
        public int $hits,
        public int $resetAtEpoch,
        public int $retryAfterSeconds = 0,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'policy' => $this->policy,
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'hits' => $this->hits,
            'reset_at' => $this->resetAtEpoch,
            'retry_after_seconds' => $this->retryAfterSeconds,
        ];
    }
}
