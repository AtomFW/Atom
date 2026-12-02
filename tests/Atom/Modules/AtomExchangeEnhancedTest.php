<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Cache\InMemoryRedisAdapter;
use Atom\Exception\ForbiddenException;
use Atom\Modules\AtomExchange\AtomExchange;
use Atom\Modules\AtomExchange\ExchangeCipher;
use PHPUnit\Framework\TestCase;

final class AtomExchangeEnhancedTest extends TestCase
{
    public function testEd25519AuthenticityPeerChannelAuthorizationChecksumsAndCompressionCodecs(): void
    {
        $sharedSecret = \bin2hex(\random_bytes(32));
        $alphaSignKeys = ExchangeCipher::generateSigningKeyPair();
        $betaSignKeys = ExchangeCipher::generateSigningKeyPair();

        $nodeAlpha = new AtomExchange([
            'nodeId' => 'atom-alpha',
            'encryption' => [
                'on' => true,
                'sharedSecret' => $sharedSecret,
                'keyId' => 'cluster-k2',
                'signingSecretKey' => $alphaSignKeys['secretKey'],
                'requireSignature' => true,
            ],
            'framing' => [
                'compress' => true,
                'compressionCodec' => 'gzip',
                'compressionLevel' => 6,
                'compressThresholdBytes' => 128,
                'checksumAlgo' => 'xxh128',
            ],
            'authorization' => [
                'strict' => true,
                'enforceRecipientMatch' => true,
            ],
        ]);

        $nodeBeta = new AtomExchange([
            'nodeId' => 'atom-beta',
            'encryption' => [
                'on' => true,
                'sharedSecret' => $sharedSecret,
                'keyId' => 'cluster-k2',
                'signingSecretKey' => $betaSignKeys['secretKey'],
                'requireSignature' => true,
            ],
            'framing' => [
                'compress' => true,
                'compressionCodec' => 'gzip',
                'compressionLevel' => 6,
                'compressThresholdBytes' => 128,
                'checksumAlgo' => 'xxh128',
            ],
            'authorization' => [
                'strict' => true,
                'enforceRecipientMatch' => true,
            ],
        ]);

        // Authorize `atom-alpha` on `atom-beta` ONLY for `orders.*` channels with scope `exchange.write`
        $nodeBeta->authorizePeer(
            nodeId: 'atom-alpha',
            allowedChannels: ['orders.*'],
            signingPublicKeyHex: $alphaSignKeys['publicKey'],
            scopes: ['exchange.write'],
        );

        $payload = [
            'batchId' => 'ORD-2026-99',
            'rows' => \array_fill(0, 30, ['sku' => 'ATOM-86', 'price' => 199.99]),
        ];

        $wire = $nodeAlpha->sealFrame(
            recipientNodeId: 'atom-beta',
            channel: 'orders.created',
            payload: $payload,
            forceCompress: true,
            codecOverride: 'gzip',
            scopes: ['exchange.write'],
        );

        $packet = $nodeBeta->openFrame($wire, requiredScope: 'exchange.write');

        self::assertTrue($packet->encrypted);
        self::assertTrue($packet->compressed);
        self::assertSame('gzip', $packet->compressionCodec);
        self::assertTrue($packet->signatureVerified);
        self::assertSame('xxh128', $packet->checksumAlgo);
        self::assertTrue($packet->verifyPayloadChecksum());
        self::assertSame($payload, $packet->payload);

        // Unauthorized channel (`users.delete`) from `atom-alpha` must be rejected by ACL!
        $forbiddenFrame = $nodeAlpha->sealFrame(
            recipientNodeId: 'atom-beta',
            channel: 'users.delete',
            payload: ['id' => 1],
            scopes: ['exchange.write'],
        );

        try {
            $nodeBeta->openFrame($forbiddenFrame);
            self::fail('Expected unauthorized channel access to throw ForbiddenException.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('not authorized', $e->getMessage());
        }
    }

    public function testStreamingCompressionBroadcastAndPeerAuthTokens(): void
    {
        $redis = new InMemoryRedisAdapter(true);
        $secret = 'broadcast-exchange-secret-key-2026';

        $hub = new AtomExchange([
            'nodeId' => 'hub',
            'encryption' => ['on' => true, 'sharedSecret' => $secret],
        ], $redis);

        $worker1 = new AtomExchange([
            'nodeId' => 'worker-1',
            'encryption' => ['on' => true, 'sharedSecret' => $secret],
        ], $redis);

        $worker2 = new AtomExchange([
            'nodeId' => 'worker-2',
            'encryption' => ['on' => true, 'sharedSecret' => $secret],
        ], $redis);

        $sent = $hub->broadcastViaRedis(['worker-1', 'worker-2'], 'config.reload', ['rev' => 7]);
        self::assertCount(2, $sent);
        self::assertSame(['rev' => 7], $worker1->receiveFromRedis()[0]->payload);
        self::assertSame(['rev' => 7], $worker2->receiveFromRedis()[0]->payload);

        // Streaming chunk compression + decompression (`O(1)` Generator)
        $chunks = [
            \str_repeat('Atom-Stream-Chunk-Alpha|', 80),
            \str_repeat('Atom-Stream-Chunk-Beta|', 80),
        ];
        $compressedChunks = \iterator_to_array($hub->streamCompress($chunks, 'zlib', 5));
        $restored = \implode('', \iterator_to_array($hub->streamDecompress($compressedChunks, 'zlib')));
        self::assertSame(\implode('', $chunks), $restored);

        // Signed peer bearer token verification
        $token = $hub->createPeerAuthToken('worker-1', ['telemetry.read', 'cache.flush']);
        $claims = $worker1->verifyPeerAuthToken($token, 'telemetry.read');
        self::assertSame('hub', $claims['iss']);
        self::assertSame('worker-1', $claims['aud']);
    }
}
