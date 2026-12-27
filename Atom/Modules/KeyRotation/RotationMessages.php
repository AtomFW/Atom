<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Atom\Config\Settings;
use Atom\Security\ReplayGuard;
use JsonException;
use SensitiveParameter;

/**
 * Signed messages between applications. New keys are additionally encrypted with keys made for one change only, so a recorded
 * message cannot be read even by somebody who has the whole `.env` file.
 */
final readonly class RotationMessages
{
    private const int VERSION = 1;
    private const int MAX_AGE_SECONDS = 60;

    public function __construct(private RotationKeys $keys, private ReplayGuard $replayGuard)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @param string $answerTo Identifier of the message answered by this one
     * @return array{string, string} Text to send and the identifier of the message
     */
    public function write(string $to, string $step, string $rotation, #[SensitiveParameter] array $data = [], string $answerTo = ''): array
    {
        $id = \bin2hex(\random_bytes(16));
        $message = \json_encode([
            'v' => self::VERSION, 'id' => $id, 'from' => $this->keys->name(), 'to' => $to, 'time' => \time(),
            'step' => $step, 'rotation' => $rotation, 'answerTo' => $answerTo, 'data' => $data,
        ], \JSON_THROW_ON_ERROR);

        return [\json_encode(['message' => $message, 'signature' => $this->keys->sign($message)], \JSON_THROW_ON_ERROR), $id];
    }

    /**
     * @return array{id: string, from: RotationPeer, step: string, rotation: string, answerTo: string, data: array<string, mixed>}
     * @throws RotationException When the message does not come from a known application or came before
     */
    public function read(string $text): array
    {
        try {
            $envelope = Settings::of(\json_decode($text, true, 8, \JSON_THROW_ON_ERROR))->all();
            $raw = \is_string($envelope['message'] ?? null) ? $envelope['message'] : '';
            $message = \json_decode($raw, true, 8, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RotationException('The other address did not send a message of the module KeyRotation.');
        }

        $signature = \is_string($envelope['signature'] ?? null) ? $envelope['signature'] : '';
        $from = \is_array($message) && \is_string($message['from'] ?? null) ? $this->keys->peers()[$message['from']] ?? null : null;
        if ($from === null || !self::isSignedBy($from, $raw, $signature)) {
            throw new RotationException('The message is not signed by any application from KEY_ROTATION_PEERS.');
        }

        $fields = [];
        foreach (['id', 'to', 'step', 'rotation', 'answerTo'] as $name) {
            $fields[$name] = \is_string($message[$name] ?? null) ? $message[$name] : '';
        }
        if (($message['v'] ?? null) !== self::VERSION || $fields['to'] !== $this->keys->name()) {
            throw new RotationException("The message of {$from->name} is meant for another application or another version of Atom.");
        }
        if (\abs(\time() - Settings::of($message)->int('time')) > self::MAX_AGE_SECONDS) {
            throw new RotationException("The message of {$from->name} is too old. Check the clocks of both servers.");
        }
        if (!$this->replayGuard->accept($signature, self::MAX_AGE_SECONDS)) {
            throw new RotationException("The message of {$from->name} came for the second time.");
        }

        return [
            'id' => $fields['id'],
            'from' => $from,
            'step' => $fields['step'],
            'rotation' => $fields['rotation'],
            'answerTo' => $fields['answerTo'],
            'data' => Settings::of($message)->section('data')->all(),
        ];
    }

    /**
     * @return array{string, string} Secret and public key used for only one change
     */
    public static function exchangePair(): array
    {
        $secret = \random_bytes(\SODIUM_CRYPTO_BOX_SECRETKEYBYTES);

        return [\bin2hex($secret), \bin2hex(\sodium_crypto_scalarmult_base($secret))];
    }

    /**
     * @param array<string, mixed> $content
     */
    public static function encrypt(#[SensitiveParameter] array $content, #[SensitiveParameter] string $secret, string $publicKey, string $context): string
    {
        $nonce = \random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $text = \json_encode($content, \JSON_THROW_ON_ERROR);

        return \base64_encode($nonce . \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($text, $context, $nonce, self::commonKey($secret, $publicKey, $context)));
    }

    /**
     * @return array<string, mixed>
     */
    public static function decrypt(string $box, #[SensitiveParameter] string $secret, string $publicKey, string $context): array
    {
        $raw = (string) \base64_decode($box, true);
        $nonce = \substr($raw, 0, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $text = \strlen($nonce) === \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES
            ? \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\substr($raw, \strlen($nonce)), $context, $nonce, self::commonKey($secret, $publicKey, $context))
            : false;
        $content = $text !== false ? \json_decode($text, true) : null;

        return \is_array($content) ? Settings::of($content)->all() : throw new RotationException('The new keys could not be decrypted.');
    }

    private static function commonKey(#[SensitiveParameter] string $secret, string $publicKey, string $context): string
    {
        if (\preg_match('/^[0-9a-f]{64}$/D', $publicKey) !== 1) {
            throw new RotationException('The other application sent a wrong key for encryption.');
        }

        return \hash_hkdf('sha256', \sodium_crypto_scalarmult((string) \hex2bin($secret), (string) \hex2bin($publicKey)), 32, 'atom-key-rotation|' . $context);
    }

    private static function isSignedBy(RotationPeer $peer, string $text, string $signature): bool
    {
        if (\preg_match('/^[0-9a-f]{128}$/D', $signature) !== 1) {
            return false;
        }

        $signed = (string) \hex2bin($signature);

        return $signed !== '' && \array_any(
            \array_filter([$peer->publicKey, $peer->alternateKey]),
            static function (string $written) use ($signed, $text): bool {
                $key = (string) \hex2bin($written);

                return $key !== '' && \sodium_crypto_sign_verify_detached($signed, $text, $key);
            },
        );
    }
}
