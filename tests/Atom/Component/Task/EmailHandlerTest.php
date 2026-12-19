<?php

declare(strict_types=1);

namespace Tests\Atom\Component\Task;

use Atom\Component\Mail\Driver\LogMailerDriver;
use Atom\Component\Mail\MailerFactory;
use Atom\Component\Task\Handlers\EmailHandler;
use Atom\Component\Task\Tasks\EmailTask;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EmailHandlerTest extends TestCase
{
    private string $tempDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = \dirname(__DIR__, 4) . '/runtime/temp/email_handler_test_' . \bin2hex(\random_bytes(4));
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

    public function testThrowsRuntimeExceptionWhenDriverSendFailsSoQueueCanRetry(): void
    {
        $driver = new LogMailerDriver(['path' => $this->tempDir . '/mail.log']);
        $handler = new EmailHandler($driver);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Email delivery failed: Invalid address');

        $handler(new EmailTask('not-a-valid-email', 'Subject', 'Body'));
    }

    public function testResetsDriverBetweenTasksSoExplicitSenderNeverLeaks(): void
    {
        $logFile = $this->tempDir . '/mail.log';
        $driver = new LogMailerDriver(['path' => $logFile]);
        $driver->setDefaultFrom('default@atom.test', 'Atom');

        $handler = new EmailHandler($driver);
        $handler(new EmailTask('first@atom.test', 'S1', 'B1', 'custom@atom.test'));
        $handler(new EmailTask('second@atom.test', 'S2', 'B2', null));

        $lines = \file($logFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('from=custom@atom.test to=first@atom.test', $lines[0]);
        $this->assertStringContainsString('from=default@atom.test to=second@atom.test', $lines[1]);
    }

    public function testSupportsMailerFactoryForCoroutineIsolatedDelivery(): void
    {
        $logFile = $this->tempDir . '/factory_mail.log';
        $factory = new MailerFactory([
            'default' => 'log',
            'choices' => [
                'log' => ['driver' => 'log', 'path' => $logFile],
            ],
            'from' => ['address' => 'noreply@atom.test', 'name' => 'Atom'],
        ]);

        $handler = new EmailHandler($factory);
        $handler(new EmailTask('u@atom.test', 'Welcome', '<b>Hello</b>', null, true));

        $content = (string) \file_get_contents($logFile);
        $this->assertStringContainsString('from=noreply@atom.test to=u@atom.test subject=Welcome html=1', $content);
    }

    public function testFallbackFileLoggerStripsNewlinesToPreventLogInjection(): void
    {
        $logFile = $this->tempDir . '/fallback.log';
        $handler = new EmailHandler(null, $logFile);

        $handler(new EmailTask("victim@atom.test\r\n[FAKE]", "Line1\nLine2", 'Body'));

        $lines = \file($logFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Send to victim@atom.test [FAKE] subject=Line1 Line2', $lines[0]);
    }
}
