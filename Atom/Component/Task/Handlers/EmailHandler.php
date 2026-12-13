<?php

declare(strict_types=1);

namespace Atom\Component\Task\Handlers;

use Atom\Component\Mail\Driver\LogMailerDriver;
use Atom\Component\Mail\Interface\MailerDriverInterface;
use Atom\Component\Mail\MailerFactory;
use Atom\Component\Task\Tasks\EmailTask;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Stateless, Swoole coroutine-safe task handler for asynchronous EmailTask delivery.
 *
 * Pass a {@see MailerFactory} (or factory {@see Closure}) in concurrent Swoole workers so every task
 * obtains its own isolated {@see MailerDriverInterface} instance. Direct {@see MailerDriverInterface}
 * injection is also supported and deterministically reset before and after delivery.
 * Writes fallback audit logs strictly inside `runtime/log/`.
 */
final readonly class EmailHandler
{
    /**
     * @param MailerDriverInterface|MailerFactory|(Closure(): MailerDriverInterface)|null $mailer
     */
    public function __construct(
        private MailerDriverInterface|MailerFactory|Closure|null $mailer = null,
        private ?string $logFile = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function __invoke(EmailTask $task): void
    {
        $driver = $this->resolveDriver();
        if ($driver !== null) {
            $driver->reset();

            try {
                if ($task->from !== null && $task->from !== '') {
                    $driver->setFrom($task->from);
                }
                $driver->addAddress($task->to);
                $driver->setSubject($task->subject);
                $driver->setIsHtml($task->isHtml);
                $driver->setBody($task->body);

                if (!$driver->send()) {
                    $reason = $driver->getErrorInfo() ?? 'unknown mail transport error';
                    $this->logger->error('EmailTask delivery failed', [
                        'to' => LogMailerDriver::sanitize($task->to),
                        'subject' => LogMailerDriver::sanitize($task->subject),
                        'error' => $reason,
                    ]);
                    throw new RuntimeException("Email delivery failed: {$reason}");
                }
            } finally {
                $driver->reset();
            }

            return;
        }

        $targetLog = $this->logFile ?? (
            \dirname(__DIR__, 4)
            . \DIRECTORY_SEPARATOR . 'runtime'
            . \DIRECTORY_SEPARATOR . 'log'
            . \DIRECTORY_SEPARATOR . 'email.log'
        );

        $logDir = \dirname($targetLog);
        if (!\is_dir($logDir) && !\mkdir($logDir, 0750, true) && !\is_dir($logDir)) {
            throw new RuntimeException("Failed to create email task log directory: {$logDir}");
        }

        $line = \sprintf(
            "[%s] Send to %s subject=%s\n",
            \date(\DATE_ATOM),
            LogMailerDriver::sanitize($task->to),
            LogMailerDriver::sanitize($task->subject),
        );

        if (\file_put_contents($targetLog, $line, \FILE_APPEND | \LOCK_EX) === false) {
            throw new RuntimeException("Failed to write email task log to {$targetLog}");
        }
    }

    private function resolveDriver(): ?MailerDriverInterface
    {
        if ($this->mailer === null) {
            return null;
        }

        if ($this->mailer instanceof MailerFactory) {
            return $this->mailer->create();
        }

        if ($this->mailer instanceof Closure) {
            /** @var mixed $resolved */
            $resolved = ($this->mailer)();
            if (!$resolved instanceof MailerDriverInterface) {
                throw new RuntimeException('EmailHandler mailer factory closure must return MailerDriverInterface.');
            }

            return $resolved;
        }

        return $this->mailer;
    }
}
