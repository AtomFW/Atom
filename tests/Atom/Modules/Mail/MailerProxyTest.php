<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Mail;

use Atom\Modules\Mail\MailerProxy;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

final class MailerProxyTest extends PHPUnitTestCase
{
    public function testConstructorRespectsTestModeOptionAndDefaultsKeepAliveToFalse(): void
    {
        $proxy = new MailerProxy(['testMode' => true], new NullLogger());
        $this->assertTrue($proxy->isTestMode());
        $this->assertFalse($proxy->SMTPKeepAlive);
    }

    public function testSetTransportSwitchesModes(): void
    {
        $proxy = new MailerProxy(null, new NullLogger());

        $proxy->setTransport('smtp');
        $this->assertSame('smtp', $proxy->Mailer);

        $proxy->setTransport('mail');
        $this->assertSame('mail', $proxy->Mailer);

        $proxy->setTransport('sendmail');
        $this->assertSame('sendmail', $proxy->Mailer);

        $proxy->setTransport('local');
        $this->assertSame('sendmail', $proxy->Mailer);
    }

    public function testConfigureSMTPSetsCommonPropertiesAndClampsRanges(): void
    {
        $proxy = new MailerProxy(null, new NullLogger());
        $proxy->configureSMTP([
            'host' => 'smtp.example.com',
            'port' => 99999,
            'smtpAuth' => true,
            'username' => 'user',
            'password' => 'secret',
            'scheme' => 'smtps',
            'timeout' => -10,
            'keepalive' => false,
            'verifyPeer' => false,
            'localDomain' => 'local.test',
            'charset' => 'ISO-8859-1',
        ]);

        $this->assertSame('smtp', $proxy->Mailer);
        $this->assertSame('smtp.example.com', $proxy->Host);
        $this->assertSame(65535, $proxy->Port);
        $this->assertTrue($proxy->SMTPAuth);
        $this->assertSame('user', $proxy->Username);
        $this->assertSame('secret', $proxy->Password);
        $this->assertSame('ssl', $proxy->SMTPSecure);
        $this->assertSame(1, $proxy->Timeout);
        $this->assertFalse($proxy->SMTPKeepAlive);
        $this->assertSame('local.test', $proxy->Hostname);
        $this->assertSame('ISO-8859-1', $proxy->CharSet);
        $this->assertFalse($proxy->SMTPOptions['ssl']['verify_peer']);
    }

    public function testSetDKIMWithIncompleteOptionsDoesNotConfigure(): void
    {
        $proxy = new MailerProxy(null, new NullLogger());
        $proxy->setDKIM(['domain' => 'example.com']);

        $this->assertSame('', (string) $proxy->DKIM_domain);
        $this->assertSame('', (string) $proxy->DKIM_selector);
        $this->assertSame('', (string) $proxy->DKIM_private);
    }

    public function testSetDKIMWithCompleteOptionsConfiguresAll(): void
    {
        $proxy = new MailerProxy(null, new NullLogger());
        $proxy->setDKIM([
            'domain' => 'example.com',
            'selector' => 'default',
            'private_key_file' => __FILE__,
            'passphrase' => 'pass',
            'identity' => 'id@example.com',
        ]);

        $this->assertSame('example.com', $proxy->DKIM_domain);
        $this->assertSame('default', $proxy->DKIM_selector);
        $this->assertSame(__FILE__, $proxy->DKIM_private);
        $this->assertSame('pass', $proxy->DKIM_passphrase);
        $this->assertSame('id@example.com', $proxy->DKIM_identity);
    }

    public function testSendHtmlBuildsMessageAndSupportsInMemoryAndDiskEmbeddedImages(): void
    {
        $tmpDir = \dirname(__DIR__, 4) . '/runtime/temp';
        if (!\is_dir($tmpDir)) {
            \mkdir($tmpDir, 0750, true);
        }
        $tmpImg = $tmpDir . '/mail_test_' . \bin2hex(\random_bytes(4)) . '.bin';
        \file_put_contents($tmpImg, 'RAWIMAGEBYTES');

        try {
            $proxy = new MailerProxy(
                [
                    'test_mode' => true,
                    'from' => [
                        'address' => 'from@example.com',
                        'name' => 'From Name',
                    ],
                ],
                new NullLogger(),
            );

            $ok = $proxy->sendHtml(
                'John Doe <john@example.com>',
                'Hello',
                '<b>World</b>',
                null,
                'Alt body',
                'reply@example.com',
                [
                    ['filename' => 'file.txt', 'content' => 'data', 'encoding' => 'base64', 'type' => 'text/plain'],
                ],
                [
                    ['filename' => 'logo.png', 'cid' => 'mem-logo', 'content' => 'PNGDATA', 'type' => 'image/png'],
                    ['path' => $tmpImg, 'cid' => 'disk-logo', 'name' => 'disk.png', 'type' => 'image/png'],
                ],
            );

            $this->assertTrue($ok);
            $this->assertTrue($proxy->ContentType === 'text/html' || $proxy->ContentType === 'multipart/alternative');
            $this->assertSame('Hello', $proxy->Subject);
            $this->assertSame('<b>World</b>', $proxy->Body);
            $this->assertSame('Alt body', $proxy->AltBody);
            $this->assertCount(3, $proxy->getAttachments());
        } finally {
            if (\is_file($tmpImg)) {
                \unlink($tmpImg);
            }
        }
    }

    public function testConsecutiveSendsDoNotLeakHeadersReplyToOrAltBody(): void
    {
        $proxy = new MailerProxy(['test_mode' => true], new NullLogger());

        $this->assertTrue($proxy->sendHtml('a@example.com', 'S1', '<b>1</b>', 'from@example.com', 'Alt1', 'r1@example.com'));
        $this->assertTrue($proxy->sendHtml('b@example.com', 'S2', '<b>2</b>', 'from@example.com', 'Alt2', 'r2@example.com'));

        $headerNames = \array_column($proxy->getCustomHeaders(), 0);
        $this->assertSame(['X-Atom', 'X-Mailer', 'X-Identity'], $headerNames);
        $this->assertSame([['r2@example.com', '']], \array_values($proxy->getReplyToAddresses()));

        $this->assertTrue($proxy->sendText('c@example.com', 'S3', 'Plain', 'from@example.com'));
        $this->assertSame('', $proxy->AltBody);
        $this->assertSame([], $proxy->getReplyToAddresses());
    }

    public function testInvalidAddressReturnsFalseWithoutEchoingAndMasksSecretsInLogs(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public array $records = [];

            #[\Override]
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => (string) $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };

        \ob_start();
        try {
            $proxy = new MailerProxy(
                [
                    'test_mode' => true,
                    'smtp' => [
                        'host' => 'smtp.example.com',
                        'password' => 'SuperSecretSmtpPass123',
                        'dsn' => 'smtp://user:DsnSecretPass999@smtp.example.com:587',
                    ],
                ],
                $logger,
            );
            $ok = $proxy->sendHtml('not-an-email', 'Subject', '<b>Body</b>', 'from@example.com');
            $output = \ob_get_clean();
        } catch (\Throwable $e) {
            \ob_end_clean();
            throw $e;
        }

        $this->assertFalse($ok);
        $this->assertSame('', $output);
        $this->assertNotNull($proxy->getLastError());
        $this->assertStringContainsString('Invalid address', (string) $proxy->getLastError());

        $serializedLogs = \json_encode($logger->records, \JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SuperSecretSmtpPass123', $serializedLogs);
        $this->assertStringNotContainsString('DsnSecretPass999', $serializedLogs);
        $this->assertStringContainsString('Supe*', $serializedLogs);
    }

    public function testSendTextBuildsMessageAndReturnsTrueInTestMode(): void
    {
        $proxy = new MailerProxy(
            [
                'test_mode' => true,
                'from' => [
                    'address' => 'from@example.com',
                    'name' => 'From Name',
                ],
            ],
            new NullLogger(),
        );

        $ok = $proxy->sendText(
            'john@example.com',
            'Hello',
            'Plain text body',
            null,
            null,
            'reply@example.com',
        );

        $this->assertTrue($ok);
        $this->assertSame('Hello', $proxy->Subject);
        $this->assertSame('Plain text body', $proxy->Body);
        $this->assertSame('text/plain', $proxy->ContentType);
    }

    public function testSendLoopIsolatesFailedEnvelopesAndRestoresDefaultSender(): void
    {
        $proxy = new MailerProxy(
            [
                'test_mode' => true,
                'from' => ['address' => 'default@example.com', 'name' => 'Default'],
            ],
            new NullLogger(),
        );

        $result = $proxy->sendLoop([
            [
                'from' => 'override@example.com',
                'to' => ['A User <a@example.com>'],
                'subject' => 'S1',
                'body' => '<b>B1</b>',
                'alt' => 'Alt1',
                'is_html' => true,
                'headers' => ['X-Loop' => '1'],
            ],
            [
                'to' => ['invalid-email-address'],
                'subject' => 'Bad',
                'body' => 'Should fail without aborting loop',
            ],
            [
                'to' => ['b@example.com', ['c@example.com', 'C User']],
                'subject' => 'S2',
                'body' => 'Plain B2',
                'is_html' => false,
            ],
        ]);

        $this->assertSame(['ok' => 2, 'failed' => 1], $result);
        $this->assertSame('default@example.com', $proxy->From);
        $this->assertSame('', $proxy->AltBody);
    }

    public function testSplitAddressAndNameParsesCorrectly(): void
    {
        $ref = new \ReflectionClass(MailerProxy::class);
        $method = $ref->getMethod('splitAddressAndName');

        $proxy = new MailerProxy(null, new NullLogger());

        $r1 = $method->invoke($proxy, 'John Doe <john@example.com>');
        $this->assertSame(['john@example.com', 'John Doe'], $r1);

        $r2 = $method->invoke($proxy, 'plain@example.com');
        $this->assertSame(['plain@example.com', ''], $r2);
    }

    public function testGetToAddressesIsNotOverridden(): void
    {
        $method = new \ReflectionMethod(MailerProxy::class, 'getToAddresses');

        $this->assertSame(PHPMailer::class, $method->getDeclaringClass()->getName());
    }

    public function testInheritedGetToAddressesKeepsPHPMailerContract(): void
    {
        $proxy = new MailerProxy(['test_mode' => true], new NullLogger());

        $proxy->sendText('John Doe <to@example.com>', 'S', 'B', 'from@example.com');

        $this->assertSame([['to@example.com', 'John Doe']], $proxy->getToAddresses());
    }

    public function testGetToEmailsReturnsPlainAddresses(): void
    {
        $proxy = new MailerProxy(null, new NullLogger());
        $proxy->addAddress('a@example.com', 'A User');
        $proxy->addAddress('b@example.com');
        $proxy->addCC('cc@example.com');

        $this->assertSame(['a@example.com', 'b@example.com'], $proxy->getToEmails());
    }

    #[RequiresFunction('idn_to_ascii')]
    public function testGetToEmailsIncludesQueuedIdnAddressesOnDemand(): void
    {
        $proxy = new MailerProxy(null, new NullLogger());
        $proxy->addAddress('a@example.com');
        $proxy->addAddress('user@bücher.example');
        $proxy->addCC('cc@bücher.example');

        $this->assertSame(['a@example.com'], $proxy->getToEmails());
        $this->assertSame(['a@example.com', 'user@bücher.example'], $proxy->getToEmails(includeQueued: true));
    }

    public function testRefusesAMessageWithAPartThatIsNotAText(): void
    {
        $proxy = new MailerProxy(['test_mode' => true], new NullLogger());

        $result = $proxy->sendLoop([
            ['to' => ['a@example.com'], 'subject' => 'S', 'body' => ['a list']],
            ['to' => ['b@example.com'], 'subject' => 'S', 'body' => 'text'],
        ]);
        $this->assertSame(['ok' => 1, 'failed' => 1], $result);

        $isSent = $proxy->sendText('a@example.com', 'S', 'text', addStringAttachments: [['content' => ['a list'], 'filename' => 'a.txt']]);
        $this->assertFalse($isSent);
        $this->assertStringContainsString('must be a text, array given', (string) $proxy->getLastError());
    }
}
