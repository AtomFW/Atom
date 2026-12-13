<?php

declare(strict_types=1);

namespace Atom\Component\Mail\Support;

use PHPMailer\PHPMailer\PHPMailer;
use SensitiveParameter;

/**
 * Stateless mapper of `config/mail.php` SMTP options onto a PHPMailer instance.
 *
 * Shared by {@see \Atom\Component\Mail\MailerProxy} and {@see \Atom\Component\Mail\Driver\PHPMailerDriver},
 * so both accept exactly the same keys (config names first, legacy aliases kept for backward compatibility):
 *
 * | Key (alias)                  | Effect                                                              |
 * |------------------------------|---------------------------------------------------------------------|
 * | `host` (`smtpHost`)          | SMTP host                                                           |
 * | `port` (`smtpPort`)          | SMTP port, clamped to 1..65535                                      |
 * | `smtpAuth`                   | Enables SMTP AUTH                                                   |
 * | `username` (`user`)          | SMTP user                                                           |
 * | `password`                   | SMTP password                                                       |
 * | `scheme` (`encryption`)      | `tls`/`starttls` -> STARTTLS, `ssl`/`smtps` -> implicit TLS, `none` |
 * | `verifyPeer`                 | TLS certificate verification (ignored when `smtpOptions.ssl` given) |
 * | `smtpOptions`                | Raw stream context options (wins over `verifyPeer`)                 |
 * | `timeout`                    | Socket timeout in seconds, clamped to 1..3600                       |
 * | `keepalive`                  | SMTP keep-alive between messages                                    |
 * | `localDomain` (`hostname`)   | EHLO/HELO domain and Message-ID host                                |
 * | `charset`                    | Message charset                                                     |
 * | `debug`                      | SMTP debug level 0..4 (output must be routed to a PSR-3 logger)     |
 */
final readonly class PHPMailerSmtpConfigurator
{
    public const int MIN_PORT = 1;
    public const int MAX_PORT = 65535;
    public const int MIN_TIMEOUT = 1;
    public const int MAX_TIMEOUT = 3600;
    public const int MAX_DEBUG_LEVEL = 4;

    /**
     * @param array<string, mixed> $options
     */
    public static function apply(PHPMailer $mail, #[SensitiveParameter] array $options): void
    {
        $host = $options['host'] ?? $options['smtpHost'] ?? null;
        if (\is_string($host) && $host !== '') {
            $mail->Host = $host;
        }

        $port = $options['port'] ?? $options['smtpPort'] ?? null;
        if (\is_numeric($port)) {
            $mail->Port = \clamp((int) $port, self::MIN_PORT, self::MAX_PORT);
        }

        if (isset($options['smtpAuth'])) {
            $mail->SMTPAuth = (bool) $options['smtpAuth'];
        }

        $username = $options['username'] ?? $options['user'] ?? null;
        if (\is_string($username) && $username !== '') {
            $mail->Username = $username;
        }

        if (\is_string($options['password'] ?? null) && $options['password'] !== '') {
            $mail->Password = $options['password'];
        }

        $scheme = $options['scheme'] ?? $options['encryption'] ?? null;
        if (\is_string($scheme) && $scheme !== '') {
            $mail->SMTPSecure = match (\strtolower($scheme)) {
                'ssl', 'smtps' => PHPMailer::ENCRYPTION_SMTPS,
                'tls', 'starttls' => PHPMailer::ENCRYPTION_STARTTLS,
                default => '',
            };
        }

        if (isset($options['timeout']) && \is_numeric($options['timeout'])) {
            $mail->Timeout = \clamp((int) $options['timeout'], self::MIN_TIMEOUT, self::MAX_TIMEOUT);
        }

        if (isset($options['keepalive'])) {
            $mail->SMTPKeepAlive = (bool) $options['keepalive'];
        }

        $smtpOptions = \is_array($options['smtpOptions'] ?? null) ? $options['smtpOptions'] : [];
        if (isset($options['verifyPeer']) && !isset($smtpOptions['ssl'])) {
            $verify = (bool) $options['verifyPeer'];
            $smtpOptions['ssl'] = [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed' => !$verify,
            ];
        }
        if ($smtpOptions !== []) {
            $mail->SMTPOptions = $smtpOptions;
        }

        $localDomain = $options['localDomain'] ?? $options['hostname'] ?? null;
        if (\is_string($localDomain) && $localDomain !== '') {
            $mail->Hostname = $localDomain;
        }

        if (\is_string($options['charset'] ?? null) && $options['charset'] !== '') {
            $mail->CharSet = $options['charset'];
        }

        if (isset($options['debug']) && \is_numeric($options['debug'])) {
            $mail->SMTPDebug = \clamp((int) $options['debug'], 0, self::MAX_DEBUG_LEVEL);
        }
    }
}
