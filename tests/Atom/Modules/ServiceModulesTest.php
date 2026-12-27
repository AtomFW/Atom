<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Atom;
use Atom\Modules\Exception\MissingRequiredModuleException;
use Atom\Modules\HtmlCleaner\HtmlCleaner;
use Atom\Modules\Images\Images;
use Atom\Modules\Mail\Driver\LogMailerDriver;
use Atom\Modules\Mail\Mail;
use Atom\Modules\Queue\Queue;
use Atom\Modules\Queue\Tasks\EmailTask;
use Atom\Modules\Upload\Upload;
use Atom\Modules\WebPush\WebPush;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Kernel\TestApplication;

/**
 * Modules that only give services: mail, images, queue, web push, cleaning of HTML and uploads.
 */
final class ServiceModulesTest extends TestCase
{
    use TestApplication;

    private const array MAIL = [
        'default' => 'log',
        'driver' => ['driver' => 'log'],
        'choices' => ['log' => ['driver' => 'log']],
        'from' => ['address' => 'shop@example.com', 'name' => 'Shop'],
    ];

    public function testServicesComeFromRunningModules(): void
    {
        $root = Atom::$ROOT_DIR;
        $this->startApplication(null, ['mail' => self::MAIL, 'filesystem' => []], ['Mail', 'Images', 'WebPush', 'HtmlCleaner', 'Upload']);
        Atom::$ROOT_DIR = $this->appDirectory . '/';

        try {
            $mailer = atom_module(Mail::class)->mailer();
            self::assertNotSame($mailer, atom_module(Mail::class)->mailer(), 'Messages of different visitors must not mix.');
            self::assertInstanceOf(LogMailerDriver::class, atom_module(Mail::class)->driver());
            self::assertSame('<p>Hi</p>', atom_module(HtmlCleaner::class)->clean('<p onclick="steal()">Hi</p><script>steal()</script>'));
            self::assertSame('<b>x</b>', atom_module(HtmlCleaner::class)->withRules(['HTML.Allowed' => 'b'])->purify('<p><b>x</b></p>'));
            self::assertSame([], atom_module(WebPush::class)->subscriptions()->ofOwner('1'));
            atom_module(Images::class)->transformer();
            atom_module(Images::class)->metadata();
            atom_module(Upload::class)->receiver();
            self::assertDirectoryExists($this->appDirectory . '/runtime/tempUpload');
        } finally {
            Atom::$ROOT_DIR = $root;
        }
    }

    public function testQueueSendsEmailsThroughTheModuleMail(): void
    {
        $this->startApplication(null, ['mail' => self::MAIL], ['Mail', 'Queue']);
        $queue = atom_module(Queue::class)->manager([
            'drivers' => ['default' => ['dsn' => 'doctrine://default', 'options' => ['pdo' => new PDO('sqlite::memory:')]]],
        ]);
        $queue->dispatch(new EmailTask(to: 'ala@example.com', subject: 'Hello', body: 'Hi'));
        $queue->runWorker(opts: ['limit' => 1, 'sleep_ms' => 0]);

        self::assertSame(0, $queue->count());
    }

    public function testModuleSwitchedOffIsNamedInTheError(): void
    {
        $this->startApplication(null);

        $this->expectException(MissingRequiredModuleException::class);
        $this->expectExceptionMessage("'Mail'");
        atom_module(Mail::class);
    }
}
