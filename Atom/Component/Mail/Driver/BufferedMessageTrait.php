<?php

declare(strict_types=1);

namespace Atom\Component\Mail\Driver;

use SensitiveParameter;

/**
 * Message state for drivers that buffer the message and build the transport payload only in send().
 *
 * Building at send() time makes every builder method order-independent (e.g. setBody() before setIsHtml())
 * and lets clearAddresses()/clearAttachments() remove exactly what they promise, nothing more.
 * Builder methods validate cheaply and never throw: the first problem is kept in {@see self::$buildError}.
 *
 * @phpstan-require-implements \Atom\Component\Mail\Interface\MailerDriverInterface
 */
trait BufferedMessageTrait
{
    private string $charset = 'utf-8';

    /** @var array{0: string, 1: string}|null */
    private ?array $defaultFrom = null;

    /** @var array{0: string, 1: string}|null */
    private ?array $from = null;

    /** @var list<array{0: string, 1: string}> */
    private array $to = [];

    /** @var list<array{0: string, 1: string}> */
    private array $cc = [];

    /** @var list<array{0: string, 1: string}> */
    private array $bcc = [];

    /** @var list<array{0: string, 1: string}> */
    private array $replyTo = [];

    private string $subject = '';
    private string $body = '';
    private ?string $altBody = null;
    private bool $isHtml = false;

    /** @var list<array{0: string, 1: string|null}> */
    private array $attachments = [];

    /** @var array<string, string> */
    private array $headers = [];

    private ?int $priority = null;
    private ?string $returnPath = null;

    /** @var array<string, mixed> */
    private array $dkim = [];

    private ?string $error = null;
    private ?string $buildError = null;

    #[\Override]
    public function setCharSet(string $charset): void
    {
        $this->charset = $charset;
    }

    #[\Override]
    public function setDefaultFrom(string $address, string $name = ''): void
    {
        if ($this->acceptAddress($address)) {
            $this->defaultFrom = [$address, $name];
        }
    }

    #[\Override]
    public function setFrom(string $address, string $name = ''): void
    {
        if ($this->acceptAddress($address)) {
            $this->from = [$address, $name];
        }
    }

    #[\Override]
    public function addAddress(string $address, string $name = ''): void
    {
        if ($this->acceptAddress($address)) {
            $this->to[] = [$address, $name];
        }
    }

    #[\Override]
    public function addReplyTo(string $address, string $name = ''): void
    {
        if ($this->acceptAddress($address)) {
            $this->replyTo[] = [$address, $name];
        }
    }

    #[\Override]
    public function addCC(string $address, string $name = ''): void
    {
        if ($this->acceptAddress($address)) {
            $this->cc[] = [$address, $name];
        }
    }

    #[\Override]
    public function addBCC(string $address, string $name = ''): void
    {
        if ($this->acceptAddress($address)) {
            $this->bcc[] = [$address, $name];
        }
    }

    #[\Override]
    public function setSubject(string $subject): void
    {
        $this->subject = $subject;
    }

    #[\Override]
    public function setBody(string $body): void
    {
        $this->body = $body;
    }

    #[\Override]
    public function setAltBody(string $alt): void
    {
        $this->altBody = $alt;
    }

    #[\Override]
    public function setIsHtml(bool $isHtml): void
    {
        $this->isHtml = $isHtml;
    }

    #[\Override]
    public function addAttachment(string $path, ?string $name = null): void
    {
        $this->attachments[] = [$path, $name];
    }

    #[\Override]
    public function clearAddresses(): void
    {
        $this->to = [];
        $this->cc = [];
        $this->bcc = [];
        $this->replyTo = [];
    }

    #[\Override]
    public function clearAttachments(): void
    {
        $this->attachments = [];
    }

    #[\Override]
    public function addCustomHeader(string $name, string $value): void
    {
        if (\preg_match('/[\r\n\0]/', $name . $value) === 1 || \trim($name) === '') {
            $this->buildError ??= \sprintf('Invalid custom header "%s".', \trim(\preg_replace('/[\r\n\0]+/', ' ', $name) ?? ''));
            return;
        }

        $this->headers[$name] = $value;
    }

    #[\Override]
    public function setPriority(int $priority): void
    {
        $this->priority = \clamp($priority, 1, 5);
    }

    #[\Override]
    public function setReturnPath(string $address): void
    {
        if ($this->acceptAddress($address)) {
            $this->returnPath = $address;
        }
    }

    #[\Override]
    public function setDKIM(#[SensitiveParameter] array $options): void
    {
        $this->dkim = $options;
    }

    #[\Override]
    public function reset(): void
    {
        $this->from = null;
        $this->clearAddresses();
        $this->subject = '';
        $this->body = '';
        $this->altBody = null;
        $this->isHtml = false;
        $this->attachments = [];
        $this->headers = [];
        $this->priority = null;
        $this->returnPath = null;
        $this->error = null;
        $this->buildError = null;
    }

    #[\Override]
    public function getErrorInfo(): ?string
    {
        return $this->error;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function effectiveFrom(): ?array
    {
        return $this->from ?? $this->defaultFrom;
    }

    private function acceptAddress(string $address): bool
    {
        $candidate = $address;
        $at = \strrpos($address, '@');
        if ($at !== false && \preg_match('/[^\x20-\x7E]/', \substr($address, $at + 1)) === 1 && \function_exists('idn_to_ascii')) {
            // Validate IDN domains in their punycode form (FILTER_VALIDATE_EMAIL only understands ASCII domains).
            $ascii = \idn_to_ascii(\substr($address, $at + 1), \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46);
            $candidate = \substr($address, 0, $at + 1) . ($ascii === false ? '' : $ascii);
        }

        if (\filter_var($candidate, \FILTER_VALIDATE_EMAIL, \FILTER_FLAG_EMAIL_UNICODE) !== false) {
            return true;
        }

        $this->buildError ??= \sprintf('Invalid address: %s', \preg_replace('/[\x00-\x1F\x7F]+/', ' ', $address) ?? '');

        return false;
    }
}
