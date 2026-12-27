<?php

declare(strict_types=1);

namespace Atom\Modules\Mail\Driver;

use Atom\Config\Settings;
use Atom\Modules\Mail\Interface\MailerDriverInterface;
use Atom\Modules\Mail\Support\PHPMailerSmtpConfigurator;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;

/**
 * PHPMailer-backed MailerDriverInterface implementation.
 *
 * Builder methods never throw: PHPMailer validation errors are remembered and reported by send()/getErrorInfo().
 * SMTP debug output is always routed to the PSR-3 logger (never echoed).
 */
final class PHPMailerDriver implements MailerDriverInterface
{
    private const int DEFAULT_TIMEOUT = 60;

    private readonly PHPMailer $mail;
    private readonly LoggerInterface $logger;
    private ?string $error = null;
    private ?string $buildError = null;
    private string $defaultFrom;
    private string $defaultFromName;
    private bool $explicitFrom = false;

    public function __construct(?LoggerInterface $logger = null, ?PHPMailer $mail = null)
    {
        $this->logger = $logger ?? new NullLogger();
        $this->mail = $mail ?? new PHPMailer(true);
        $this->mail->CharSet = 'UTF-8';
        $this->mail->SMTPAutoTLS = true;
        $this->mail->SMTPKeepAlive = false;
        $this->mail->Timeout = self::DEFAULT_TIMEOUT;
        $this->mail->Debugoutput = $this->logger;

        $this->defaultFrom = $this->mail->From;
        $this->defaultFromName = $this->mail->FromName;
    }

    #[\Override]
    public function setCharSet(string $charset): void
    {
        $this->mail->CharSet = $charset;
    }

    #[\Override]
    public function setDefaultFrom(string $address, string $name = ''): void
    {
        $this->defaultFrom = $address;
        $this->defaultFromName = $name;

        if (!$this->explicitFrom) {
            $this->guard($this->mail->setFrom(...), $address, $name, false);
        }
    }

    #[\Override]
    public function setFrom(string $address, string $name = ''): void
    {
        $this->explicitFrom = true;
        $this->guard($this->mail->setFrom(...), $address, $name);
    }

    #[\Override]
    public function addAddress(string $address, string $name = ''): void
    {
        $this->guard($this->mail->addAddress(...), $address, $name);
    }

    #[\Override]
    public function addReplyTo(string $address, string $name = ''): void
    {
        $this->guard($this->mail->addReplyTo(...), $address, $name);
    }

    #[\Override]
    public function addCC(string $address, string $name = ''): void
    {
        $this->guard($this->mail->addCC(...), $address, $name);
    }

    #[\Override]
    public function addBCC(string $address, string $name = ''): void
    {
        $this->guard($this->mail->addBCC(...), $address, $name);
    }

    #[\Override]
    public function setSubject(string $subject): void
    {
        $this->mail->Subject = $subject;
    }

    #[\Override]
    public function setBody(string $body): void
    {
        $this->mail->Body = $body;
    }

    #[\Override]
    public function setAltBody(string $alt): void
    {
        $this->mail->AltBody = $alt;
    }

    #[\Override]
    public function setIsHtml(bool $isHtml): void
    {
        $this->mail->isHTML($isHtml);
    }

    #[\Override]
    public function addAttachment(string $path, ?string $name = null): void
    {
        $this->guard($this->mail->addAttachment(...), $path, $name ?? '');
    }

    #[\Override]
    public function clearAddresses(): void
    {
        $this->mail->clearAllRecipients();
        $this->mail->clearReplyTos();
    }

    #[\Override]
    public function clearAttachments(): void
    {
        $this->mail->clearAttachments();
    }

    #[\Override]
    public function addCustomHeader(string $name, string $value): void
    {
        $this->guard($this->mail->addCustomHeader(...), $name, $value);
    }

    #[\Override]
    public function setPriority(int $priority): void
    {
        $this->mail->Priority = \clamp($priority, 1, 5);
    }

    #[\Override]
    public function setReturnPath(string $address): void
    {
        $this->mail->Sender = $address;
    }

    #[\Override]
    public function setDKIM(#[SensitiveParameter] array $options): void
    {
        if (empty($options['private_key_file']) || empty($options['domain']) || empty($options['selector'])) {
            return;
        }

        $settings = Settings::of($options);
        $this->mail->DKIM_domain = $settings->string('domain');
        $this->mail->DKIM_private = $settings->string('private_key_file');
        $this->mail->DKIM_selector = $settings->string('selector');
        if (!empty($options['passphrase'])) {
            $this->mail->DKIM_passphrase = $settings->string('passphrase');
        }
        if (!empty($options['identity'])) {
            $this->mail->DKIM_identity = $settings->string('identity');
        }
    }

    /**
     * Accepts the `config/mail.php` choice arrays: `driver` (`smtp` | `native` | `local`) selects the transport
     * (legacy `isSMTP => true` still works), the remaining keys are mapped by {@see PHPMailerSmtpConfigurator}.
     */
    #[\Override]
    public function setMailerOptions(#[SensitiveParameter] array $options): void
    {
        $driver = \is_string($options['driver'] ?? null) ? \strtolower($options['driver']) : null;

        match (true) {
            ($options['isSMTP'] ?? false) === true, $driver === 'smtp' => $this->mail->isSMTP(),
            $driver === 'local', $driver === 'sendmail' => $this->mail->isSendmail(),
            $driver === 'native', $driver === 'mail' => $this->mail->isMail(),
            default => null,
        };

        PHPMailerSmtpConfigurator::apply($this->mail, $options);
    }

    #[\Override]
    public function reset(): void
    {
        $this->mail->clearAllRecipients();
        $this->mail->clearReplyTos();
        $this->mail->clearAttachments();
        $this->mail->clearCustomHeaders();
        $this->mail->Subject = '';
        $this->mail->Body = '';
        $this->mail->AltBody = '';
        $this->mail->Ical = '';
        $this->mail->Sender = '';
        $this->mail->Priority = null;
        $this->mail->isHTML(false);

        $this->explicitFrom = false;
        $this->mail->From = $this->defaultFrom;
        $this->mail->FromName = $this->defaultFromName;

        $this->mail->ErrorInfo = '';
        $this->error = null;
        $this->buildError = null;
    }

    #[\Override]
    public function send(): bool
    {
        $this->error = null;

        if ($this->buildError !== null) {
            $this->error = $this->buildError;
            return false;
        }

        try {
            return (bool) $this->mail->send();
        } catch (Throwable $e) {
            $this->error = $e->getMessage();
            $this->logger->warning('PHPMailerDriver send failed', ['error' => $this->error]);
            return false;
        }
    }

    #[\Override]
    public function getErrorInfo(): ?string
    {
        return $this->error ?? ($this->mail->ErrorInfo !== '' ? $this->mail->ErrorInfo : null);
    }

    /**
     * Runs a PHPMailer builder call and converts its validation exception into a deferred build error.
     */
    private function guard(\Closure $operation, mixed ...$arguments): void
    {
        try {
            // PHPMailer created with `$exceptions = false` reports failures through `false` + ErrorInfo.
            if ($operation(...$arguments) === false && $this->mail->ErrorInfo !== '') {
                $this->buildError ??= $this->mail->ErrorInfo;
            }
        } catch (PHPMailerException | \ValueError $e) {
            $this->buildError ??= $e->getMessage();
            $this->logger->warning('PHPMailerDriver rejected message input', ['error' => $e->getMessage()]);
        }
    }
}
