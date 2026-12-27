<?php

declare(strict_types=1);

namespace Atom\Modules\Updater;

use Atom\Config\Settings;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\Security\AddressRule;
use Atom\Security\ReplayGuard;
use InvalidArgumentException;
use Random\Engine\Secure;
use Random\Randomizer;
use RuntimeException;
use SensitiveParameter;
use Time\Duration;

/**
 * Stateless streaming AEAD backup encryptor (XChaCha20-Poly1305 secretstream / AES-256-GCM fallback)
 * and HMAC-SHA256 request authenticator for external updater integrations.
 */
final class UpdaterCrypto
{
    public const string MAGIC = 'ATMUPD1';
    public const string HEADER_KEY_ID = 'X-Atom-Updater-Key-Id';
    public const string HEADER_TIMESTAMP = 'X-Atom-Updater-Timestamp';
    public const string HEADER_NONCE = 'X-Atom-Updater-Nonce';
    public const string HEADER_BODY_HASH = 'X-Atom-Updater-Body-Sha256';
    public const string HEADER_SIGNATURE = 'X-Atom-Updater-Signature';

    private string $keyId;
    private bool $hasKey;
    private string $aeadKey;
    private string $hmacKey;
    private Duration $replayWindow;
    private ReplayGuard $replayGuard;
    private Randomizer $randomizer;

    /** @var list<string> */
    private array $allowedIpRules;

    /**
     * @param list<string>|string $allowedIps
     */
    public function __construct(
        #[SensitiveParameter]
        string $secretKey = '',
        string $keyId = 'atom-upd-k1',
        ?Duration $replayWindow = null,
        array|string $allowedIps = '',
        int $maxSeenNonces = 2048,
        ?ReplayGuard $replayGuard = null,
    ) {
        $trimmedKey = \trim($secretKey);
        $this->keyId = \trim($keyId) !== '' ? \trim($keyId) : 'atom-upd-k1';
        $this->hasKey = $trimmedKey !== '';
        $seed = $this->hasKey ? $trimmedKey : 'unconfigured-updater-secret-seed';
        $this->aeadKey = \hash_hkdf('sha256', $seed, 32, 'atom-updater-aead|' . $this->keyId);
        $this->hmacKey = \hash_hkdf('sha256', $seed, 32, 'atom-updater-hmac|' . $this->keyId);
        $this->replayWindow = $replayWindow ?? Duration::fromSeconds(60);
        $this->replayGuard = $replayGuard ?? new ReplayGuard(maxInMemory: \clamp($maxSeenNonces, 64, 16_384));
        $this->randomizer = new Randomizer(new Secure());

        if (\is_string($allowedIps)) {
            $parts = \array_map(\trim(...), \explode(',', $allowedIps));
            $this->allowedIpRules = \array_values(\array_filter($parts, static fn(string $v): bool => $v !== ''));
        } else {
            $this->allowedIpRules = \array_values(\array_filter(
                \array_map(\strval(...), $allowedIps),
                static fn(string $v): bool => \trim($v) !== '',
            ));
        }
    }

    /**
     * Generates a cryptographically secure 256-bit hex secret key for `UPDATER_SECRET_KEY`.
     */
    public static function generateSecretKey(): string
    {
        return \bin2hex((new Randomizer(new Secure()))->getBytes(32));
    }

    public function isConfigured(): bool
    {
        return $this->hasKey;
    }

    public function getKeyId(): string
    {
        return $this->keyId;
    }

    /**
     * Encrypts a backup archive file using `O(1)` memory streaming AEAD (`xchacha20-secretstream` or `aes-256-gcm`).
     *
     * @return array{cipher: string, plaintextSha256: string, encryptedSha256: string, sizeBytes: int}
     */
    public function encryptFile(string $sourcePath, string $targetPath, int $chunkBytes = 65_536): array
    {
        if (!$this->hasKey) {
            throw new RuntimeException('Updater secretKey must be configured before encrypting backup archives.');
        }

        if (!\is_file($sourcePath)) {
            throw new RuntimeException("Source archive to encrypt does not exist: {$sourcePath}");
        }

        $safeChunk = \clamp($chunkBytes, 4096, 4_194_304);
        $plainSha = \hash_file('sha256', $sourcePath);
        if ($plainSha === false) {
            throw new RuntimeException("Unable to compute SHA-256 checksum for: {$sourcePath}");
        }

        $useSodium = \function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push');
        $cipherName = $useSodium ? 'xchacha20-poly1305-stream' : 'aes-256-gcm-stream';
        $headerLine = \implode('|', [self::MAGIC, $cipherName, $this->keyId, (string) $safeChunk, $plainSha]);

        $in = \fopen($sourcePath, 'rb');
        if (!\is_resource($in)) {
            throw new RuntimeException("Failed to open archive for reading: {$sourcePath}");
        }

        $out = \fopen($targetPath, 'wb');
        if (!\is_resource($out)) {
            \fclose($in);
            throw new RuntimeException("Failed to open encrypted target file for writing: {$targetPath}");
        }

        $flushOk = true;
        $closeOutOk = true;

        try {
            $this->writeExact($out, $headerLine . "\n");

            if ($useSodium) {
                [$state, $streamHeader] = \sodium_crypto_secretstream_xchacha20poly1305_init_push($this->aeadKey);
                if (!\is_string($state) || !\is_string($streamHeader)) {
                    throw new RuntimeException('Failed starting the encryption of the archive.');
                }
                $this->writeExact($out, $streamHeader);

                $chunkIndex = 0;
                $nextChunk = \fread($in, $safeChunk);
                if ($nextChunk === false) {
                    throw new RuntimeException('Failed reading source file during encryption.');
                }

                while (true) {
                    $peek = \fread($in, $safeChunk);
                    if ($peek === false) {
                        throw new RuntimeException('Failed reading source file stream.');
                    }

                    $isFinal = ($peek === '');
                    $tag = $isFinal
                        ? \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                        : \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                    $aad = $chunkIndex === 0 ? $headerLine : '';
                    $frame = \sodium_crypto_secretstream_xchacha20poly1305_push($state, $nextChunk, $aad, $tag);
                    $this->writeExact($out, \pack('N', \strlen($frame)) . $frame);
                    $chunkIndex++;

                    if ($isFinal) {
                        break;
                    }

                    $nextChunk = $peek;
                }
            } else {
                $chunkIndex = 0;
                $nextChunk = \fread($in, $safeChunk);
                if ($nextChunk === false) {
                    throw new RuntimeException('Failed reading source file during AES-GCM encryption.');
                }

                while (true) {
                    $peek = \fread($in, $safeChunk);
                    if ($peek === false) {
                        throw new RuntimeException('Failed reading source file stream.');
                    }

                    $isFinal = ($peek === '');
                    $iv = $this->randomizer->getBytes(12);
                    $gcmTag = '';
                    $aad = $headerLine . '|' . $chunkIndex . '|' . ($isFinal ? '1' : '0');
                    $cipherChunk = \openssl_encrypt(
                        $nextChunk,
                        'aes-256-gcm',
                        $this->aeadKey,
                        \OPENSSL_RAW_DATA,
                        $iv,
                        $gcmTag,
                        $aad,
                        16,
                    );
                    if ($cipherChunk === false) {
                        throw new RuntimeException('AES-256-GCM chunk encryption failed.');
                    }

                    $this->writeExact($out, \pack('NC', \strlen($cipherChunk), $isFinal ? 1 : 0) . $iv . $gcmTag . $cipherChunk);
                    $chunkIndex++;

                    if ($isFinal) {
                        break;
                    }

                    $nextChunk = $peek;
                }
            }

            $flushOk = \fflush($out);
        } finally {
            \fclose($in);
            $closeOutOk = \fclose($out);
        }

        if (!$flushOk || !$closeOutOk || !\is_file($targetPath)) {
            throw new RuntimeException("Failed flushing encrypted backup archive to disk: {$targetPath}");
        }

        $encSha = \hash_file('sha256', $targetPath);
        $size = \filesize($targetPath);
        if ($encSha === false || $size === false) {
            throw new RuntimeException("Failed inspecting encrypted archive: {$targetPath}");
        }

        return [
            'cipher' => $cipherName,
            'plaintextSha256' => $plainSha,
            'encryptedSha256' => $encSha,
            'sizeBytes' => $size,
        ];
    }

    /**
     * Decrypts and authenticates an encrypted backup archive into `$targetPath` in `O(1)` memory.
     *
     * @return string Verified SHA-256 checksum of the decrypted plaintext archive
     */
    public function decryptFile(
        string $encryptedPath,
        string $targetPath,
        ?string $expectedPlaintextSha256 = null,
    ): string {
        if (!$this->hasKey) {
            throw new RuntimeException('Updater secretKey must be configured before decrypting backup archives.');
        }

        if (!\is_file($encryptedPath)) {
            throw new RuntimeException("Encrypted archive not found: {$encryptedPath}");
        }

        $in = \fopen($encryptedPath, 'rb');
        if (!\is_resource($in)) {
            throw new RuntimeException("Failed to open encrypted archive: {$encryptedPath}");
        }

        $out = \fopen($targetPath, 'wb');
        if (!\is_resource($out)) {
            \fclose($in);
            throw new RuntimeException("Failed to open target file for decryption: {$targetPath}");
        }

        $hashCtx = \hash_init('sha256');
        $flushOk = true;
        $closeOutOk = true;
        $headerPlainSha = '';

        try {
            $rawHeaderLine = \fgets($in, 1024);
            if ($rawHeaderLine === false) {
                throw new RuntimeException('Invalid or empty encrypted archive header.');
            }

            $headerLine = \rtrim($rawHeaderLine, "\r\n");
            $parts = \explode('|', $headerLine);
            if (\count($parts) !== 5 || $parts[0] !== self::MAGIC) {
                throw new RuntimeException('Unrecognized encrypted backup archive format.');
            }

            [, $cipherName, $fileKeyId, , $headerPlainSha] = $parts;
            if (!\hash_equals($this->keyId, $fileKeyId)) {
                throw new RuntimeException("Encrypted archive keyId mismatch (expected '{$this->keyId}', got '{$fileKeyId}').");
            }

            if ($cipherName === 'xchacha20-poly1305-stream') {
                if (!\function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_pull')) {
                    throw new RuntimeException('ext-sodium is required to decrypt xchacha20-poly1305-stream archives.');
                }

                $streamHeader = $this->readExact($in, \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
                $state = \sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $this->aeadKey);
                $chunkIndex = 0;
                $sawFinalTag = false;

                while (true) {
                    $lenBytes = \fread($in, 4);
                    if ($lenBytes === '' || $lenBytes === false) {
                        break;
                    }
                    if (\strlen($lenBytes) !== 4) {
                        throw new RuntimeException('Truncated frame length in encrypted archive.');
                    }

                    $unpacked = \unpack('Nlen', $lenBytes);
                    $frameLen = Settings::of($unpacked)->int('len');
                    if ($frameLen <= 0 || $frameLen > 8_388_608) {
                        throw new RuntimeException('Invalid frame length in encrypted archive.');
                    }

                    $frame = $this->readExact($in, $frameLen);
                    $aad = $chunkIndex === 0 ? $headerLine : '';
                    $pulled = \sodium_crypto_secretstream_xchacha20poly1305_pull($state, $frame, $aad);
                    if ($pulled === false) {
                        throw new RuntimeException('Encrypted backup archive AEAD authentication failed.');
                    }

                    [$plainChunk, $tag] = $pulled;
                    if (!\is_string($plainChunk)) {
                        throw new RuntimeException('Encrypted backup archive gave a chunk that is not data.');
                    }
                    if ($plainChunk !== '') {
                        \hash_update($hashCtx, $plainChunk);
                        $this->writeExact($out, $plainChunk);
                    }

                    $chunkIndex++;
                    if ($tag === \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                        $sawFinalTag = true;
                        break;
                    }
                }

                if (!$sawFinalTag) {
                    throw new RuntimeException('Truncated encrypted archive (missing FINAL authentication tag).');
                }
            } elseif ($cipherName === 'aes-256-gcm-stream') {
                $chunkIndex = 0;
                $sawFinalTag = false;

                while (true) {
                    $metaBytes = \fread($in, 5);
                    if ($metaBytes === '' || $metaBytes === false) {
                        break;
                    }
                    if (\strlen($metaBytes) !== 5) {
                        throw new RuntimeException('Truncated AES-GCM chunk header in encrypted archive.');
                    }

                    $unpacked = \unpack('Nlen/Cfinal', $metaBytes);
                    $cipherLen = Settings::of($unpacked)->int('len');
                    $isFinal = Settings::of($unpacked)->int('final') === 1;
                    if ($cipherLen < 0 || $cipherLen > 8_388_608) {
                        throw new RuntimeException('Invalid AES-GCM chunk size in encrypted archive.');
                    }

                    $iv = $this->readExact($in, 12);
                    $gcmTag = $this->readExact($in, 16);
                    $cipherChunk = $cipherLen > 0 ? $this->readExact($in, $cipherLen) : '';
                    $aad = $headerLine . '|' . $chunkIndex . '|' . ($isFinal ? '1' : '0');

                    $plainChunk = \openssl_decrypt(
                        $cipherChunk,
                        'aes-256-gcm',
                        $this->aeadKey,
                        \OPENSSL_RAW_DATA,
                        $iv,
                        $gcmTag,
                        $aad,
                    );
                    if ($plainChunk === false) {
                        throw new RuntimeException('Encrypted backup archive AES-256-GCM authentication failed.');
                    }

                    if ($plainChunk !== '') {
                        \hash_update($hashCtx, $plainChunk);
                        $this->writeExact($out, $plainChunk);
                    }

                    $chunkIndex++;
                    if ($isFinal) {
                        $sawFinalTag = true;
                        break;
                    }
                }

                if (!$sawFinalTag) {
                    throw new RuntimeException('Truncated AES-256-GCM encrypted archive (missing final chunk).');
                }
            } else {
                throw new RuntimeException("Unsupported archive cipher '{$cipherName}'.");
            }

            $flushOk = \fflush($out);
        } finally {
            \fclose($in);
            $closeOutOk = \fclose($out);
        }

        if (!$flushOk || !$closeOutOk) {
            if (\is_file($targetPath)) {
                \unlink($targetPath);
            }
            throw new RuntimeException('Failed closing decrypted target archive.');
        }

        $actualPlainSha = \hash_final($hashCtx);
        if (!\hash_equals($headerPlainSha, $actualPlainSha)) {
            \unlink($targetPath);
            throw new RuntimeException('Decrypted archive SHA-256 checksum mismatch against authenticated header.');
        }

        if ($expectedPlaintextSha256 !== null && $expectedPlaintextSha256 !== '' && !\hash_equals($expectedPlaintextSha256, $actualPlainSha)) {
            \unlink($targetPath);
            throw new RuntimeException('Decrypted archive SHA-256 checksum mismatch against manifest.');
        }

        return $actualPlainSha;
    }

    /**
     * Builds HMAC-SHA256 signed HTTP headers for external updater calls to `POST /_atom/updater`.
     *
     * @return array<string, string>
     */
    public static function createSignedHeaders(
        string $method,
        string $path,
        string $rawBody,
        #[SensitiveParameter]
        string $secretKey,
        string $keyId = 'atom-upd-k1',
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        if (\trim($secretKey) === '') {
            throw new InvalidArgumentException('Updater secretKey must not be empty when signing HTTP requests.');
        }

        $cleanKeyId = \trim($keyId) !== '' ? \trim($keyId) : 'atom-upd-k1';
        $ts = (string) ($timestamp ?? \time());
        $nonceVal = $nonce ?? \bin2hex((new Randomizer(new Secure()))->getBytes(12));
        $bodySha = \hash('sha256', $rawBody);
        $derivedKey = \hash_hkdf('sha256', \trim($secretKey), 32, 'atom-updater-hmac|' . $cleanKeyId);
        $canonical = self::buildCanonicalString($method, $path, $bodySha, $cleanKeyId, $ts, $nonceVal);
        $signature = \hash_hmac('sha256', $canonical, $derivedKey);

        return [
            self::HEADER_KEY_ID => $cleanKeyId,
            self::HEADER_TIMESTAMP => $ts,
            self::HEADER_NONCE => $nonceVal,
            self::HEADER_BODY_HASH => $bodySha,
            self::HEADER_SIGNATURE => 'hmac-sha256:' . $signature,
        ];
    }

    /**
     * Verifies an incoming HTTP request targeting `/_atom/updater` (method, IP allowlist, replay window,
     * nonce uniqueness, body SHA-256 digest, and constant-time HMAC-SHA256 signature).
     */
    public function assertAuthorizedRequest(Request $request, ?int $nowUnix = null): void
    {
        if (\strtoupper($request->getMethod()) !== 'POST') {
            throw new ForbiddenException('Updater HTTP endpoint only accepts signed POST requests.');
        }

        if (!$this->hasKey) {
            throw new ForbiddenException('Updater endpoint secretKey is not configured.');
        }

        if ($this->allowedIpRules !== []) {
            $clientIp = $request->getClientIp(trustProxy: true);
            $ipAllowed = \array_any(
                $this->allowedIpRules,
                static fn(string $rule): bool => AddressRule::matches($clientIp, $rule),
            );
            if (!$ipAllowed) {
                throw new ForbiddenException('Client IP is not permitted to invoke the Atom Updater endpoint.');
            }
        }

        $providedKeyId = \trim((string) ($request->getHeader(self::HEADER_KEY_ID) ?? ''));
        $timestampStr = \trim((string) ($request->getHeader(self::HEADER_TIMESTAMP) ?? ''));
        $nonce = \trim((string) ($request->getHeader(self::HEADER_NONCE) ?? ''));
        $bodyHashHeader = \strtolower(\trim((string) ($request->getHeader(self::HEADER_BODY_HASH) ?? '')));
        $signatureHeader = \trim((string) ($request->getHeader(self::HEADER_SIGNATURE) ?? ''));

        if ($providedKeyId === '' || $timestampStr === '' || $nonce === '' || $bodyHashHeader === '' || $signatureHeader === '') {
            throw new ForbiddenException('Missing required Atom Updater cryptographic authorization headers.');
        }

        if (!\hash_equals($this->keyId, $providedKeyId)) {
            throw new ForbiddenException('Invalid Atom Updater key identifier.');
        }

        if (!\ctype_digit($timestampStr) || \strlen($nonce) < 8 || \strlen($nonce) > 128) {
            throw new ForbiddenException('Malformed Atom Updater timestamp or nonce.');
        }

        $ts = (int) $timestampStr;
        $now = $nowUnix ?? \time();
        if (\abs($now - $ts) > $this->replayWindow->seconds) {
            throw new ForbiddenException('Atom Updater request timestamp expired outside allowed replay window.');
        }

        $actualBodyHash = \hash('sha256', $request->getRawBody());
        if (!\hash_equals($actualBodyHash, $bodyHashHeader)) {
            throw new ForbiddenException('Atom Updater request body SHA-256 digest mismatch.');
        }

        $hexSig = $signatureHeader;
        if (\str_starts_with(\strtolower($signatureHeader), 'hmac-sha256:')) {
            $hexSig = \trim(\substr($signatureHeader, 12));
        } elseif (\str_starts_with(\strtolower($signatureHeader), 'hmac:')) {
            $hexSig = \trim(\substr($signatureHeader, 5));
        }

        if (\strlen($hexSig) !== 64) {
            throw new ForbiddenException('Malformed Atom Updater HMAC signature.');
        }

        $canonical = self::buildCanonicalString(
            $request->getMethod(),
            $request->getUrl(),
            $actualBodyHash,
            $providedKeyId,
            $timestampStr,
            $nonce,
        );
        $expectedSig = \hash_hmac('sha256', $canonical, $this->hmacKey);

        if (!\hash_equals($expectedSig, \strtolower($hexSig))) {
            throw new ForbiddenException('Atom Updater HMAC-SHA256 signature verification failed.');
        }

        if (!$this->replayGuard->accept($providedKeyId . ':' . $nonce, (int) $this->replayWindow->seconds)) {
            throw new ForbiddenException('Duplicate Atom Updater request nonce rejected (replay protection).');
        }
    }

    private static function buildCanonicalString(
        string $method,
        string $path,
        string $bodySha256,
        string $keyId,
        string $timestamp,
        string $nonce,
    ): string {
        $cleanPath = '/' . \ltrim(\trim($path), '/');

        return \implode('|', [
            \strtoupper(\trim($method)),
            $cleanPath,
            \strtolower(\trim($bodySha256)),
            $keyId,
            $timestamp,
            $nonce,
        ]);
    }

    /**
     * @param resource $stream
     */
    private function writeExact(mixed $stream, string $bytes): void
    {
        $total = \strlen($bytes);
        $written = 0;

        while ($written < $total) {
            $chunk = $written === 0 ? $bytes : \substr($bytes, $written);
            $res = \fwrite($stream, $chunk);
            if ($res === false || $res === 0) {
                throw new RuntimeException('Failed writing complete byte sequence to stream.');
            }
            $written += $res;
        }
    }

    /**
     * @param resource $stream
     */
    private function readExact(mixed $stream, int $length): string
    {
        $buffer = '';
        while (\strlen($buffer) < $length) {
            $chunk = \fread($stream, \max(1, $length - \strlen($buffer)));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException("Unexpected EOF while reading {$length} bytes from encrypted archive.");
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }
}
