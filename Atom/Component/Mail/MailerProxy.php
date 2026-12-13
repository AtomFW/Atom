<?php

declare(strict_types=1);

namespace Atom\Component\Mail;

use Atom\Component\Mail\Support\PHPMailerSmtpConfigurator;
use Atom\Security\SecretMasker;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Random\Engine\Secure;
use Random\Randomizer;
use SensitiveParameter;

/**
 * PHPMailer wrapper with secret masking in logs, test mode, and cryptographically safe message headers.
 *
 * Every message built through {@see self::sendHtml()}, {@see self::sendText()} and {@see self::sendLoop()}
 * starts from a fully reset state, so recipients, Reply-To, headers, bodies and the envelope sender can never
 * leak from one message into the next. All public `send*` methods honour their `bool` contract: invalid input
 * is reported through {@see self::getLastError()} instead of escaping as an exception.
 *
 * Not coroutine-shareable: the instance holds the message under construction, so create one per message/batch
 * (e.g. through {@see \Atom\Component\Mail\MailerFactory}) instead of sharing it between Swoole coroutines.
 */
final class MailerProxy extends PHPMailer
{
    /**
     * Static Atom headers appended to every message built by this proxy.
     *
     * @var array<string, string>
     */
    private const array ATOM_HEADERS = [
        'X-Atom' => 'true',
        'X-Mailer' => 'With Atom Framework',
    ];

    private const int NORMAL_PRIORITY = 3;
    private const int IDENTITY_MIN = 40000;
    private const int IDENTITY_MAX = 44444;
    private const int DEFAULT_TIMEOUT = 60;

    private readonly LoggerInterface $logger;
    private readonly SecretMasker $masker;
    private readonly string $initialFrom;
    private readonly string $initialFromName;

    /** @var array<string, mixed> */
    private array $opts = [];

    private bool $testMode = false;
    private ?string $lastError = null;

    /** @var array{address?: string, name?: string}|null */
    private ?array $from = null;

    /**
     * @param array<string, mixed>|object|null $options
     */
    public function __construct(
        #[SensitiveParameter] array|object|null $options = null,
        ?LoggerInterface $logger = null,
        bool $exceptions = true,
        ?SecretMasker $masker = null,
    ) {
        parent::__construct($exceptions);

        $this->logger = $logger ?? new NullLogger();
        $this->masker = $masker ?? new SecretMasker();
        $this->initialFrom = $this->From;
        $this->initialFromName = $this->FromName;

        // Never echo SMTP debug output (breaks HTTP/Swoole responses): route it to the PSR-3 logger.
        $this->Debugoutput = $this->logger;

        $this->opts = $this->normalizeOptions($options);

        $this->CharSet = (string) ($this->opts['charset'] ?? 'UTF-8');
        $this->Timeout = \clamp(
            (int) ($this->opts['timeout'] ?? self::DEFAULT_TIMEOUT),
            PHPMailerSmtpConfigurator::MIN_TIMEOUT,
            PHPMailerSmtpConfigurator::MAX_TIMEOUT,
        );
        // Single messages close the SMTP socket right after sending; sendLoop() reuses one connection per batch.
        $this->SMTPKeepAlive = (bool) ($this->opts['smtp_keepalive'] ?? false);

        if (!empty($this->opts['mailer']) && \is_string($this->opts['mailer'])) {
            $this->setTransport($this->opts['mailer']);
        }

        if (!empty($this->opts['smtp']) && \is_array($this->opts['smtp'])) {
            $this->configureSMTP($this->opts['smtp']);
        }

        if (!empty($this->opts['dkim']) && \is_array($this->opts['dkim'])) {
            $this->setDKIM($this->opts['dkim']);
        }

        if (!empty($this->opts['testMode']) || !empty($this->opts['test_mode'])) {
            $this->setTestMode(true);
        }

        if (!empty($this->opts['from']) && \is_array($this->opts['from'])) {
            $this->from = $this->opts['from'];
        }

        $this->logger->debug('PHPMailerWrapper initialized', ['opts' => $this->masker->maskArray($this->opts)]);
    }

    /**
     * @param array<string, mixed>|object|null $options
     * @return array<string, mixed>
     */
    private function normalizeOptions(#[SensitiveParameter] array|object|null $options): array
    {
        if ($options === null) {
            return [];
        }

        if (\is_object($options)) {
            $options = \get_object_vars($options);
        }

        return \array_replace_recursive([
            'mailer' => $options['mailer'] ?? $options['transport'] ?? null,
            'charset' => $options['charset'] ?? 'UTF-8',
            'timeout' => $options['timeout'] ?? self::DEFAULT_TIMEOUT,
            'smtp' => $options['smtp'] ?? ($options['smtp_config'] ?? []),
            'dkim' => $options['dkim'] ?? [],
            'smtp_keepalive' => $options['smtp_keepalive'] ?? false,
            'smtp_options' => $options['smtp_options'] ?? [],
            'test_mode' => $options['test_mode'] ?? false,
        ], $options);
    }

    public function setTransport(string $mode): void
    {
        $mode = \strtolower($mode);
        match ($mode) {
            'smtp' => $this->isSMTP(),
            'sendmail', 'local' => $this->isSendmail(),
            default => $this->isMail(),
        };
        $this->logger->info('Transport set', ['transport' => $mode]);
    }

    /**
     * Configures SMTP transport; accepts the `config/mail.php` keys (see {@see PHPMailerSmtpConfigurator}).
     *
     * @param array<string, mixed>|object $cfg
     */
    public function configureSMTP(#[SensitiveParameter] array|object $cfg): void
    {
        if (\is_object($cfg)) {
            $cfg = \get_object_vars($cfg);
        }

        $this->isSMTP();
        PHPMailerSmtpConfigurator::apply($this, $cfg);

        $this->opts['smtp'] = $this->masker->maskArray($cfg);

        $this->logger->info('SMTP configured', [
            'host' => $this->Host,
            'port' => $this->Port,
            'auth' => $this->SMTPAuth,
            'secure' => $this->SMTPSecure,
        ]);
    }

    /**
     * @param array<string, mixed> $opts
     */
    public function setDKIM(#[SensitiveParameter] array $opts): void
    {
        if (empty($opts['domain']) || empty($opts['selector']) || empty($opts['private_key_file'])) {
            $this->logger->warning('DKIM options incomplete; skipping DKIM configuration', [
                'opts' => $this->masker->maskArray($opts),
            ]);
            return;
        }

        $this->DKIM_domain = (string) $opts['domain'];
        $this->DKIM_selector = (string) $opts['selector'];
        $this->DKIM_private = (string) $opts['private_key_file'];
        if (!empty($opts['passphrase'])) {
            $this->DKIM_passphrase = (string) $opts['passphrase'];
        }
        if (!empty($opts['identity'])) {
            $this->DKIM_identity = (string) $opts['identity'];
        }

        $this->opts['dkim'] = $this->masker->maskArray($opts);
        $this->logger->info('DKIM configured', [
            'domain' => $opts['domain'],
            'selector' => $opts['selector'],
        ]);
    }

    public function setTestMode(bool $on = true): void
    {
        $this->testMode = $on;
        $this->SMTPDebug = $on ? SMTP::DEBUG_SERVER : SMTP::DEBUG_OFF;
        $this->opts['test_mode'] = $on;
        $this->logger->info('Test mode ' . ($on ? 'enabled' : 'disabled'));
    }

    public function isTestMode(): bool
    {
        return $this->testMode;
    }

    #[\Override]
    public function send(): bool
    {
        $this->lastError = null;

        if ($this->testMode) {
            $this->logger->debug('Test mode: send simulated', [
                'from' => $this->From,
                'to' => $this->getToEmails(includeQueued: true),
                'subject' => $this->Subject,
            ]);
            return true;
        }

        try {
            return (bool) parent::send();
        } catch (PHPMailerException $e) {
            return $this->fail('PHPMailer exception on send', $e);
        } catch (\Throwable $e) {
            return $this->fail('Unexpected exception on send', $e);
        }
    }

    public function getLastError(): ?string
    {
        return $this->lastError ?? ($this->ErrorInfo !== '' ? $this->ErrorInfo : null);
    }

    /**
     * @param array<int, array<string, mixed>>|null $addStringAttachments
     * @param array<int, array<string, mixed>>|null $addEmbeddedImage Items: `cid` + either `content`
     *        (in-memory data, `filename` used as MIME name) or `path`/`filename` (file on disk).
     */
    public function sendHtml(
        string $to,
        string $subject,
        string $html,
        ?string $from = null,
        ?string $alt = null,
        ?string $addReplyTo = null,
        ?array $addStringAttachments = null,
        ?array $addEmbeddedImage = null,
    ): bool {
        return $this->prepareAndSend(
            $to,
            $subject,
            $html,
            true,
            $from,
            $alt ?? \strip_tags($html),
            $addReplyTo,
            $addStringAttachments,
            $addEmbeddedImage,
        );
    }

    /**
     * @param array<int, array<string, mixed>>|null $addStringAttachments
     * @param array<int, array<string, mixed>>|null $addEmbeddedImage
     */
    public function sendText(
        string $to,
        string $subject,
        string $text,
        ?string $from = null,
        ?string $alt = null,
        ?string $addReplyTo = null,
        ?array $addStringAttachments = null,
        ?array $addEmbeddedImage = null,
    ): bool {
        return $this->prepareAndSend(
            $to,
            $subject,
            $text,
            false,
            $from,
            $alt,
            $addReplyTo,
            $addStringAttachments,
            $addEmbeddedImage,
        );
    }

    /**
     * @param array<int, array<string, mixed>>|null $addStringAttachments
     * @param array<int, array<string, mixed>>|null $addEmbeddedImage
     */
    private function prepareAndSend(
        string $to,
        string $subject,
        string $body,
        bool $isHtml,
        ?string $from,
        ?string $alt,
        ?string $addReplyTo,
        ?array $addStringAttachments,
        ?array $addEmbeddedImage,
    ): bool {
        try {
            $this->resetForNext();
            $this->applySender($from);

            [$addr, $name] = $this->splitAddressAndName($to);
            $this->addAddress($addr, $name);

            $this->isHTML($isHtml);
            $this->Subject = $subject;
            $this->Body = $body;
            $this->AltBody = $alt ?? '';

            if ($addReplyTo !== null) {
                [$replyAddr, $replyName] = $this->splitAddressAndName($addReplyTo);
                $this->addReplyTo($replyAddr, $replyName);
            }

            foreach ($addStringAttachments ?? [] as $attachment) {
                $this->addStringAttachment(
                    (string) ($attachment['content'] ?? ''),
                    (string) ($attachment['filename'] ?? 'attachment.bin'),
                    (string) ($attachment['encoding'] ?? self::ENCODING_BASE64),
                    (string) ($attachment['type'] ?? ''),
                    (string) ($attachment['disposition'] ?? 'attachment'),
                );
            }

            foreach ($addEmbeddedImage ?? [] as $image) {
                $this->attachEmbeddedImage($image);
            }

            $this->applyAtomHeaders();
        } catch (PHPMailerException | \ValueError $e) {
            return $this->fail('Email rejected before sending', $e);
        }

        return $this->send();
    }

    /**
     * Sends a batch of envelopes over one SMTP connection that is always closed at the end of the batch.
     * One invalid envelope is counted as failed and never aborts the remaining ones.
     *
     * Envelope keys: `to` (string|list<string|array{0: string, 1?: string}>), `from` (string|array{0: string, 1?: string}),
     * `subject`, `body`, `alt`, `is_html`, `headers` (array<string, string>), `attachments` (list<array{0: string, 1?: string}>).
     *
     * @param array<int, array<string, mixed>> $envelopes
     * @return array{ok: int, failed: int}
     */
    public function sendLoop(array $envelopes): array
    {
        $ok = 0;
        $failed = 0;
        $keepAlive = $this->SMTPKeepAlive;
        $this->SMTPKeepAlive = true;

        try {
            foreach ($envelopes as $envelope) {
                if ($this->sendEnvelope($envelope)) {
                    $ok++;
                } else {
                    $failed++;
                }
            }
        } finally {
            $this->SMTPKeepAlive = $keepAlive;
            $this->closeSmtp();
        }

        return ['ok' => $ok, 'failed' => $failed];
    }

    /**
     * @param array<string, mixed> $env
     */
    private function sendEnvelope(array $env): bool
    {
        try {
            $this->resetForNext();

            $from = $env['from'] ?? null;
            $this->applySender(\is_array($from) || \is_string($from) ? $from : null);

            $tos = $env['to'] ?? [];
            foreach (\is_array($tos) ? $tos : [$tos] as $t) {
                if (\is_array($t)) {
                    $this->addAddress((string) ($t[0] ?? ''), (string) ($t[1] ?? ''));
                } else {
                    [$addr, $name] = $this->splitAddressAndName((string) $t);
                    $this->addAddress($addr, $name);
                }
            }

            if (!empty($env['headers']) && \is_array($env['headers'])) {
                foreach ($env['headers'] as $hn => $hv) {
                    $this->addCustomHeader((string) $hn, (string) $hv);
                }
            }

            $this->Subject = (string) ($env['subject'] ?? '');
            $this->isHTML((bool) ($env['is_html'] ?? false));
            $this->Body = (string) ($env['body'] ?? '');
            $this->AltBody = (string) ($env['alt'] ?? '');

            if (!empty($env['attachments']) && \is_array($env['attachments'])) {
                foreach ($env['attachments'] as $att) {
                    if (\is_array($att) && !empty($att[0])) {
                        $this->addAttachment((string) $att[0], (string) ($att[1] ?? ''));
                    }
                }
            }
        } catch (PHPMailerException | \ValueError $e) {
            return $this->fail('Envelope rejected before sending', $e);
        }

        return $this->send();
    }

    /**
     * Sender resolution order: explicit value -> configured default `from` -> PHPMailer initial sender.
     *
     * @param string|array<int, mixed>|null $from
     */
    private function applySender(string|array|null $from): void
    {
        if (\is_array($from) && !empty($from[0])) {
            $this->setFrom((string) $from[0], (string) ($from[1] ?? ''));
            return;
        }

        if (\is_string($from) && $from !== '') {
            [$addr, $name] = $this->splitAddressAndName($from);
            $this->setFrom($addr, $name);
            return;
        }

        if ($this->from !== null && !empty($this->from['address'])) {
            $this->setFrom((string) $this->from['address'], (string) ($this->from['name'] ?? ''));
            return;
        }

        $this->From = $this->initialFrom;
        $this->FromName = $this->initialFromName;
    }

    /**
     * @param array<string, mixed> $image
     */
    private function attachEmbeddedImage(array $image): void
    {
        $cid = (string) ($image['cid'] ?? '');
        $encoding = (string) ($image['encoding'] ?? self::ENCODING_BASE64);
        $type = (string) ($image['type'] ?? '');
        $disposition = (string) ($image['disposition'] ?? 'inline');

        if (isset($image['content'])) {
            $this->addStringEmbeddedImage(
                (string) $image['content'],
                $cid,
                (string) ($image['filename'] ?? $image['name'] ?? $cid),
                $encoding,
                $type,
                $disposition,
            );
            return;
        }

        $this->addEmbeddedImage(
            (string) ($image['path'] ?? $image['filename'] ?? ''),
            $cid,
            (string) ($image['name'] ?? ''),
            $encoding,
            $type,
            $disposition,
        );
    }

    private function applyAtomHeaders(): void
    {
        $this->XMailer = ' ';
        $this->Priority = self::NORMAL_PRIORITY;

        foreach (self::ATOM_HEADERS as $name => $value) {
            $this->addCustomHeader($name, $value);
        }

        $identity = (new Randomizer(new Secure()))->getInt(self::IDENTITY_MIN, self::IDENTITY_MAX);
        $this->addCustomHeader('X-Identity', (string) $identity);
    }

    private function fail(string $message, \Throwable $e): false
    {
        $this->lastError = $e->getMessage();
        $this->logger->warning($message, ['error' => $this->lastError, 'exception' => $e]);

        return false;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitAddressAndName(string $input): array
    {
        if (\preg_match('/^(.*)<(.+?)>$/', $input, $m) === 1) {
            return [\trim($m[2]), \trim($m[1], "\"' ")];
        }

        return [\trim($input), ''];
    }

    /**
     * Resets the whole message state (recipients, Reply-To, bodies, attachments, headers, priority,
     * envelope sender and last error), so nothing can leak into the next message.
     */
    public function resetForNext(): void
    {
        $this->clearAllRecipients();
        $this->clearReplyTos();
        $this->clearAttachments();
        $this->clearCustomHeaders();

        $this->Subject = '';
        $this->Body = '';
        $this->AltBody = '';
        $this->Ical = '';
        $this->Sender = '';
        $this->Priority = null;
        $this->isHTML(false);
        $this->lastError = null;
    }

    public function closeSmtp(): void
    {
        try {
            $this->smtpClose();
        } catch (\Throwable $e) {
            $this->logger->warning('smtpClose failed', ['exception' => $e]);
        }
    }

    /**
     * Returns plain "To" e-mail addresses (without display names).
     *
     * Deliberately does NOT override {@see PHPMailer::getToAddresses()}: the inherited method keeps
     * the original PHPMailer contract (list of `[address, name]` pairs) and its signature, which differs
     * between PHPMailer releases (`$includeQueued` was added in 7.5.0). Reading the protected state directly
     * keeps this method behaviour-identical on every supported PHPMailer 7.x version.
     *
     * @param bool $includeQueued Also include IDN addresses queued until send(); they are returned
     *                            as they were added, without punycode conversion.
     * @return list<string>
     */
    public function getToEmails(bool $includeQueued = false): array
    {
        $emails = \array_column($this->to, 0);

        if ($includeQueued) {
            $queued = \array_filter(
                $this->RecipientsQueue,
                static fn(array $params): bool => ($params[0] ?? null) === 'to',
            );
            $emails = [...$emails, ...\array_column($queued, 1)];
        }

        return \array_values(\array_unique($emails));
    }

    #[\Override]
    public function __destruct()
    {
        $this->closeSmtp();
    }
}
