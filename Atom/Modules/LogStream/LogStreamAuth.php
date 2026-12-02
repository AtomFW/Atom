<?php

declare(strict_types=1);

namespace Atom\Modules\LogStream;

use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use InvalidArgumentException;
use Random\Engine\Secure;
use Random\Randomizer;
use RuntimeException;
use SensitiveParameter;
use Time\Duration;

/**
 * Cryptographic request verifier & optional AEAD response sealer for the strictly read-only `LogStream` module.
 *
 * Supports:
 * - Asymmetric Ed25519 detached signatures (`X-Atom-Log-Signature` verified against `publicKey`)
 * - Symmetric HKDF-SHA256 HMAC signatures (`X-Atom-Log-Signature` verified against `cryptoKey`)
 * - Anti-replay timestamp window (`\Time\Duration`) + bounded FIFO nonce tracking
 * - Optional XChaCha20-Poly1305 / AES-256-GCM response payload encryption + SHA-256 checksum
 */
final class LogStreamAuth
{
    public const string HEADER_KEY_ID = 'X-Atom-Log-Key-Id';
    public const string HEADER_TIMESTAMP = 'X-Atom-Log-Timestamp';
    public const string HEADER_NONCE = 'X-Atom-Log-Nonce';
    public const string HEADER_SIGNATURE = 'X-Atom-Log-Signature';
    public const string HEADER_CHECKSUM = 'X-Atom-Log-Checksum';
    public const string HEADER_ENCRYPTED = 'X-Atom-Log-Encrypted';

    private string $authMode;
    private string $keyId;
    private string $ed25519PublicKeyHex;
    private string $hmacSigningKey;
    private string $aeadEncryptionKey;
    private bool $hasHmacKey;
    private Duration $replayWindow;
    private int $maxSeenNonces;
    private Randomizer $randomizer;

    /**
     * Bounded anti-replay nonce map (`nonceKey => unixTimestamp`).
     *
     * @var array<string, int>
     */
    private array $seenNonces = [];

    public function __construct(
        string $authMode = 'auto',
        string $keyId = 'atom-log-k1',
        string $publicKeyHex = '',
        #[SensitiveParameter]
        string $cryptoKey = '',
        ?Duration $replayWindow = null,
        int $maxSeenNonces = 4096,
    ) {
        $normalizedMode = \strtolower(\trim($authMode));
        $this->authMode = \in_array($normalizedMode, ['auto', 'ed25519', 'hmac'], true) ? $normalizedMode : 'auto';
        $this->keyId = \trim($keyId) !== '' ? \trim($keyId) : 'atom-log-k1';
        $this->ed25519PublicKeyHex = \strtolower(\trim($publicKeyHex));
        $trimmedCrypto = \trim($cryptoKey);
        $this->hasHmacKey = $trimmedCrypto !== '';
        $seed = $this->hasHmacKey ? $trimmedCrypto : 'unconfigured-logstream-key';
        $this->hmacSigningKey = \hash_hkdf('sha256', $seed, 32, 'atom-logstream-auth|' . $this->keyId);
        $this->aeadEncryptionKey = \hash_hkdf('sha256', $seed, 32, 'atom-logstream-aead|' . $this->keyId);
        $this->replayWindow = $replayWindow ?? Duration::fromSeconds(60);
        $this->maxSeenNonces = \clamp($maxSeenNonces, 64, 65_536);
        $this->randomizer = new Randomizer(new Secure());
    }

    /**
     * Generates a fresh Ed25519 signing keypair (hex-encoded) for read-only log collector authentication.
     *
     * @return array{publicKey: string, secretKey: string}
     */
    public static function generateEd25519KeyPair(): array
    {
        $pair = \sodium_crypto_sign_keypair();
        return [
            'publicKey' => \bin2hex(\sodium_crypto_sign_publickey($pair)),
            'secretKey' => \bin2hex(\sodium_crypto_sign_secretkey($pair)),
        ];
    }

    /**
     * Generates a cryptographically secure 256-bit hex secret key for HMAC authorization & AEAD response encryption.
     */
    public static function generateCryptoKey(): string
    {
        return \bin2hex((new Randomizer(new Secure()))->getBytes(32));
    }

    public function isConfigured(): bool
    {
        return match ($this->authMode) {
            'ed25519' => $this->ed25519PublicKeyHex !== '',
            'hmac' => $this->hasHmacKey,
            default => $this->ed25519PublicKeyHex !== '' || $this->hasHmacKey,
        };
    }

    public function canEncryptResponses(): bool
    {
        return $this->hasHmacKey;
    }

    public function getKeyId(): string
    {
        return $this->keyId;
    }

    /**
     * Builds signed HTTP headers using an Ed25519 secret key for a read-only GET request.
     *
     * @return array<string, string>
     */
    public static function createSignedHeadersEd25519(
        string $method,
        string $path,
        string $queryString,
        #[SensitiveParameter]
        string $secretKeyHex,
        string $keyId = 'atom-log-k1',
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        $sk = \hex2bin(\trim($secretKeyHex));
        if ($sk === false || \strlen($sk) !== \SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Invalid Ed25519 secret key hex length.');
        }

        $ts = (string) ($timestamp ?? \time());
        $nonceVal = $nonce ?? \bin2hex((new Randomizer(new Secure()))->getBytes(12));
        $canonical = self::buildCanonicalString($method, $path, $queryString, $keyId, $ts, $nonceVal);
        $sigHex = \bin2hex(\sodium_crypto_sign_detached($canonical, $sk));

        return [
            self::HEADER_KEY_ID => $keyId,
            self::HEADER_TIMESTAMP => $ts,
            self::HEADER_NONCE => $nonceVal,
            self::HEADER_SIGNATURE => 'ed25519:' . $sigHex,
        ];
    }

    /**
     * Builds signed HTTP headers using a shared symmetric cryptographic key (HKDF + HMAC-SHA256).
     *
     * @return array<string, string>
     */
    public static function createSignedHeadersHmac(
        string $method,
        string $path,
        string $queryString,
        #[SensitiveParameter]
        string $cryptoKey,
        string $keyId = 'atom-log-k1',
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        if (\trim($cryptoKey) === '') {
            throw new InvalidArgumentException('LogStream cryptoKey must not be empty.');
        }

        $ts = (string) ($timestamp ?? \time());
        $nonceVal = $nonce ?? \bin2hex((new Randomizer(new Secure()))->getBytes(12));
        $derived = \hash_hkdf('sha256', \trim($cryptoKey), 32, 'atom-logstream-auth|' . $keyId);
        $canonical = self::buildCanonicalString($method, $path, $queryString, $keyId, $ts, $nonceVal);
        $sigHex = \hash_hmac('sha256', $canonical, $derived);

        return [
            self::HEADER_KEY_ID => $keyId,
            self::HEADER_TIMESTAMP => $ts,
            self::HEADER_NONCE => $nonceVal,
            self::HEADER_SIGNATURE => 'hmac:' . $sigHex,
        ];
    }

    /**
     * Verifies a read-only `Request` (rejecting non-GET/HEAD methods, unconfigured keys, keyId mismatches,
     * expired timestamps, replayed nonces, and invalid Ed25519/HMAC signatures).
     */
    public function assertAuthorizedReadRequest(Request $request, ?int $nowUnix = null): void
    {
        $method = \strtoupper($request->getMethod());
        if ($method !== 'GET' && $method !== 'HEAD') {
            throw new ForbiddenException('LogStream module is strictly read-only; write/mutation HTTP methods are forbidden.');
        }

        if (!$this->isConfigured()) {
            throw new ForbiddenException('LogStream cryptographic authorization key is not configured.');
        }

        $providedKeyId = \trim((string) ($request->getHeader(self::HEADER_KEY_ID) ?? ''));
        $timestampStr = \trim((string) ($request->getHeader(self::HEADER_TIMESTAMP) ?? ''));
        $nonce = \trim((string) ($request->getHeader(self::HEADER_NONCE) ?? ''));
        $signatureHeader = \trim((string) ($request->getHeader(self::HEADER_SIGNATURE) ?? ''));

        if ($providedKeyId === '' || $timestampStr === '' || $nonce === '' || $signatureHeader === '') {
            throw new ForbiddenException('Missing required LogStream cryptographic authorization headers.');
        }

        if (!\hash_equals($this->keyId, $providedKeyId)) {
            throw new ForbiddenException('Invalid LogStream key identifier.');
        }

        if (!\ctype_digit($timestampStr) || \strlen($nonce) < 8 || \strlen($nonce) > 128) {
            throw new ForbiddenException('Malformed LogStream timestamp or nonce.');
        }

        $ts = (int) $timestampStr;
        $now = $nowUnix ?? \time();
        if (\abs($now - $ts) > $this->replayWindow->seconds) {
            throw new ForbiddenException('LogStream request signature timestamp expired outside allowed replay window.');
        }

        $nonceKey = $providedKeyId . ':' . $nonce;
        if (isset($this->seenNonces[$nonceKey])) {
            throw new ForbiddenException('Duplicate LogStream request nonce rejected (replay protection).');
        }

        $path = $request->getUrl();
        $serverParams = $request->getServerParams();
        $rawQuery = (string) ($serverParams['QUERY_STRING'] ?? '');
        if ($rawQuery === '' && $request->getQueryParams() !== []) {
            $params = $request->getQueryParams();
            \ksort($params);
            $rawQuery = \http_build_query($params, '', '&', \PHP_QUERY_RFC3986);
        }

        $canonical = self::buildCanonicalString($method, $path, $rawQuery, $providedKeyId, $timestampStr, $nonce);

        if (!$this->verifySignature($canonical, $signatureHeader)) {
            throw new ForbiddenException('LogStream cryptographic signature verification failed.');
        }

        if (\count($this->seenNonces) >= $this->maxSeenNonces) {
            $oldest = \array_key_first($this->seenNonces);
            if (\is_string($oldest)) {
                unset($this->seenNonces[$oldest]);
            }
        }
        $this->seenNonces[$nonceKey] = $ts;
    }

    /**
     * Encrypts an outgoing read-only log payload using AEAD (XChaCha20-Poly1305 IETF or AES-256-GCM)
     * and binds the plaintext SHA-256 checksum inside Additional Authenticated Data (AAD).
     *
     * @return array{payload: string, checksum: string}
     */
    public function sealResponsePayload(string $plainBody): array
    {
        if (!$this->hasHmacKey) {
            throw new RuntimeException('Cannot encrypt LogStream response without a configured cryptoKey.');
        }

        $checksum = \hash('sha256', $plainBody);
        $aad = 'ATMLOG1|' . $this->keyId . '|' . $checksum;

        if (\function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            $nonce = $this->randomizer->getBytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $cipher = \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plainBody, $aad, $nonce, $this->aeadEncryptionKey);
            $envelope = 'ATMLOG1:xchacha20:' . \base64_encode($nonce . $cipher);
        } else {
            $nonce = $this->randomizer->getBytes(12);
            $tag = '';
            $enc = \openssl_encrypt($plainBody, 'aes-256-gcm', $this->aeadEncryptionKey, \OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
            if ($enc === false) {
                throw new RuntimeException('LogStream AES-256-GCM encryption failed.');
            }
            $envelope = 'ATMLOG1:aes256gcm:' . \base64_encode($nonce . $tag . $enc);
        }

        return [
            'payload' => $envelope,
            'checksum' => $checksum,
        ];
    }

    /**
     * Decrypts and checksum-verifies an AEAD-encrypted LogStream response payload on the collector side.
     */
    public static function openResponsePayload(
        string $sealedEnvelope,
        string $expectedChecksum,
        #[SensitiveParameter]
        string $cryptoKey,
        string $keyId = 'atom-log-k1',
    ): string {
        $parts = \explode(':', \trim($sealedEnvelope), 3);
        if (\count($parts) !== 3 || $parts[0] !== 'ATMLOG1') {
            throw new RuntimeException('Invalid LogStream encrypted envelope header.');
        }

        $cipherName = $parts[1];
        $raw = \base64_decode($parts[2], true);
        if (!\is_string($raw)) {
            throw new RuntimeException('Malformed base64 payload in LogStream envelope.');
        }

        $key = \hash_hkdf('sha256', \trim($cryptoKey), 32, 'atom-logstream-aead|' . $keyId);
        $aad = 'ATMLOG1|' . $keyId . '|' . $expectedChecksum;

        if ($cipherName === 'xchacha20') {
            $nonceLen = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
            if (\strlen($raw) <= $nonceLen) {
                throw new RuntimeException('Truncated XChaCha20 LogStream payload.');
            }
            $nonce = \substr($raw, 0, $nonceLen);
            $cipher = \substr($raw, $nonceLen);
            $plain = \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, $aad, $nonce, $key);
            if ($plain === false) {
                throw new RuntimeException('LogStream XChaCha20-Poly1305 authentication failed.');
            }
        } elseif ($cipherName === 'aes256gcm') {
            if (\strlen($raw) <= 28) {
                throw new RuntimeException('Truncated AES-256-GCM LogStream payload.');
            }
            $nonce = \substr($raw, 0, 12);
            $tag = \substr($raw, 12, 16);
            $cipher = \substr($raw, 28);
            $plain = \openssl_decrypt($cipher, 'aes-256-gcm', $key, \OPENSSL_RAW_DATA, $nonce, $tag, $aad);
            if ($plain === false) {
                throw new RuntimeException('LogStream AES-256-GCM authentication failed.');
            }
        } else {
            throw new RuntimeException("Unsupported LogStream cipher '{$cipherName}'.");
        }

        $actualChecksum = \hash('sha256', $plain);
        if (!\hash_equals($expectedChecksum, $actualChecksum)) {
            throw new RuntimeException('LogStream payload SHA-256 checksum mismatch.');
        }

        return $plain;
    }

    private function verifySignature(string $canonical, string $signatureHeader): bool
    {
        $scheme = '';
        $hexSig = $signatureHeader;
        if (\str_contains($signatureHeader, ':')) {
            [$scheme, $hexSig] = \explode(':', $signatureHeader, 2);
            $scheme = \strtolower(\trim($scheme));
            $hexSig = \trim($hexSig);
        }

        if ($this->authMode === 'ed25519' || ($this->authMode === 'auto' && ($scheme === 'ed25519' || ($scheme === '' && $this->ed25519PublicKeyHex !== '')))) {
            if ($this->ed25519PublicKeyHex === '') {
                return false;
            }
            $pk = \hex2bin($this->ed25519PublicKeyHex);
            $sig = \hex2bin($hexSig);
            if ($pk === false || $sig === false || \strlen($pk) !== \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || \strlen($sig) !== \SODIUM_CRYPTO_SIGN_BYTES) {
                return false;
            }

            return \sodium_crypto_sign_verify_detached($sig, $canonical, $pk);
        }

        if ($this->authMode === 'hmac' || ($this->authMode === 'auto' && $this->hasHmacKey)) {
            if (!$this->hasHmacKey || \strlen($hexSig) !== 64) {
                return false;
            }
            $expected = \hash_hmac('sha256', $canonical, $this->hmacSigningKey);
            return \hash_equals($expected, \strtolower($hexSig));
        }

        return false;
    }

    private static function buildCanonicalString(
        string $method,
        string $path,
        string $query,
        string $keyId,
        string $timestamp,
        string $nonce,
    ): string {
        $cleanPath = '/' . \ltrim(\trim($path), '/');
        return \implode('|', [
            \strtoupper(\trim($method)),
            $cleanPath,
            \trim($query),
            $keyId,
            $timestamp,
            $nonce,
        ]);
    }
}
