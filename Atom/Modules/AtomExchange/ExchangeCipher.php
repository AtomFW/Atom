<?php

declare(strict_types=1);

namespace Atom\Modules\AtomExchange;

use Atom\Config\Settings;
use Atom\Security\ReplayGuard;
use Closure;
use Generator;
use InvalidArgumentException;
use Random\Engine\Secure;
use Random\Randomizer;
use RuntimeException;
use SensitiveParameter;
use Time\Duration;

/**
 * High-speed binary AEAD frame cipher (`ATMX` v1) using libsodium XChaCha20-Poly1305 IETF
 * (with OpenSSL AES-256-GCM fallback), HKDF-SHA256 key derivation, X25519 ECDH peer agreement,
 * Ed25519 asymmetric sender authenticity signatures, dual wire/payload checksum validation,
 * configurable on-the-fly compression (`deflate`, `gzip`, `zlib`), and bounded anti-replay protection.
 */
final class ExchangeCipher
{
    private const string MAGIC = 'ATMX';
    private const int WIRE_VERSION = 1;
    private const int FLAG_ENCRYPTED = 0x01;
    private const int FLAG_COMPRESSED = 0x02;
    private const int FLAG_SODIUM = 0x04;
    private const int FLAG_SIGNED = 0x08;
    /** Up to this size decompressed data is accepted whatever the ratio */
    private const int ALWAYS_EXPANDED_BYTES = 4096;
    /** The recipient refuses data compressed more than this, because a small message could then fill its memory */
    private const int DEFAULT_EXPANSION_RATIO = 64;

    /** @var non-empty-list<array{aead: string, mac: string, token: string}> The current keys, then others that are still accepted */
    private array $keys;

    /** @var (Closure(): list<string>)|null */
    private ?Closure $secrets = null;

    /** @var list<string> */
    private array $knownSecrets = [];

    private string $keyId;
    private bool $encryptEnabled;
    private bool $compressEnabled;
    private string $compressionCodec;
    private int $compressionLevel;
    private int $compressThresholdBytes;
    private int $maxFrameBytes;
    private int $maxExpansionRatio;
    private string $checksumAlgo;
    private Duration $replayWindow;
    private ReplayGuard $replayGuard;
    /** @var non-empty-string|null */
    private ?string $signingSecretKeyBin = null;
    private bool $requireSignature;
    private Randomizer $randomizer;

    /**
     * Trusted peer Ed25519 public keys (`nodeId => raw 32-byte binary key`).
     *
     * @var array<string, non-empty-string>
     */
    private array $trustedPeerSignKeys = [];

    public function __construct(
        #[SensitiveParameter]
        string $sharedSecret,
        string $keyId = 'atmx-k1',
        bool $encryptEnabled = true,
        bool $compressEnabled = true,
        int $compressThresholdBytes = 1024,
        int $maxFrameBytes = 4_194_304,
        ?Duration $replayWindow = null,
        int $maxReplayNonces = 4096,
        string $compressionCodec = 'deflate',
        int $compressionLevel = 3,
        string $checksumAlgo = 'sha256',
        #[SensitiveParameter]
        string $signingSecretKeyHex = '',
        bool $requireSignature = false,
        int $maxExpansionRatio = 64,
        ?ReplayGuard $replayGuard = null,
        private string $replayScope = '',
    ) {
        if ($encryptEnabled && \trim($sharedSecret) === '') {
            throw new InvalidArgumentException('ExchangeCipher requires a non-empty shared secret when encryption is enabled.');
        }

        $seed = $sharedSecret !== '' ? $sharedSecret : 'atom-unencrypted-frame-key';
        $this->keyId = $keyId !== '' ? $keyId : 'atmx-k1';
        $this->keys = [$this->deriveKeys($seed)];
        $this->encryptEnabled = $encryptEnabled;
        $this->compressEnabled = $compressEnabled;
        $this->compressionCodec = self::normalizeCodec($compressionCodec);
        $this->compressionLevel = \clamp($compressionLevel, 1, 9);
        $this->compressThresholdBytes = \clamp($compressThresholdBytes, 64, 16_777_216);
        $this->maxFrameBytes = \clamp($maxFrameBytes, 1024, 67_108_864);
        $this->maxExpansionRatio = \clamp($maxExpansionRatio, 2, 1024);
        $this->checksumAlgo = self::normalizeChecksumAlgo($checksumAlgo);
        $this->replayWindow = $replayWindow ?? Duration::fromSeconds(30);
        $this->replayGuard = $replayGuard ?? new ReplayGuard(maxInMemory: \clamp($maxReplayNonces, 64, 100_000));
        $this->requireSignature = $requireSignature;
        $this->randomizer = new Randomizer(new Secure());

        if (\trim($signingSecretKeyHex) !== '') {
            $this->setSigningSecretKey($signingSecretKeyHex);
        }
    }

    /**
     * Takes the shared secret from this function every time, so it may change while the process works.
     *
     * @param Closure(): list<string> $secrets The current secret, then others that are still accepted
     */
    public function useSecrets(Closure $secrets): self
    {
        $this->secrets = $secrets;

        return $this;
    }

    /**
     * @return non-empty-list<array{aead: string, mac: string, token: string}>
     */
    private function keys(): array
    {
        $secrets = $this->secrets !== null ? ($this->secrets)() : [];
        if ($secrets !== [] && $secrets !== $this->knownSecrets) {
            $this->keys = \array_map($this->deriveKeys(...), $secrets);
            $this->knownSecrets = $secrets;
        }

        return $this->keys;
    }

    /**
     * @return array{aead: string, mac: string, token: string}
     */
    private function deriveKeys(#[SensitiveParameter] string $secret): array
    {
        return [
            'aead' => \hash_hkdf('sha256', $secret, 32, 'atom-exchange-aead|' . $this->keyId),
            'mac' => \hash_hkdf('sha256', $secret, 32, 'atom-exchange-mac|' . $this->keyId),
            'token' => \hash_hkdf('sha256', $secret, 32, 'atom-exchange-token|' . $this->keyId),
        ];
    }

    /**
     * Generates an X25519 keypair (hex-encoded public & secret keys) for zero-trust ECDH peer pairing.
     *
     * @return array{publicKey: string, secretKey: string}
     */
    public static function generateKeyPair(): array
    {
        $pair = \sodium_crypto_box_keypair();
        return [
            'publicKey' => \bin2hex(\sodium_crypto_box_publickey($pair)),
            'secretKey' => \bin2hex(\sodium_crypto_box_secretkey($pair)),
        ];
    }

    /**
     * Generates an Ed25519 signing keypair (hex-encoded) for non-repudiable node identity authenticity.
     *
     * @return array{publicKey: string, secretKey: string}
     */
    public static function generateSigningKeyPair(): array
    {
        $pair = \sodium_crypto_sign_keypair();
        return [
            'publicKey' => \bin2hex(\sodium_crypto_sign_publickey($pair)),
            'secretKey' => \bin2hex(\sodium_crypto_sign_secretkey($pair)),
        ];
    }

    /**
     * Derives a symmetric 256-bit shared secret (hex) from our X25519 secret key and a peer's public key.
     */
    public static function derivePeerSecret(
        #[SensitiveParameter]
        string $ourSecretKeyHex,
        string $peerPublicKeyHex,
        string $context = 'atom-cluster-v1',
    ): string {
        $sk = \hex2bin(\trim($ourSecretKeyHex));
        $pk = \hex2bin(\trim($peerPublicKeyHex));
        if ($sk === false || $pk === false || \strlen($sk) !== \SODIUM_CRYPTO_BOX_SECRETKEYBYTES || \strlen($pk) !== \SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new InvalidArgumentException('Invalid X25519 key lengths supplied for ECDH key agreement.');
        }

        $rawShared = \sodium_crypto_scalarmult($sk, $pk);
        return \bin2hex(\hash_hkdf('sha256', $rawShared, 32, $context));
    }

    /**
     * Computes a deterministic integrity checksum (`sha256`, `xxh128`, or `crc32c`).
     */
    public static function computeChecksum(string $data, string $algo = 'sha256'): string
    {
        $resolved = self::normalizeChecksumAlgo($algo);
        return \hash($resolved, $data);
    }

    /**
     * Constant-time checksum verification (`\hash_equals()`).
     */
    public static function verifyChecksum(string $data, string $expectedChecksum, string $algo = 'sha256'): bool
    {
        if (\trim($expectedChecksum) === '') {
            return false;
        }

        $actual = self::computeChecksum($data, $algo);
        return \hash_equals(\strtolower(\trim($expectedChecksum)), \strtolower($actual));
    }

    /**
     * Compresses data on the fly using `deflate`, `gzip`, or `zlib` at the specified level (`1..9`).
     */
    public static function compressData(string $data, string $codec = 'deflate', int $level = 3): string
    {
        $normalized = self::normalizeCodec($codec);
        if ($normalized === 'none' || $data === '') {
            return $data;
        }

        $safeLevel = \clamp($level, 1, 9);
        $compressed = match ($normalized) {
            'gzip' => \gzencode($data, $safeLevel),
            'zlib' => \gzcompress($data, $safeLevel),
            default => \gzdeflate($data, $safeLevel),
        };

        if ($compressed === false) {
            throw new RuntimeException("AtomExchange on-the-fly compression failed for codec '{$normalized}'.");
        }

        return $compressed;
    }

    /**
     * Decompresses on-the-fly compressed data with strict `maxBytes` & expansion-ratio bomb protection.
     */
    public static function decompressData(
        string $compressed,
        string $codec = 'deflate',
        int $maxBytes = 4_194_304,
        int $maxExpansionRatio = 64,
    ): string {
        $normalized = self::normalizeCodec($codec);
        if ($normalized === 'none' || $compressed === '') {
            return $compressed;
        }

        $safeMax = \clamp($maxBytes, 1024, 67_108_864);
        $ratioCap = \min($safeMax, self::expansionLimit($compressed, $maxExpansionRatio));

        $encoding = match ($normalized) {
            'gzip' => \ZLIB_ENCODING_GZIP,
            'zlib' => \ZLIB_ENCODING_DEFLATE,
            default => \ZLIB_ENCODING_RAW,
        };

        $ctx = \inflate_init($encoding);
        if ($ctx === false) {
            throw new RuntimeException("Failed to initialize zlib inflate context for codec '{$normalized}'.");
        }

        $out = '';
        $chunkSize = 32_768;
        $totalLen = \strlen($compressed);

        for ($offset = 0; $offset < $totalLen; $offset += $chunkSize) {
            $slice = \substr($compressed, $offset, $chunkSize);
            $mode = ($offset + $chunkSize >= $totalLen) ? \ZLIB_FINISH : \ZLIB_SYNC_FLUSH;
            $inflated = \inflate_add($ctx, $slice, $mode);
            if ($inflated === false) {
                throw new RuntimeException('Failed to decompress AtomExchange payload (corrupted compressed stream).');
            }
            $out .= $inflated;
            if (\strlen($out) > $ratioCap) {
                throw new RuntimeException('AtomExchange decompressed payload exceeds safe size / expansion ratio limit.');
            }
        }

        return $out;
    }

    private static function expansionLimit(string $compressed, int $maxExpansionRatio): int
    {
        return \max(self::ALWAYS_EXPANDED_BYTES, \strlen($compressed) * \clamp($maxExpansionRatio, 2, 1024));
    }

    /**
     * Streams on-the-fly compression over iterable chunks in `O(1)` memory (`Generator`).
     *
     * @param iterable<int, string> $chunks
     * @return Generator<int, string>
     */
    public static function streamCompress(iterable $chunks, string $codec = 'deflate', int $level = 3): Generator
    {
        $normalized = self::normalizeCodec($codec);
        $encoding = match ($normalized) {
            'gzip' => \ZLIB_ENCODING_GZIP,
            'zlib' => \ZLIB_ENCODING_DEFLATE,
            default => \ZLIB_ENCODING_RAW,
        };

        $ctx = \deflate_init($encoding, ['level' => \clamp($level, 1, 9)]);
        if ($ctx === false) {
            throw new RuntimeException('Failed to initialize streaming deflate context.');
        }

        $idx = 0;
        foreach ($chunks as $chunk) {
            if ($chunk === '') {
                continue;
            }
            $part = \deflate_add($ctx, $chunk, \ZLIB_NO_FLUSH);
            if ($part === false) {
                throw new RuntimeException('Streaming compression chunk failed.');
            }
            if ($part !== '') {
                yield $idx => $part;
                $idx++;
            }
        }

        $tail = \deflate_add($ctx, '', \ZLIB_FINISH);
        if ($tail === false) {
            throw new RuntimeException('Streaming compression finalization failed.');
        }
        if ($tail !== '') {
            yield $idx => $tail;
        }
    }

    /**
     * Streams on-the-fly decompression over iterable chunks in `O(1)` memory (`Generator`).
     *
     * @param iterable<int, string> $chunks
     * @return Generator<int, string>
     */
    public static function streamDecompress(
        iterable $chunks,
        string $codec = 'deflate',
        int $maxOutputBytes = 16_777_216,
    ): Generator {
        $normalized = self::normalizeCodec($codec);
        $encoding = match ($normalized) {
            'gzip' => \ZLIB_ENCODING_GZIP,
            'zlib' => \ZLIB_ENCODING_DEFLATE,
            default => \ZLIB_ENCODING_RAW,
        };

        $ctx = \inflate_init($encoding);
        if ($ctx === false) {
            throw new RuntimeException('Failed to initialize streaming inflate context.');
        }

        $emittedBytes = 0;
        $safeCap = \clamp($maxOutputBytes, 1024, 134_217_728);
        $idx = 0;

        foreach ($chunks as $chunk) {
            if ($chunk === '') {
                continue;
            }
            $part = \inflate_add($ctx, $chunk, \ZLIB_SYNC_FLUSH);
            if ($part === false) {
                throw new RuntimeException('Streaming decompression failed on corrupted chunk.');
            }
            $emittedBytes += \strlen($part);
            if ($emittedBytes > $safeCap) {
                throw new RuntimeException('Streaming decompression exceeded maxOutputBytes limit.');
            }
            if ($part !== '') {
                yield $idx => $part;
                $idx++;
            }
        }
    }

    public function setSigningSecretKey(#[SensitiveParameter] string $secretKeyHex): self
    {
        $bin = \hex2bin(\trim($secretKeyHex));
        if ($bin === false || \strlen($bin) !== \SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Invalid Ed25519 signing secret key hex length.');
        }

        $this->signingSecretKeyBin = $bin;
        return $this;
    }

    public function registerPeerPublicKey(string $nodeId, string $publicKeyHex): self
    {
        $cleanNode = \trim($nodeId);
        $bin = \hex2bin(\trim($publicKeyHex));
        if ($cleanNode === '' || $bin === false || \strlen($bin) !== \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException('Invalid nodeId or Ed25519 public key hex length.');
        }

        if (\count($this->trustedPeerSignKeys) >= 2048 && !isset($this->trustedPeerSignKeys[$cleanNode])) {
            unset($this->trustedPeerSignKeys[\array_key_first($this->trustedPeerSignKeys)]);
        }

        $this->trustedPeerSignKeys[$cleanNode] = $bin;
        return $this;
    }

    public function setRequireSignature(bool $require): self
    {
        $this->requireSignature = $require;
        return $this;
    }

    /**
     * Seals an arbitrary payload into a compact, authenticated, checksum-validated binary wire frame.
     *
     * @param list<string> $scopes
     */
    public function seal(
        string $senderNodeId,
        string $recipientNodeId,
        string $channel,
        mixed $payload,
        bool $binaryOutput = false,
        ?int $nowTimestampNs = null,
        ?bool $forceCompress = null,
        ?string $codecOverride = null,
        array $scopes = [],
    ): string {
        $packetId = \bin2hex($this->randomizer->getBytes(8));
        $timestampNs = $nowTimestampNs ?? (int) (\microtime(true) * 1_000_000_000);

        $serializedPayload = \json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $payloadChecksum = self::computeChecksum($serializedPayload, $this->checksumAlgo);

        $signatureHex = '';
        $flags = 0;
        if ($this->signingSecretKeyBin !== null) {
            $sigPayload = self::buildSignatureSubject(
                $this->keyId,
                $packetId,
                $senderNodeId,
                $recipientNodeId,
                $channel,
                $timestampNs,
                $payloadChecksum,
                $scopes,
            );
            $signatureHex = \bin2hex(\sodium_crypto_sign_detached($sigPayload, $this->signingSecretKeyBin));
            $flags |= self::FLAG_SIGNED;
        }

        $envelopeData = [
            'id' => $packetId,
            'src' => $senderNodeId,
            'dst' => $recipientNodeId,
            'ch' => $channel,
            'ts' => $timestampNs,
            'chk' => $payloadChecksum,
            'ca' => $this->checksumAlgo,
            'data' => $payload,
        ];
        if ($scopes !== []) {
            $envelopeData['sc'] = $scopes;
        }
        if ($signatureHex !== '') {
            $envelopeData['sig'] = $signatureHex;
        }

        $envelopeJson = \json_encode($envelopeData, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $body = $envelopeJson;
        $appliedCodec = 'none';

        $activeCodec = $codecOverride !== null ? self::normalizeCodec($codecOverride) : $this->compressionCodec;
        $shouldTryCompress = $forceCompress === true
            || ($forceCompress === null && $this->compressEnabled && $activeCodec !== 'none' && \strlen($body) >= $this->compressThresholdBytes);

        if ($shouldTryCompress && $activeCodec !== 'none') {
            $compressed = self::compressData($body, $activeCodec, $this->compressionLevel);
            // The settings of the recipient are not known here, so its ratio is taken as the smaller of ours and the usual one.
            $ratio = \min($this->maxExpansionRatio, self::DEFAULT_EXPANSION_RATIO);
            $isAccepted = \strlen($body) <= self::expansionLimit($compressed, $ratio);
            if ($isAccepted && ($forceCompress === true || \strlen($compressed) < \strlen($body))) {
                $body = $compressed;
                $appliedCodec = $activeCodec;
                $flags |= self::FLAG_COMPRESSED;
            }
        }

        $wireBodyChecksum = self::computeChecksum($body, $this->checksumAlgo);

        $useSodium = \function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt');
        if ($useSodium) {
            $flags |= self::FLAG_SODIUM;
        }

        $headerMeta = \json_encode([
            'v' => self::WIRE_VERSION,
            'kid' => $this->keyId,
            'f' => $flags | ($this->encryptEnabled ? self::FLAG_ENCRYPTED : 0),
            'ts' => $timestampNs,
            'cc' => $appliedCodec,
            'ca' => $this->checksumAlgo,
            'wchk' => $wireBodyChecksum,
        ], \JSON_THROW_ON_ERROR);

        if ($this->encryptEnabled) {
            $flags |= self::FLAG_ENCRYPTED;
            if ($useSodium) {
                $nonce = $this->randomizer->getBytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
                $aad = self::MAGIC . '|' . $headerMeta;
                $cipherText = \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($body, $aad, $nonce, $this->keys()[0]['aead']);
            } else {
                $nonce = $this->randomizer->getBytes(12);
                $tag = '';
                $aad = self::MAGIC . '|' . $headerMeta;
                $encrypted = \openssl_encrypt($body, 'aes-256-gcm', $this->keys()[0]['aead'], \OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
                if ($encrypted === false) {
                    throw new RuntimeException('OpenSSL AES-256-GCM frame encryption failed.');
                }
                $cipherText = $encrypted . $tag;
            }
        } else {
            $nonce = $this->randomizer->getBytes(16);
            $mac = \hash_hmac('sha256', self::MAGIC . '|' . $headerMeta . '|' . $nonce . '|' . $body, $this->keys()[0]['mac'], true);
            $cipherText = $mac . $body;
        }

        $metaLen = \strlen($headerMeta);
        $nonceLen = \strlen($nonce);
        $rawFrame = self::MAGIC
            . \pack('nC', $metaLen, $nonceLen)
            . $headerMeta
            . $nonce
            . $cipherText;

        if (\strlen($rawFrame) > $this->maxFrameBytes) {
            throw new RuntimeException('AtomExchange frame exceeds configured maxFrameBytes limit.');
        }

        return $binaryOutput
            ? $rawFrame
            : \rtrim(\strtr(\base64_encode($rawFrame), '+/', '-_'), '=');
    }

    /**
     * Authenticates, validates wire & payload checksums, verifies Ed25519 sender signatures,
     * checks replay window/nonces, decompresses on the fly, and decodes into an `ExchangePacket`.
     */
    public function open(
        string $wireFrame,
        bool $isBinaryInput = false,
        ?int $nowTimestampNs = null,
        bool $enforceReplayProtection = true,
    ): ExchangePacket {
        $raw = $isBinaryInput
            ? $wireFrame
            : \base64_decode(\strtr($wireFrame, '-_', '+/'), true);

        if (!\is_string($raw) || \strlen($raw) < 16 || \strlen($raw) > $this->maxFrameBytes) {
            throw new RuntimeException('Invalid or oversized AtomExchange wire frame.');
        }

        if (\substr($raw, 0, 4) !== self::MAGIC) {
            throw new RuntimeException('Invalid AtomExchange frame magic header.');
        }

        $unpacked = \unpack('nmetaLen/CnonceLen', \substr($raw, 4, 3));
        if (!\is_array($unpacked)) {
            throw new RuntimeException('Corrupted AtomExchange frame header.');
        }

        $lengths = Settings::of($unpacked);
        $metaLen = $lengths->int('metaLen');
        $nonceLen = $lengths->int('nonceLen');
        $headerOffset = 7;

        if (\strlen($raw) < ($headerOffset + $metaLen + $nonceLen + 1)) {
            throw new RuntimeException('Truncated AtomExchange wire frame.');
        }

        $headerMeta = \substr($raw, $headerOffset, $metaLen);
        $nonce = \substr($raw, $headerOffset + $metaLen, $nonceLen);
        $cipherText = \substr($raw, $headerOffset + $metaLen + $nonceLen);

        $meta = \json_decode($headerMeta, true);
        if (!\is_array($meta) || ($meta['v'] ?? 0) !== self::WIRE_VERSION) {
            throw new RuntimeException('Unsupported AtomExchange frame version.');
        }

        $frameKeyId = Settings::of($meta)->string('kid');
        if (!\hash_equals($this->keyId, $frameKeyId)) {
            throw new RuntimeException("AtomExchange keyId mismatch ('{$frameKeyId}').");
        }

        $flags = Settings::of($meta)->int('f');
        $isEncrypted = ($flags & self::FLAG_ENCRYPTED) !== 0;
        if ($this->encryptEnabled && !$isEncrypted) {
            throw new RuntimeException('Unencrypted frame rejected because encryption is mandatory.');
        }

        if ($isEncrypted) {
            $aad = self::MAGIC . '|' . $headerMeta;
            if (($flags & self::FLAG_SODIUM) !== 0) {
                $plain = $this->firstOpened(static fn(array $keys): string|false => \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipherText, $aad, $nonce, $keys['aead']));
                if ($plain === false) {
                    throw new RuntimeException('AtomExchange AEAD authentication failed.');
                }
            } else {
                if (\strlen($cipherText) < 16) {
                    throw new RuntimeException('Truncated AES-GCM tag in AtomExchange frame.');
                }
                $tag = \substr($cipherText, -16);
                $encBody = \substr($cipherText, 0, -16);
                $plain = $this->firstOpened(static fn(array $keys): string|false => \openssl_decrypt($encBody, 'aes-256-gcm', $keys['aead'], \OPENSSL_RAW_DATA, $nonce, $tag, $aad));
                if ($plain === false) {
                    throw new RuntimeException('AtomExchange AES-GCM authentication failed.');
                }
            }
        } else {
            if (\strlen($cipherText) < 32) {
                throw new RuntimeException('Truncated HMAC in AtomExchange frame.');
            }
            $providedMac = \substr($cipherText, 0, 32);
            $plain = \substr($cipherText, 32);
            $signed = self::MAGIC . '|' . $headerMeta . '|' . $nonce . '|' . $plain;
            if (!\array_any($this->keys(), static fn(array $keys): bool => \hash_equals(\hash_hmac('sha256', $signed, $keys['mac'], true), $providedMac))) {
                throw new RuntimeException('AtomExchange frame HMAC verification failed.');
            }
        }

        $frameChecksumAlgo = isset($meta['ca']) && \is_string($meta['ca'])
            ? self::normalizeChecksumAlgo($meta['ca'])
            : $this->checksumAlgo;

        // 1. Validate wire-body checksum BEFORE decompression!
        if (isset($meta['wchk']) && \is_string($meta['wchk']) && $meta['wchk'] !== '') {
            if (!self::verifyChecksum($plain, $meta['wchk'], $frameChecksumAlgo)) {
                throw new RuntimeException('AtomExchange wire body checksum validation failed.');
            }
        }

        $isCompressed = ($flags & self::FLAG_COMPRESSED) !== 0;
        $codecUsed = 'none';
        if ($isCompressed) {
            $codecUsed = isset($meta['cc']) && \is_string($meta['cc']) && $meta['cc'] !== 'none'
                ? self::normalizeCodec($meta['cc'])
                : 'deflate';
            $plain = self::decompressData($plain, $codecUsed, $this->maxFrameBytes, $this->maxExpansionRatio);
        }

        $decoded = \json_decode($plain, true);
        if (!\is_array($decoded) || !self::hasValues($decoded, ['id', 'src', 'dst', 'ch', 'ts'])) {
            throw new RuntimeException('Malformed AtomExchange inner envelope.');
        }

        $payloadData = $decoded['data'] ?? null;
        $innerAlgo = isset($decoded['ca']) && \is_string($decoded['ca'])
            ? self::normalizeChecksumAlgo($decoded['ca'])
            : $frameChecksumAlgo;

        $serializedPayload = \json_encode($payloadData, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $computedPayloadChecksum = self::computeChecksum($serializedPayload, $innerAlgo);

        // 2. Validate inner payload checksum after decompression!
        if (isset($decoded['chk']) && \is_string($decoded['chk']) && $decoded['chk'] !== '') {
            if (!\hash_equals($decoded['chk'], $computedPayloadChecksum)) {
                throw new RuntimeException('AtomExchange inner payload checksum validation failed.');
            }
        }

        $envelope = Settings::of($decoded);
        $senderNode = $envelope->string('src');
        $recipientNode = $envelope->string('dst');
        $channelName = $envelope->string('ch');
        $timestampNs = $envelope->int('ts');
        $packetId = $envelope->string('id');
        $rawScopes = isset($decoded['sc']) && \is_array($decoded['sc']) ? $decoded['sc'] : [];
        $scopes = [];
        foreach ($rawScopes as $sc) {
            if (\is_string($sc) && $sc !== '') {
                $scopes[] = $sc;
            }
        }

        // 3. Verify asymmetric Ed25519 sender authenticity signature when present or required!
        $signatureHex = isset($decoded['sig']) && \is_string($decoded['sig']) ? $decoded['sig'] : '';
        $peerPubKey = $this->trustedPeerSignKeys[$senderNode] ?? null;
        $signatureVerified = false;

        if ($this->requireSignature && ($signatureHex === '' || $peerPubKey === null)) {
            throw new RuntimeException("AtomExchange frame rejected: Ed25519 signature required for sender '{$senderNode}'.");
        }

        if ($peerPubKey !== null) {
            if ($signatureHex === '') {
                throw new RuntimeException("AtomExchange frame rejected: missing Ed25519 signature from registered peer '{$senderNode}'.");
            }
            $sigBin = \hex2bin($signatureHex);
            if ($sigBin === false || \strlen($sigBin) !== \SODIUM_CRYPTO_SIGN_BYTES) {
                throw new RuntimeException('Malformed Ed25519 signature in AtomExchange envelope.');
            }
            $subject = self::buildSignatureSubject(
                $frameKeyId,
                $packetId,
                $senderNode,
                $recipientNode,
                $channelName,
                $timestampNs,
                $computedPayloadChecksum,
                $scopes,
            );
            if (!\sodium_crypto_sign_verify_detached($sigBin, $subject, $peerPubKey)) {
                throw new RuntimeException("AtomExchange Ed25519 authenticity verification failed for peer '{$senderNode}'.");
            }
            $signatureVerified = true;
        }

        if ($enforceReplayProtection) {
            $nowNs = $nowTimestampNs ?? (int) (\microtime(true) * 1_000_000_000);
            $windowNs = ($this->replayWindow->seconds * 1_000_000_000) + $this->replayWindow->nanoseconds;
            if (\abs($nowNs - $timestampNs) > $windowNs) {
                throw new RuntimeException('AtomExchange frame rejected: timestamp outside allowed replay window.');
            }

            // One frame may be meant for several nodes that share this server, so the node is a part of the identifier.
            if (!$this->replayGuard->accept($this->replayScope . '|' . \bin2hex($nonce) . ':' . $packetId, (int) $this->replayWindow->seconds + 1)) {
                throw new RuntimeException('AtomExchange frame rejected: duplicate replay nonce detected.');
            }
        }

        return new ExchangePacket(
            packetId: $packetId,
            senderNodeId: $senderNode,
            recipientNodeId: $recipientNode,
            channel: $channelName,
            payload: $payloadData,
            timestampNs: $timestampNs,
            keyId: $frameKeyId,
            encrypted: $isEncrypted,
            compressed: $isCompressed,
            checksum: $computedPayloadChecksum,
            checksumAlgo: $innerAlgo,
            compressionCodec: $codecUsed,
            signatureVerified: $signatureVerified,
            scopes: $scopes,
        );
    }

    /**
     * Issues a compact, authenticated, time-bounded authorization token for peer-to-peer HTTP/SSE/ATPI calls.
     *
     * @param list<string> $scopes
     */
    public function issueAuthToken(
        string $issuerNodeId,
        string $targetNodeId,
        array $scopes = ['*'],
        ?Duration $ttl = null,
        ?int $nowUnix = null,
    ): string {
        $now = $nowUnix ?? \time();
        $exp = $now + ($ttl ?? Duration::fromSeconds(300))->seconds;
        $claims = [
            'iss' => $issuerNodeId,
            'aud' => $targetNodeId,
            'kid' => $this->keyId,
            'iat' => $now,
            'exp' => $exp,
            'jti' => \bin2hex($this->randomizer->getBytes(8)),
            'scopes' => $scopes,
        ];

        $body = \rtrim(\strtr(\base64_encode(\json_encode($claims, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $mac = \rtrim(\strtr(\base64_encode(\hash_hmac('sha256', 'ATMXTOK1.' . $body, $this->keys()[0]['token'], true)), '+/', '-_'), '=');

        return 'ATMXTOK1.' . $body . '.' . $mac;
    }

    /**
     * Verifies a peer authorization token, checking HMAC authenticity, expiration, target audience, and required scope.
     *
     * @return array<string, mixed>
     */
    public function verifyAuthToken(
        string $token,
        ?string $expectedTargetNodeId = null,
        ?string $requiredScope = null,
        ?int $nowUnix = null,
    ): array {
        $parts = \explode('.', \trim($token));
        if (\count($parts) !== 3 || $parts[0] !== 'ATMXTOK1') {
            throw new RuntimeException('Invalid AtomExchange authorization token format.');
        }

        $isSigned = \array_any($this->keys(), static fn(array $keys): bool => \hash_equals(
            \rtrim(\strtr(\base64_encode(\hash_hmac('sha256', 'ATMXTOK1.' . $parts[1], $keys['token'], true)), '+/', '-_'), '='),
            $parts[2],
        ));
        if (!$isSigned) {
            throw new RuntimeException('AtomExchange authorization token signature verification failed.');
        }

        $json = \base64_decode(\strtr($parts[1], '-_', '+/'), true);
        $claims = \is_string($json) ? \json_decode($json, true) : null;
        if (!\is_array($claims) || !self::hasValues($claims, ['iss', 'aud', 'exp'])) {
            throw new RuntimeException('Malformed AtomExchange authorization token claims.');
        }
        $read = Settings::of($claims);

        $now = $nowUnix ?? \time();
        if ($read->int('exp') < $now) {
            throw new RuntimeException('AtomExchange authorization token has expired.');
        }

        if ($expectedTargetNodeId !== null && $claims['aud'] !== '*' && !\hash_equals($expectedTargetNodeId, $read->string('aud'))) {
            throw new RuntimeException('AtomExchange authorization token audience mismatch.');
        }

        if ($requiredScope !== null && $requiredScope !== '') {
            $granted = \is_array($claims['scopes'] ?? null) ? $claims['scopes'] : [];
            $allowed = \array_any(
                $granted,
                static fn(mixed $s): bool => $s === '*' || $s === $requiredScope,
            );
            if (!$allowed) {
                throw new RuntimeException("AtomExchange token lacks required authorization scope '{$requiredScope}'.");
            }
        }

        return $read->all();
    }

    /**
     * Tells whether every field is there and is a single value.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $names
     */
    private static function hasValues(array $data, array $names): bool
    {
        return \array_all($names, static fn(string $name): bool => \is_scalar($data[$name] ?? null));
    }

    /**
     * @param Closure(array{aead: string, mac: string, token: string}): (string|false) $open
     */
    private function firstOpened(Closure $open): string|false
    {
        foreach ($this->keys() as $keys) {
            $plain = $open($keys);
            if ($plain !== false) {
                return $plain;
            }
        }

        return false;
    }

    private static function normalizeCodec(string $codec): string
    {
        $clean = \strtolower(\trim($codec));
        return \in_array($clean, ['deflate', 'gzip', 'zlib', 'none'], true) ? $clean : 'deflate';
    }

    private static function normalizeChecksumAlgo(string $algo): string
    {
        $clean = \strtolower(\trim($algo));
        if (\in_array($clean, ['sha256', 'xxh128', 'crc32c', 'xxh3'], true) && \in_array($clean, \hash_algos(), true)) {
            return $clean;
        }

        return 'sha256';
    }

    /**
     * @param list<string> $scopes
     */
    private static function buildSignatureSubject(
        string $keyId,
        string $packetId,
        string $senderNodeId,
        string $recipientNodeId,
        string $channel,
        int $timestampNs,
        string $payloadChecksum,
        array $scopes,
    ): string {
        return \implode('|', [
            self::MAGIC,
            $keyId,
            $packetId,
            $senderNodeId,
            $recipientNodeId,
            $channel,
            (string) $timestampNs,
            $payloadChecksum,
            \implode(',', $scopes),
        ]);
    }
}
