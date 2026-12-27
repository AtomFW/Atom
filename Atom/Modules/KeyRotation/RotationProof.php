<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use SensitiveParameter;

/**
 * Lets two applications check that they use the same key without sending it.
 */
final readonly class RotationProof
{
    public const string QUESTION = 'question';
    public const string ANSWER = 'answer';

    /**
     * @param string $challenge Random text, different in every test
     */
    public static function make(string $side, string $challenge, string $name, #[SensitiveParameter] string $key): string
    {
        return \hash_hmac('sha256', "atom-key-test|{$side}|{$challenge}|{$name}", $key);
    }

    public static function isCorrect(mixed $proof, string $side, string $challenge, string $name, #[SensitiveParameter] string $key): bool
    {
        return $key !== '' && \is_string($proof) && \hash_equals(self::make($side, $challenge, $name, $key), $proof);
    }
}
