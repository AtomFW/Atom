<?php

declare(strict_types=1);

namespace Tests\Atom\Component\Mail\Driver;

use Atom\Component\Mail\Driver\LogMailerDriver;
use Atom\Component\Mail\Driver\PHPMailerDriver;
use Atom\Component\Mail\Driver\SymfonyMailerDriver;
use Atom\Component\Mail\MailerFactory;
use PHPUnit\Framework\TestCase;

final class LogMailerDriverAndFactoryTest extends TestCase
{
    private string $tempDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = \dirname(__DIR__, 5) . '/runtime/temp/mail_factory_test_' . \bin2hex(\random_bytes(4));
        \mkdir($this->tempDir, 0750, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (\is_dir($this->tempDir)) {
            foreach (\glob($this->tempDir . '/*') ?: [] as $file) {
                if (\is_file($file)) {
                    \unlink($file);
                }
            }
            \rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function testLogMailerDriverWritesSanitizedEntryAndPreventsLogInjection(): void
    {
        $logFile = $this->tempDir . '/mail.log';
        $driver = new LogMailerDriver(['path' => $logFile]);

        // Missing recipient -> false
        $this->assertFalse($driver->send());
        $this->assertNotNull($driver->getErrorInfo());

        $driver->setDefaultFrom('system@atom.test', 'Atom');
        $driver->addAddress('user@atom.test');
        $driver->setSubject("Hello\r\n[FORGED] admin=true");
        $driver->setBody('Body');

        $this->assertTrue($driver->send());
        $this->assertFileExists($logFile);

        $lines = \file($logFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('from=system@atom.test', $lines[0]);
        $this->assertStringContainsString('to=user@atom.test', $lines[0]);
        $this->assertStringContainsString('subject=Hello [FORGED] admin=true', $lines[0]);
    }

    public function testMailerFactoryResolvesConfigDriversAndCreatesIsolatedInstances(): void
    {
        $config = require \dirname(__DIR__, 5) . '/config/mail.php';
        $this->assertIsArray($config);
        $this->assertTrue($this->isExportable($config));

        $config['choices']['log']['path'] = $this->tempDir . '/factory.log';
        $factory = new MailerFactory($config);

        $d1 = $factory->create('log');
        $d2 = $factory->create('log');
        $this->assertInstanceOf(LogMailerDriver::class, $d1);
        $this->assertNotSame($d1, $d2);

        $this->assertInstanceOf(PHPMailerDriver::class, $factory->create('smtp'));
        $this->assertInstanceOf(PHPMailerDriver::class, $factory->create('local'));
        $this->assertInstanceOf(PHPMailerDriver::class, $factory->create('native'));
        $this->assertInstanceOf(SymfonyMailerDriver::class, $factory->create('symfony'));

        $proxyLog = $factory->createProxy('log');
        $this->assertTrue($proxyLog->isTestMode());

        $proxySmtp = $factory->createProxy('smtp');
        $this->assertFalse($proxySmtp->isTestMode());
        $this->assertSame('smtp', $proxySmtp->Mailer);
        $this->assertSame(587, $proxySmtp->Port);
    }

    /**
     * The proxy used to send with the plain mail() function when it could not use the selected driver.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driversUnknownToProxy')]
    public function testProxyRefusesDriverItCannotUse(string $driver, string $message): void
    {
        $factory = new MailerFactory(['default' => 'chosen', 'choices' => ['chosen' => ['driver' => $driver]]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $factory->createProxy();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function driversUnknownToProxy(): iterable
    {
        yield 'symfony' => ['symfony', 'Use create() instead'];
        yield 'unknown' => ['pigeon', 'Unsupported mail driver "pigeon"'];
    }

    public function testProxyKeepsTransportOfEveryPhpMailerDriver(): void
    {
        $transports = ['smtp' => 'smtp', 'local' => 'sendmail', 'sendmail' => 'sendmail', 'native' => 'mail', 'mail' => 'mail', 'log' => 'mail'];
        foreach ($transports as $driver => $transport) {
            $factory = new MailerFactory(['default' => 'chosen', 'choices' => ['chosen' => ['driver' => $driver]]]);
            $this->assertSame($transport, $factory->createProxy()->Mailer, $driver);
        }
    }

    private function isExportable(mixed $value): bool
    {
        if (\is_scalar($value) || $value === null) {
            return true;
        }
        if (\is_array($value)) {
            return \array_all($value, $this->isExportable(...));
        }

        return false;
    }
}
