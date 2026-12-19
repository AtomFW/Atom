<?php

declare(strict_types=1);

namespace Tests\Atom\Component\Mail\Driver;

use Atom\Component\Mail\Driver\SymfonyMailerDriver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SymfonyMailerDriverTest extends TestCase
{
    public function testClearAddressesAndClearAttachmentsPreserveUnrelatedMessageFields(): void
    {
        $driver = new SymfonyMailerDriver(['charset' => 'UTF-8'], null, new NullLogger());
        $driver->setDefaultFrom('default@atom.test', 'Atom');
        $driver->setFrom('sender@atom.test', 'Sender, Inc.');
        $driver->addAddress('to@atom.test', 'Recipient');
        $driver->addCC('cc@atom.test');
        $driver->addBCC('bcc@atom.test');
        $driver->addReplyTo('reply@atom.test');
        $driver->setSubject('Invoice');
        $driver->setBody('<h1>Hello</h1>');
        $driver->setIsHtml(true);
        $driver->setAltBody('Hello');
        $driver->addAttachment(__FILE__, 'test.php');
        $driver->addCustomHeader('X-Trace', '123');
        $driver->setPriority(1);
        $driver->setReturnPath('bounce@atom.test');

        $driver->clearAddresses();
        $this->assertSame('Invoice', $this->readProp($driver, 'subject'));
        $this->assertSame('<h1>Hello</h1>', $this->readProp($driver, 'body'));
        $this->assertSame('Hello', $this->readProp($driver, 'altBody'));
        $this->assertTrue($this->readProp($driver, 'isHtml'));
        $this->assertCount(1, $this->readProp($driver, 'attachments'));
        $this->assertSame(['X-Trace' => '123'], $this->readProp($driver, 'headers'));
        $this->assertSame(1, $this->readProp($driver, 'priority'));
        $this->assertSame('bounce@atom.test', $this->readProp($driver, 'returnPath'));
        $this->assertSame([], $this->readProp($driver, 'to'));
        $this->assertSame([], $this->readProp($driver, 'replyTo'));

        $driver->addAddress('new@atom.test');
        $driver->clearAttachments();
        $this->assertSame([['new@atom.test', '']], $this->readProp($driver, 'to'));
        $this->assertSame('Invoice', $this->readProp($driver, 'subject'));
        $this->assertSame(['X-Trace' => '123'], $this->readProp($driver, 'headers'));
        $this->assertSame([], $this->readProp($driver, 'attachments'));

        $driver->reset();
        $this->assertNull($this->readProp($driver, 'from'));
        $this->assertSame(['default@atom.test', 'Atom'], $this->readProp($driver, 'defaultFrom'));
        $this->assertSame('', $this->readProp($driver, 'subject'));
        $this->assertSame([], $this->readProp($driver, 'headers'));
    }

    public function testInvalidAddressOrHeaderInjectionFailsGracefullyWithoutThrowing(): void
    {
        $driver = new SymfonyMailerDriver([], null, new NullLogger());
        $driver->addAddress('bad@@address');

        $this->assertFalse($driver->send());
        $this->assertStringContainsString('Invalid address', (string) $driver->getErrorInfo());

        $driver->reset();
        $driver->addAddress('valid@atom.test');
        $driver->addCustomHeader("X-Injected\r\nBcc", 'attacker@evil.test');

        $this->assertFalse($driver->send());
        $this->assertStringContainsString('Invalid custom header', (string) $driver->getErrorInfo());
    }

    public function testSendWithoutInstalledSymfonyMailerReportsClearError(): void
    {
        $driver = new SymfonyMailerDriver([], null, new NullLogger());
        $driver->addAddress('valid@atom.test');
        $driver->setSubject('Hi');
        $driver->setBody('Body');

        $this->assertFalse($driver->send());
        $this->assertNotNull($driver->getErrorInfo());
    }

    private function readProp(object $object, string $property): mixed
    {
        $ref = new \ReflectionProperty($object, $property);

        return $ref->getValue($object);
    }
}
