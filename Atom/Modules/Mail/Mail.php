<?php

declare(strict_types=1);

namespace Atom\Modules\Mail;

use Atom\Atom;
use Atom\Modules\Contract\Module;
use Atom\Modules\Mail\Interface\MailerDriverInterface;
use Psr\Log\NullLogger;

/**
 * Sends email with the settings from `config/mail.php`:
 *
 *     $mailer = atom_module(Mail::class)->mailer();
 *     $mailer->addAddress('ala@example.com');
 *
 * Every call gives a new object, so messages of different visitors never mix.
 */
final class Mail extends Module
{
    /**
     * @param string|null $driver Entry from `choices`; null means the default one
     */
    public function mailer(?string $driver = null): MailerProxy
    {
        return $this->factory()->createProxy($driver);
    }

    /**
     * Mailer for code that should not depend on PHPMailer, such as tasks of a queue.
     */
    public function driver(?string $driver = null): MailerDriverInterface
    {
        return $this->factory()->create($driver);
    }

    public function factory(): MailerFactory
    {
        return new MailerFactory(logger: isset(Atom::$app) && isset(Atom::$app->log) ? Atom::$app->log : new NullLogger());
    }
}
