<?php

declare(strict_types=1);

namespace Atom\Modules\AtomExchange;

/**
 * Immutable peer authorization policy defining allowed channels, scopes, and optional Ed25519 public key
 * for zero-trust inter-Atom communication.
 */
final readonly class ExchangePeerRule
{
    /**
     * @param list<string> $allowedChannels Exact channel names or prefix wildcards (`'orders.*'`, `'*'`)
     * @param list<string> $scopes Allowed capability scopes (`'exchange.send'`, `'exchange.receive'`, `'*'`)
     */
    public function __construct(
        public string $nodeId,
        public array $allowedChannels = ['*'],
        public ?string $signingPublicKeyHex = null,
        public array $scopes = ['*'],
    ) {
    }

    public function allowsChannel(string $channel): bool
    {
        foreach ($this->allowedChannels as $pattern) {
            $clean = \trim($pattern);
            if ($clean === '*' || $clean === $channel) {
                return true;
            }
            if (\str_ends_with($clean, '.*')) {
                $prefix = \substr($clean, 0, -1); // keeps trailing dot, e.g. 'orders.'
                if (\str_starts_with($channel, $prefix) || $channel === \rtrim($prefix, '.')) {
                    return true;
                }
            }
        }

        return false;
    }

    public function hasScope(string $scope): bool
    {
        return \array_any(
            $this->scopes,
            static fn(string $granted): bool => $granted === '*' || $granted === $scope,
        );
    }
}
