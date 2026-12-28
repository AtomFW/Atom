<?php

declare(strict_types=1);

namespace Atom\Modules\AccessGuard;

/**
 * Immutable decision DTO returned by `AccessGuard::inspect()`.
 */
final readonly class BlockVerdict
{
    public function __construct(
        public bool $blocked,
        public string $reason = 'allowed',
        public string $matchedRule = '',
        public string $ip = '',
        public string $country = '',
        public string $fingerprint = '',
        public int $httpStatus = 403,
    ) {
    }

    public static function allow(string $ip = '', string $country = '', string $fingerprint = ''): self
    {
        return new self(
            blocked: false,
            reason: 'allowed',
            matchedRule: '',
            ip: $ip,
            country: $country,
            fingerprint: $fingerprint,
            httpStatus: 200,
        );
    }

    public static function deny(
        string $reason,
        string $matchedRule,
        string $ip = '',
        string $country = '',
        string $fingerprint = '',
        int $httpStatus = 403,
    ): self {
        return new self(
            blocked: true,
            reason: $reason,
            matchedRule: $matchedRule,
            ip: $ip,
            country: $country,
            fingerprint: $fingerprint,
            httpStatus: $httpStatus,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'blocked' => $this->blocked,
            'reason' => $this->reason,
            'matchedRule' => $this->matchedRule,
            'ip' => $this->ip,
            'country' => $this->country,
            'fingerprint' => $this->fingerprint,
            'httpStatus' => $this->httpStatus,
        ];
    }
}
