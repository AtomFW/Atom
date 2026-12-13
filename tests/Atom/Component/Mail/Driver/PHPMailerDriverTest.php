<?php

declare(strict_types=1);

namespace Tests\Atom\Component\Mail\Driver;

use Atom\Component\Mail\Driver\PHPMailerDriver;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PHPMailerDriverTest extends TestCase
{
    public function testBuilderMethodsNeverThrowAndSendReportsDeferredBuildErrorWithoutEcho(): void
    {
        $driver = new PHPMailerDriver(new NullLogger());
        $driver->setMailerOptions(['driver' => 'smtp', 'debug' => 2]);

        \ob_start();
        try {
            $driver->addAddress('definitely-not-an-email');
            $ok = $driver->send();
            $stdout = \ob_get_clean();
        } catch (\Throwable $e) {
            \ob_end_clean();
            throw $e;
        }

        $this->assertFalse($ok);
        $this->assertSame('', $stdout);
        $this->assertNotNull($driver->getErrorInfo());
        $this->assertStringContainsString('Invalid address', (string) $driver->getErrorInfo());
    }

    public function testClearAddressesAndResetPreserveDefaultFromAndTransportConfig(): void
    {
        $mail = new PHPMailer(true);
        $driver = new PHPMailerDriver(new NullLogger(), $mail);

        $driver->setMailerOptions([
            'driver' => 'smtp',
            'host' => 'smtp.atom.test',
            'port' => 587,
            'scheme' => 'tls',
            'verifyPeer' => true,
            'localDomain' => 'atom.test',
        ]);
        $driver->setDefaultFrom('noreply@atom.test', 'Atom System');
        $driver->setFrom('custom@atom.test', 'Custom');
        $driver->addAddress('to@atom.test');
        $driver->addCC('cc@atom.test');
        $driver->addBCC('bcc@atom.test');
        $driver->addReplyTo('reply@atom.test');
        $driver->addCustomHeader('X-Tenant', 'A');
        $driver->setSubject('Subject');
        $driver->setBody('<b>Body</b>');
        $driver->setAltBody('Alt');
        $driver->setIsHtml(true);
        $driver->setPriority(99);
        $driver->setReturnPath('bounce@atom.test');

        $this->assertSame(5, $mail->Priority);

        $driver->clearAddresses();
        $this->assertSame([], $mail->getToAddresses());
        $this->assertSame([], $mail->getCcAddresses());
        $this->assertSame([], $mail->getBccAddresses());
        $this->assertSame([], $mail->getReplyToAddresses());
        $this->assertSame('Subject', $mail->Subject);

        $driver->reset();
        $this->assertSame('noreply@atom.test', $mail->From);
        $this->assertSame('Atom System', $mail->FromName);
        $this->assertSame('', $mail->Subject);
        $this->assertSame('', $mail->Body);
        $this->assertSame('', $mail->AltBody);
        $this->assertSame('', $mail->Sender);
        $this->assertNull($mail->Priority);
        $this->assertSame([], $mail->getCustomHeaders());
        $this->assertSame('smtp.atom.test', $mail->Host);
        $this->assertSame('tls', $mail->SMTPSecure);
        $this->assertSame('atom.test', $mail->Hostname);
        $this->assertTrue($mail->SMTPOptions['ssl']['verify_peer']);
    }
}
