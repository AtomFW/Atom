<?php

declare(strict_types=1);

namespace Atom\Modules\Mail\Driver;

use Atom\Config\Settings;
use Atom\Modules\Mail\Interface\MailerDriverInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Symfony Mailer-backed MailerDriverInterface implementation (optional `symfony/mailer` + `symfony/mime`).
 *
 * The message is buffered ({@see BufferedMessageTrait}) and the `Symfony\Component\Mime\Email` is built only in
 * send(), so clear*() methods never wipe unrelated parts of the message and builder order does not matter.
 * Names are passed through `Symfony\Component\Mime\Address` (RFC-compliant escaping), priority and Return-Path use
 * the dedicated Email API, and DKIM options are applied with `Symfony\Component\Mime\Crypto\DkimSigner`.
 *
 * The transport DSN comes exclusively from options (`config/mail.php` -> `choices.symfony.dsn`), never from env().
 */
final class SymfonyMailerDriver implements MailerDriverInterface
{
    use BufferedMessageTrait;

    private const string EMAIL_CLASS = 'Symfony\\Component\\Mime\\Email';
    private const string ADDRESS_CLASS = 'Symfony\\Component\\Mime\\Address';
    private const string DKIM_SIGNER_CLASS = 'Symfony\\Component\\Mime\\Crypto\\DkimSigner';
    private const string TRANSPORT_CLASS = 'Symfony\\Component\\Mailer\\Transport';
    private const string MAILER_CLASS = 'Symfony\\Component\\Mailer\\Mailer';

    private readonly LoggerInterface $logger;

    /** Symfony\Component\Mailer\MailerInterface instance (kept untyped: symfony/mailer is optional). */
    private ?object $mailer;

    /**
     * @param array<string, mixed> $options `dsn` (transport DSN), optional `dkim` (see setDKIM()) and `charset`
     * @param object|null $mailer Pre-built `Symfony\Component\Mailer\MailerInterface` (takes precedence over `dsn`)
     */
    public function __construct(
        #[SensitiveParameter] array $options = [],
        ?object $mailer = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->mailer = $mailer;

        $this->setMailerOptions($options);
    }

    /**
     * Supported keys: `dsn` (initialises the transport when no mailer was injected), `charset`, `dkim`.
     */
    #[\Override]
    public function setMailerOptions(#[SensitiveParameter] array $options): void
    {
        $dsn = $options['dsn'] ?? null;
        if (\is_string($dsn) && $dsn !== '') {
            $this->mailer = $this->createMailer($dsn) ?? $this->mailer;
        }

        if (\is_string($options['charset'] ?? null) && $options['charset'] !== '') {
            $this->setCharSet($options['charset']);
        }

        if (\is_array($options['dkim'] ?? null)) {
            $this->setDKIM(Settings::of($options['dkim'])->all());
        }
    }

    #[\Override]
    public function send(): bool
    {
        $this->error = null;

        if ($this->buildError !== null) {
            $this->error = $this->buildError;
            return false;
        }

        if ($this->mailer === null || !\method_exists($this->mailer, 'send')) {
            $this->error = 'Symfony Mailer not initialized (install symfony/mailer and configure a DSN).';
            return false;
        }

        if (!\class_exists(self::EMAIL_CLASS)) {
            $this->error = 'symfony/mime is not installed.';
            return false;
        }

        try {
            $this->mailer->send($this->sign($this->buildEmail()));
            return true;
        } catch (Throwable $e) {
            $this->error = $e->getMessage();
            $this->logger->warning('SymfonyMailerDriver send failed', ['error' => $this->error]);
            return false;
        }
    }

    private function createMailer(#[SensitiveParameter] string $dsn): ?object
    {
        $transportClass = self::TRANSPORT_CLASS;
        $mailerClass = self::MAILER_CLASS;
        if (!\class_exists($transportClass) || !\class_exists($mailerClass)) {
            return null;
        }

        try {
            return self::instantiate($mailerClass, self::call($transportClass, 'fromDsn', $dsn));
        } catch (Throwable $e) {
            $this->logger->warning('SymfonyMailerDriver transport initialisation failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function buildEmail(): object
    {
        $email = self::instantiate(self::EMAIL_CLASS);

        $from = $this->effectiveFrom();
        if ($from !== null) {
            self::call($email, 'from', $this->address(...$from));
        }
        foreach ($this->to as [$address, $name]) {
            self::call($email, 'addTo', $this->address($address, $name));
        }
        foreach ($this->cc as [$address, $name]) {
            self::call($email, 'addCc', $this->address($address, $name));
        }
        foreach ($this->bcc as [$address, $name]) {
            self::call($email, 'addBcc', $this->address($address, $name));
        }
        foreach ($this->replyTo as [$address, $name]) {
            self::call($email, 'addReplyTo', $this->address($address, $name));
        }

        self::call($email, 'subject', $this->subject);

        if ($this->isHtml) {
            self::call($email, 'html', $this->body, $this->charset);
            if ($this->altBody !== null && $this->altBody !== '') {
                self::call($email, 'text', $this->altBody, $this->charset);
            }
        } else {
            self::call($email, 'text', $this->body, $this->charset);
        }

        foreach ($this->attachments as [$path, $name]) {
            self::call($email, 'attachFromPath', $path, $name);
        }

        foreach ($this->headers as $name => $value) {
            self::call(self::call($email, 'getHeaders'), 'addTextHeader', $name, $value);
        }

        if ($this->priority !== null) {
            self::call($email, 'priority', $this->priority);
        }

        if ($this->returnPath !== null) {
            self::call($email, 'returnPath', $this->address($this->returnPath));
        }

        return $email;
    }

    /**
     * Applies DKIM when `domain`, `selector` and `private_key_file` (or inline `private_key`) are configured.
     */
    private function sign(object $email): object
    {
        $hasKey = !empty($this->dkim['private_key']) || !empty($this->dkim['private_key_file']);
        if (empty($this->dkim['domain']) || empty($this->dkim['selector']) || !$hasKey) {
            return $email;
        }

        $dkim = Settings::of($this->dkim);
        $key = !empty($this->dkim['private_key'])
            ? $dkim->string('private_key')
            : 'file://' . $dkim->string('private_key_file');

        $signer = self::instantiate(
            self::DKIM_SIGNER_CLASS,
            $key,
            $dkim->string('domain'),
            $dkim->string('selector'),
            [],
            $dkim->string('passphrase'),
        );

        return self::call($signer, 'sign', $email);
    }

    private function address(string $address, string $name = ''): object
    {
        return self::instantiate(self::ADDRESS_CLASS, $address, $name);
    }

    /**
     * Calls a method of the optional package, whose classes are not known here. Every method used by this driver gives an object.
     *
     * @param object|string $target Object, or a name of a class with a static method
     */
    private static function call(object|string $target, string $method, #[SensitiveParameter] mixed ...$args): object
    {
        $callable = [$target, $method];
        $result = \is_callable($callable) ? $callable(...$args) : null;

        return \is_object($result)
            ? $result
            : throw new RuntimeException(\sprintf('The installed version of Symfony Mailer does not support "%s".', $method));
    }

    private static function instantiate(string $class, mixed ...$args): object
    {
        if (!\class_exists($class)) {
            throw new RuntimeException(\sprintf('Required class "%s" is not installed.', $class));
        }

        return new $class(...$args);
    }
}
