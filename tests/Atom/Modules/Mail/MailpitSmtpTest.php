<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\Mail;

use Atom\Config\Settings;
use Atom\Modules\Mail\MailerFactory;
use PHPUnit\Framework\TestCase;

/**
 * Sends messages through a real SMTP connection to Mailpit, which Laragon starts by itself. Mailpit only stores them,
 * so nothing leaves the computer. Without Mailpit the tests are skipped.
 */
final class MailpitSmtpTest extends TestCase
{
    private const string API = 'http://127.0.0.1:8025/api/v1';

    private string $mark;

    protected function setUp(): void
    {
        if (!isset(self::api('GET', '/info')['Version'])) {
            self::markTestSkipped('Mailpit is not running on 127.0.0.1:8025.');
        }
        $this->mark = 'atom-test-' . \bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (isset($this->mark)) {
            self::api('DELETE', '/search?query=' . \rawurlencode("subject:\"{$this->mark}\""));
        }
    }

    public function testMessageWithPolishTextAttachmentAndImageArrivesUnchanged(): void
    {
        $mailer = $this->factory()->createProxy();

        $isSent = $mailer->sendHtml(
            'Łukasz <to@example.com>',
            "{$this->mark} gęślą jaźń",
            '<p>Zażółć <img src="cid:logo"></p>',
            addReplyTo: 'Biuro <reply@example.com>',
            addStringAttachments: [['content' => 'ąę', 'filename' => 'raport ę.csv', 'type' => 'text/csv']],
            addEmbeddedImage: [['cid' => 'logo', 'content' => 'image', 'filename' => 'logo.png', 'type' => 'image/png']],
        );

        self::assertTrue($isSent, (string) $mailer->getLastError());
        [$message] = $this->received(1);
        self::assertSame("{$this->mark} gęślą jaźń", $message['Subject']);
        self::assertSame(['Name' => 'Nadawca', 'Address' => 'from@example.com'], $message['From']);
        self::assertSame([['Name' => 'Łukasz', 'Address' => 'to@example.com']], $message['To']);
        self::assertSame([['Name' => 'Biuro', 'Address' => 'reply@example.com']], $message['ReplyTo']);
        self::assertStringContainsString('<p>Zażółć <img src="cid:logo"></p>', Settings::of($message)->string('HTML'));
        self::assertSame(['raport ę.csv'], \array_column((array) $message['Attachments'], 'FileName'));
        self::assertSame(['logo'], \array_column((array) $message['Inline'], 'ContentID'));
    }

    public function testWrongMessageDoesNotStopTheRestOfTheBatch(): void
    {
        $result = $this->factory()->createProxy()->sendLoop([
            ['to' => 'a@example.com', 'subject' => "{$this->mark} 1", 'body' => 'one'],
            ['to' => 'wrong', 'subject' => "{$this->mark} 2", 'body' => 'two'],
            ['to' => 'a@example.com', 'subject' => "{$this->mark} 3", 'body' => ['a list']],
            ['to' => ['b@example.com', ['c@example.com', 'C']], 'subject' => "{$this->mark} 4", 'body' => 'four'],
        ]);

        self::assertSame(['ok' => 2, 'failed' => 2], $result);
        $subjects = \array_column($this->received(2), 'Subject');
        \sort($subjects);
        self::assertSame(["{$this->mark} 1", "{$this->mark} 4"], $subjects);
    }

    public function testDriverSendsCopies(): void
    {
        $driver = $this->factory()->create();
        $driver->addAddress('a@example.com');
        $driver->addCC('cc@example.com');
        $driver->addBCC('bcc@example.com');
        $driver->setSubject($this->mark);
        $driver->setBody('text');

        self::assertTrue($driver->send(), (string) $driver->getErrorInfo());
        [$message] = $this->received(1);
        self::assertSame(['cc@example.com'], \array_column((array) $message['Cc'], 'Address'));
        self::assertSame(['bcc@example.com'], \array_column((array) $message['Bcc'], 'Address'));
    }

    private function factory(): MailerFactory
    {
        return new MailerFactory([
            'driver' => ['driver' => 'smtp', 'host' => '127.0.0.1', 'port' => 1025, 'timeout' => 5],
            'from' => ['address' => 'from@example.com', 'name' => 'Nadawca'],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function received(int $count): array
    {
        $query = '/search?query=' . \rawurlencode("subject:\"{$this->mark}\"");
        $found = Settings::of(self::api('GET', $query))->section('messages')->all();
        self::assertCount($count, $found);

        return \array_values(\array_map(
            static fn(mixed $message): array => self::api('GET', '/message/' . Settings::of($message)->string('ID')),
            $found,
        ));
    }

    /**
     * @return array<string, mixed> Empty when Mailpit does not answer
     */
    private static function api(string $method, string $path): array
    {
        \set_error_handler(static fn(): bool => true);
        try {
            $answer = \file_get_contents(self::API . $path, false, \stream_context_create(['http' => ['method' => $method, 'timeout' => 3]]));
        } finally {
            \restore_error_handler();
        }

        return Settings::of(\json_decode((string) $answer, true))->all();
    }
}
