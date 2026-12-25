<?php

declare(strict_types=1);

namespace Atom\Config\Env;

use SensitiveParameter;

/**
 * Recognizes values that look like credentials or personal data, whatever the variable is called.
 */
final readonly class EnvSecretDetector
{
    private const int MIN_RANDOM_LENGTH = 20;
    private const float MIN_RANDOM_CHANGES = 0.33;

    /** @var array<string, string> Description => pattern */
    private const array PATTERNS = [
        'credentials inside an address' => '~://[^\s/@]+@~',
        'a private key or certificate' => '~-----BEGIN [A-Z0-9 ]+-----~',
        'a JSON Web Token' => '~\beyJ[\w-]{8,}\.[\w-]{8,}~',
        'a password hash' => '~\$(?:2[abxy]|argon2(?:id|i|d)|[1567y])\$~',
        'an encoded key' => '~\bbase64:~i',
        'an authorization header' => '~\b(?:bearer|basic)\s+[\w.+/=-]{8,}~i',
        'an access token' => '~\b(?:sk-[\w-]{10,}|[spr]k_(?:live|test)_\w+|gh[pousr]_\w{20,}|github_pat_\w+|glpat-[\w-]{10,}'
            . '|xox[abeoprs]-[\w-]+|(?:AKIA|ASIA)[A-Z0-9]{12,}|AIza[\w-]{20,}|ya29\.[\w-]+|SG\.[\w-]{10,}|npm_\w{20,}|hf_\w{20,})~',
        'an e-mail address' => '~[^\s@:/]+@[^\s@:/]+\.[^\s@:/]+~',
        'a long hexadecimal string' => '~(?<![0-9a-z])[0-9a-f]{32,}(?![0-9a-z])~i',
        'a UUID' => '~\b[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\b~i',
    ];

    /**
     * Returns what the value resembles, or null when nothing suspicious was found.
     */
    public function describe(#[SensitiveParameter] string $value): ?string
    {
        foreach (self::PATTERNS as $description => $pattern) {
            if (\preg_match($pattern, $value) === 1) {
                return $description;
            }
        }

        $chunks = \preg_split('~[\s,;:|"\'()<>{}\[\]&?\\\\]+~', $value, -1, \PREG_SPLIT_NO_EMPTY);

        return \array_any($chunks !== false ? $chunks : [], self::looksRandom(...)) ? 'a random string' : null;
    }

    /**
     * Tells whether a known secret is unusual enough to be searched for in other texts.
     *
     * Ordinary words and easy guesses are not: replacing them would damage normal text and reveal the secret.
     */
    public function isDistinctive(#[SensitiveParameter] string $secret): bool
    {
        return \strlen($secret) >= 16 || (\strlen($secret) >= 8 && self::kindChanges($secret) >= 2);
    }

    /**
     * Random strings switch between lower case, upper case and digits far more often than words, paths or versions do.
     */
    private static function looksRandom(#[SensitiveParameter] string $chunk): bool
    {
        $characters = (string) \preg_replace('/[^A-Za-z0-9]+/', '', $chunk);
        $length = \strlen($characters);

        return $length >= self::MIN_RANDOM_LENGTH && self::kindChanges($characters) / ($length - 1) >= self::MIN_RANDOM_CHANGES;
    }

    /**
     * Counts neighbouring characters of a different kind (lower case, upper case, digit, other).
     */
    private static function kindChanges(#[SensitiveParameter] string $text): int
    {
        $kinds = (string) \preg_replace(['/[a-z]/', '/[A-Z]/', '/[0-9]/', '/[^\x01-\x03]/'], ["\x01", "\x02", "\x03", "\x04"], $text);
        $changes = 0;
        for ($i = 1, $length = \strlen($kinds); $i < $length; $i++) {
            $changes += $kinds[$i] !== $kinds[$i - 1] ? 1 : 0;
        }

        return $changes;
    }
}
