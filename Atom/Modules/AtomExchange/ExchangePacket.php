<?php

declare(strict_types=1);

namespace Atom\Modules\AtomExchange;

/**
 * Immutable DTO representing an authenticated, checksum-verified inter-Atom data exchange message.
 */
final readonly class ExchangePacket
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public string $packetId,
        public string $senderNodeId,
        public string $recipientNodeId,
        public string $channel,
        public mixed $payload,
        public int $timestampNs,
        public string $keyId = 'atmx-k1',
        public bool $encrypted = true,
        public bool $compressed = false,
        public string $checksum = '',
        public string $checksumAlgo = 'sha256',
        public string $compressionCodec = 'none',
        public bool $signatureVerified = false,
        public array $scopes = [],
    ) {
    }

    /**
     * Deterministically verifies the payload checksum (or compares against an explicit `$expectedChecksum`).
     */
    public function verifyPayloadChecksum(?string $expectedChecksum = null): bool
    {
        $serialized = \json_encode($this->payload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if (!\is_string($serialized)) {
            return false;
        }

        $computed = ExchangeCipher::computeChecksum($serialized, $this->checksumAlgo);
        $target = $expectedChecksum ?? $this->checksum;

        return $target !== '' && \hash_equals($target, $computed);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'packetId' => $this->packetId,
            'senderNodeId' => $this->senderNodeId,
            'recipientNodeId' => $this->recipientNodeId,
            'channel' => $this->channel,
            'payload' => $this->payload,
            'timestampNs' => $this->timestampNs,
            'keyId' => $this->keyId,
            'encrypted' => $this->encrypted,
            'compressed' => $this->compressed,
            'checksum' => $this->checksum,
            'checksumAlgo' => $this->checksumAlgo,
            'compressionCodec' => $this->compressionCodec,
            'signatureVerified' => $this->signatureVerified,
            'scopes' => $this->scopes,
        ];
    }
}
