<?php

declare(strict_types=1);

namespace Atom\Modules\Mail\Driver;

use Atom\Config\Settings;
use Atom\Modules\Mail\Interface\MailerDriverInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;

/**
 * Audit/development MailerDriverInterface implementation that writes sanitized mail records
 * to a PSR-3 logger and/or a file under `runtime/log/` without opening network sockets.
 */
final class LogMailerDriver implements MailerDriverInterface
{
    use BufferedMessageTrait;

    private readonly LoggerInterface $logger;
    private ?string $logPath = null;

    /**
     * @param array<string, mixed> $options Optional `path` (log file path), `charset`, `dkim`
     */
    public function __construct(
        #[SensitiveParameter] array $options = [],
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->setMailerOptions($options);
    }

    #[\Override]
    public function setMailerOptions(#[SensitiveParameter] array $options): void
    {
        $path = $options['path'] ?? $options['logFile'] ?? null;
        if (\is_string($path) && $path !== '') {
            $this->logPath = $path;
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

        if ($this->to === [] && $this->cc === [] && $this->bcc === []) {
            $this->error = 'At least one recipient address is required.';
            return false;
        }

        $from = $this->effectiveFrom();
        $fromAddress = $from !== null ? self::sanitize($from[0]) : '';
        $recipients = \array_map(
            static fn(array $pair): string => self::sanitize($pair[0]),
            $this->to,
        );
        $cleanSubject = self::sanitize($this->subject);

        $this->logger->info('Mail captured by LogMailerDriver', [
            'from' => $fromAddress,
            'to' => $recipients,
            'subject' => $cleanSubject,
            'isHtml' => $this->isHtml,
            'charset' => $this->charset,
            'attachments' => \count($this->attachments),
        ]);

        if ($this->logPath !== null) {
            $dir = \dirname($this->logPath);
            if (!\is_dir($dir) && !\mkdir($dir, 0750, true) && !\is_dir($dir)) {
                $this->error = \sprintf('Failed to create mail log directory: %s', $dir);
                return false;
            }

            $line = \sprintf(
                "[%s] from=%s to=%s subject=%s html=%d bytes=%d\n",
                \date(\DATE_ATOM),
                $fromAddress !== '' ? $fromAddress : '-',
                \implode(',', $recipients),
                $cleanSubject,
                $this->isHtml ? 1 : 0,
                \strlen($this->body),
            );

            if (\file_put_contents($this->logPath, $line, \FILE_APPEND | \LOCK_EX) === false) {
                $this->error = \sprintf('Failed to write mail log file: %s', $this->logPath);
                return false;
            }
        }

        return true;
    }

    /**
     * Strips control characters (CR, LF, NUL, tabs, DEL) to prevent log injection.
     */
    public static function sanitize(string $value): string
    {
        return \trim(\preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
    }
}
