<?php

declare(strict_types=1);

namespace Atom\Component\Mail\Interface;

use SensitiveParameter;

/**
 * Unified mail transport driver contract.
 *
 * Contract rules shared by every implementation:
 * - builder methods never throw on invalid input; the first problem is remembered and reported by
 *   {@see self::send()} returning `false` and {@see self::getErrorInfo()} returning the reason;
 * - message state (recipients, bodies, attachments, headers, priority, return path, explicit From) lives until
 *   {@see self::reset()}; transport configuration, charset, DKIM and the default sender survive it;
 * - drivers hold the message under construction, so they are NOT coroutine-shareable: create one per message
 *   or per task (e.g. through {@see \Atom\Component\Mail\MailerFactory::create()}).
 */
interface MailerDriverInterface
{
    public function setCharSet(string $charset): void;

    /**
     * Sender used whenever no explicit {@see self::setFrom()} was given for the current message; survives reset().
     */
    public function setDefaultFrom(string $address, string $name = ''): void;

    public function setFrom(string $address, string $name = ''): void;
    public function addAddress(string $address, string $name = ''): void;
    public function addReplyTo(string $address, string $name = ''): void;
    public function addCC(string $address, string $name = ''): void;
    public function addBCC(string $address, string $name = ''): void;
    public function setSubject(string $subject): void;
    public function setBody(string $body): void;
    public function setAltBody(string $alt): void;
    public function setIsHtml(bool $isHtml): void;
    public function addAttachment(string $path, ?string $name = null): void;

    /**
     * Removes all To, Cc, Bcc and Reply-To addresses.
     */
    public function clearAddresses(): void;

    /**
     * Removes all attachments, keeping every other part of the message intact.
     */
    public function clearAttachments(): void;

    public function addCustomHeader(string $name, string $value): void;
    public function setPriority(int $priority): void;
    public function setReturnPath(string $address): void;

    /**
     * @param array<string, mixed> $options
     */
    public function setDKIM(#[SensitiveParameter] array $options): void;

    /**
     * @param array<string, mixed> $options
     */
    public function setMailerOptions(#[SensitiveParameter] array $options): void;

    /**
     * Resets the whole message state (see the contract rules above) and the last error.
     */
    public function reset(): void;

    public function send(): bool;
    public function getErrorInfo(): ?string;
}
