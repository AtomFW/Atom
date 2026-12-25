<?php

declare(strict_types=1);

namespace Tests\Atom\Config\Env;

use Atom\Config\Env\EnvSecretDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvSecretDetectorTest extends TestCase
{
    /**
     * Invented values; prefixes are joined at run time, so that secret scanners do not report this file.
     *
     * @return iterable<string, array{string}>
     */
    public static function sensitiveValues(): iterable
    {
        yield 'credentials in an address' => ['redis://user:pass@10.0.0.1:6379'];
        yield 'JSON Web Token' => ['ey' . 'JhbGciOiJIUzI1NiJ9.ey' . 'JzdWIiOiIxMjM0NTY3ODkwIn0.c2lnbmF0dXJl'];
        yield 'password hash' => ['$2y$' . '10$abcdefghijklmnopqrstuv'];
        yield 'encoded key' => ['base64:' . 'AAAAAAAAAAAAAAAAAAAAAA=='];
        yield 'provider token' => ['gh' . 'p_abcdefghijklmnopqrstuvwxyz0123456789'];
        yield 'private key' => ['-----BEGIN ' . 'PRIVATE KEY-----'];
        yield 'authorization header' => ['Bearer ' . 'abcdefgh12345678'];
        yield 'e-mail address' => ['someone@example.com'];
        yield 'hexadecimal digest' => [\str_repeat('0a1b2c3d', 4)];
        yield 'UUID' => ['123e4567-e89b-42d3-a456-426614174000'];
        yield 'random string' => ['q7Zt2Lm9Xc4Vb8Nk1Ws5'];
    }

    #[DataProvider('sensitiveValues')]
    public function testSensitiveValuesAreRecognizedWhateverTheVariableIsCalled(string $value): void
    {
        self::assertNotNull(new EnvSecretDetector()->describe($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryValues(): iterable
    {
        $values = [
            '', 'true', '3600', '0.75', 'pl', 'Europe/Warsaw', 'https://timonix.example/panel', '127.0.0.1,::1', '/_atom/logs/stream',
            'Atom\\DataBase\\Database', 'warning', 'X-Requested-With,Content-Type,Accept', 'My company – shop', '»', '2025-03-26',
            'C:\\laragon\\www\\newatom\\runtime\\cache', 'application/json; charset=utf-8', 'GET,POST,PUT,PATCH,DELETE,OPTIONS',
        ];
        foreach ($values as $value) {
            yield $value === '' ? 'empty' : $value => [$value];
        }
    }

    #[DataProvider('ordinaryValues')]
    public function testOrdinaryValuesAreNotMistakenForSecrets(string $value): void
    {
        self::assertNull(new EnvSecretDetector()->describe($value));
    }

    public function testOnlyUnusualSecretsAreSearchedForInOtherTexts(): void
    {
        $detector = new EnvSecretDetector();

        foreach (['', 'root', 'secret', 'password', 'Password', 'administrator', 'admin123'] as $guess) {
            self::assertFalse($detector->isDistinctive($guess), $guess);
        }
        foreach (['X7k2mQ9z', 'long-enough-passphrase', 'aB3$aB3$'] as $secret) {
            self::assertTrue($detector->isDistinctive($secret), $secret);
        }
    }
}
