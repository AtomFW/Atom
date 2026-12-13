<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Security\SecretMasker;
use PHPUnit\Framework\TestCase;

final class SecretMaskerTest extends TestCase
{
    public function testMaskKeepsFirstFourCharactersAndTruncatesRandomlyAroundHalf(): void
    {
        $masker = new SecretMasker();
        $secret = 'SuperSecretPassword12345'; // 24 chars -> 4 visible + 20 hidden

        $lengths = [];
        for ($i = 0; $i < 25; $i++) {
            $masked = $masker->mask($secret);
            $this->assertStringStartsWith('Supe', $masked);

            $stars = \substr($masked, 4);
            $this->assertMatchesRegularExpression('/^\*+$/', $stars);

            $starLen = \strlen($stars);
            // Hidden is 20 -> cut randomly around half ([6..13]), never revealing real length 20.
            $this->assertGreaterThanOrEqual(6, $starLen);
            $this->assertLessThanOrEqual(13, $starLen);
            $lengths[$starLen] = true;
        }

        // Multiple draws across [6..13] must produce varying lengths.
        $this->assertGreaterThan(1, \count($lengths));
    }

    public function testMaskHandlesEmptyShortAndMultibyteSecretsSafely(): void
    {
        $masker = new SecretMasker();

        $this->assertSame('', $masker->mask(''));
        $this->assertSame('***', $masker->mask('x'));
        $this->assertSame('a***', $masker->mask('ab'));
        $this->assertSame('ab***', $masker->mask('abcd'));

        $eightChar = $masker->mask('Pass1234');
        $this->assertStringStartsWith('Pass', $eightChar);
        $this->assertMatchesRegularExpression('/^Pass\*{3,4}$/', $eightChar);

        $utf8 = $masker->mask('ŻółćTajneHasło123456');
        $this->assertTrue(\str_starts_with($utf8, 'Żółć'));
        $this->assertStringNotContainsString('Tajne', $utf8);
    }

    public function testMaskUriMasksOnlyEmbeddedPassword(): void
    {
        $masker = new SecretMasker();

        $plain = 'smtp://smtp.example.com:587';
        $this->assertSame($plain, $masker->maskUri($plain));

        $withCreds = 'smtp://mailer_user:MySuperSecretPass99@smtp.example.com:587';
        $masked = $masker->maskUri($withCreds);

        $this->assertStringStartsWith('smtp://mailer_user:MySu*', $masked);
        $this->assertStringEndsWith('@smtp.example.com:587', $masked);
        $this->assertStringNotContainsString('SecretPass99', $masked);
    }

    public function testMaskArrayRedactsSensitiveKeysAndPreservesBooleansAndSafeFields(): void
    {
        $masker = new SecretMasker();

        $redacted = $masker->maskArray([
            'host' => 'smtp.example.com',
            'port' => 587,
            'smtpAuth' => true,
            'password' => 'TopSecretPassword123',
            'api_token' => 'tok_live_1234567890abcdef',
            'dsn' => 'smtp://user:HiddenPass12345@smtp.example.com:587',
            'url' => 'https://smtp.example.com',
        ]);

        $this->assertSame('smtp.example.com', $redacted['host']);
        $this->assertSame(587, $redacted['port']);
        $this->assertTrue($redacted['smtpAuth']);
        $this->assertStringStartsWith('TopS*', (string) $redacted['password']);
        $this->assertStringNotContainsString('SecretPassword', (string) $redacted['password']);
        $this->assertStringStartsWith('tok_*', (string) $redacted['api_token']);
        $this->assertStringStartsWith('smtp://user:Hidd*', (string) $redacted['dsn']);
        $this->assertSame('https://smtp.example.com', $redacted['url']);
    }
}
